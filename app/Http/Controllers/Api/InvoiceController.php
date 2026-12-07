<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\ObrLog;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\StockMovement;
use App\Models\WarehouseProduct;
use App\Services\ObrService;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    /**
     * Modes de paiement réglés dès la validation : espèces, banque, argent électronique (le crédit reste impayé).
     */
    private const PAID_ON_VALIDATION_PAYMENT_TYPES = ['1', '2', '4'];

    /**
     * Anciens libellés envoyés par certains écrans (facture de service) à la place des codes.
     */
    private const PAYMENT_TYPE_ALIASES = [
        'cash' => '1',
        'especes' => '1',
        'bank' => '2',
        'banque' => '2',
        'credit' => '3',
        'mobile' => '4',
        'mobile_money' => '4',
        'other' => '4',
    ];

    protected $stockService;

    protected $obrService;

    public function __construct(StockService $stockService, ObrService $obrService)
    {
        $this->stockService = $stockService;
        $this->obrService = $obrService;
    }

    /**
     * Display a listing of invoices.
     */
    public function syncInvoices($lastInvoinceID)
    {

        $newInvoices = Invoice::where('id', '>', $lastInvoinceID)
            ->with('customer')
            ->with('invoiceItems')
            ->whereHas('customer')
            ->take(50)->get();

        return response()->json($newInvoices, Response::HTTP_OK);

    }

    public function getDmcItems($reference_dmc)
    {
        try {
            $dmcItems = $this->obrService->getDmcItems($reference_dmc);

            return response()->json([
                'success' => true,
                'data' => $dmcItems,
                'message' => 'Articles DMC récupérés avec succès',
            ], Response::HTTP_OK);
        } catch (ValidationException $exception) {
            return response()->json([
                'success' => false,
                'data' => $exception->errors(),
                'message' => 'Validation error',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Exception $exception) {
            Log::error('[OBR:getDmcItems] - Erreur inattendue lors de la récupération des articles DMC : '.$exception->getMessage(), [
                'error_code' => 'ERR_OBR_GET_DMC_ITEMS_INTERNAL',
                'reference_dmc' => $request->reference_dmc ?? 'N/A',
                'exception' => (string) $exception,
            ]);

            return $this->error('Une erreur inattendue s\'est produite lors de la récupération des articles DMC.',
                'ERR_OBR_GET_DMC_ITEMS_INTERNAL',
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    public function index(Request $request)
    {
        $perPage = max(1, min((int) $request->input('per_page', 15), 100));

        $query = Invoice::with(['company', 'customer', 'paymentMethod', 'user'])
            ->withCount('invoiceItems')
            ->withSum('payments', 'amount')
            ->orderBy('created_at', 'desc');

        // Inclure les articles vendus (utilisé par le journal des ventes)
        if ($request->boolean('with_items')) {
            $query->with('invoiceItems.product:id,item_designation');
        }

        // Filtre par type de facture
        if ($request->has('invoice_type') && $request->invoice_type !== 'all') {
            $query->where('invoice_type', $request->invoice_type);
        }

        // Filtre par statut OBR
        if ($request->has('obr_status') && $request->obr_status !== 'all') {
            $query->where('obr_submission_status', $request->obr_status);
        }

        // Filtre par statut de validation
        if ($request->has('validation_status') && $request->validation_status !== 'all') {
            if ($request->validation_status === 'validated') {
                $query->where('is_validated', true);
            } elseif (in_array($request->validation_status, ['draft', 'non_valide', 'unvalidated'], true)) {
                $query->where('is_validated', false);
            }
        } elseif ($request->has('status') && $request->status !== 'all') {
            if ($request->status === 'validated') {
                $query->where('is_validated', true);
            } elseif (in_array($request->status, ['draft', 'non_valide'], true)) {
                $query->where('is_validated', false);
            }
        }

        // Filtre par statut de paiement
        if ($request->has('payment_status') && $request->payment_status !== 'all') {
            $query->where('payment_status', $request->payment_status);
        }

        // Recherche par numéro de facture, nom client ou NIF client
        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_TIN', 'like', "%{$search}%");
            });
        }

        // Filtre par date début
        if ($request->has('start_date') && $request->start_date) {
            $query->whereDate('invoice_date', '>=', $request->start_date);
        }

        // Filtre par date fin
        if ($request->has('end_date') && $request->end_date) {
            $query->whereDate('invoice_date', '<=', $request->end_date);
        }

        return response()->json([
            'success' => true,
            'data' => $query->paginate($perPage),
        ], Response::HTTP_OK);
    }

    /**
     * Store a newly created invoice.
     */
    public function store(Request $request)
    {
        $this->normalizePaymentType($request);

        $validated = $request->validate([
            'invoice_type' => 'required|in:FN,FP,FA,FC,RC',
            'invoice_action' => 'required|in:SERVICE,POS',
            'invoice_currency' => 'required|string|max:3',
            'customer_id' => 'required|exists:customers,id',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'payment_type' => 'required|string|max:50',
            'payment_method_id' => 'nullable|integer|exists:payment_methods,id',
            'reference_invoice_id' => 'nullable|exists:invoices,id',
            'reference_invoice_number' => 'nullable|string',
            'avoir_reason' => 'nullable|string',
            'refund_reason' => 'nullable|string',
            'deposit_reference' => 'nullable|string',
            'status' => 'sometimes|string|in:draft,validated,non_valide',
            'is_validated' => 'sometimes|boolean',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'nullable|exists:products,id',
            'items.*.warehouse_product_id' => 'nullable|exists:warehouse_products,id',
            'items.*.item_designation' => 'required|string|max:255',
            'items.*.item_quantity' => 'required|numeric|min:0.01',
            'items.*.item_price' => 'required|numeric',
            'items.*.vat' => 'required|numeric|min:0|max:100',
            'items.*.item_ct' => 'nullable|numeric|min:0',
            'items.*.item_tl' => 'nullable|numeric|min:0',
        ]);

        $isValidated = true;
        if (isset($validated['status']) && in_array($validated['status'], ['draft', 'non_valide'], true)) {
            $isValidated = false;
        } elseif (isset($validated['is_validated'])) {
            $isValidated = (bool) $validated['is_validated'];
        }

        if (
            $isValidated
            && $validated['invoice_action'] === 'POS'
            && $validated['invoice_type'] === 'FN'
            && ! in_array($validated['payment_type'], ['1', '2', '3', '4'], true)
        ) {
            throw ValidationException::withMessages([
                'payment_type' => 'Le mode de paiement doit être 1 (espèces), 2 (banque), 3 (à crédit) ou 4 (autres).',
            ]);
        }

        $selectedPaymentMethod = null;
        if (! empty($validated['payment_method_id'])) {
            $selectedPaymentMethod = PaymentMethod::query()
                ->whereKey($validated['payment_method_id'])
                ->where('company_id', auth()->user()->company_id)
                ->where('is_active', true)
                ->first();

            if (! $selectedPaymentMethod) {
                throw ValidationException::withMessages([
                    'payment_method_id' => 'La méthode de paiement sélectionnée est introuvable ou inactive.',
                ]);
            }

            $expectedMethodTypes = [
                '2' => ['bank'],
                '4' => ['mobile_money', 'other'],
            ][$validated['payment_type']] ?? null;

            if ($expectedMethodTypes && ! in_array($selectedPaymentMethod->method_type, $expectedMethodTypes, true)) {
                throw ValidationException::withMessages([
                    'payment_method_id' => 'La méthode sélectionnée ne correspond pas au mode de paiement choisi.',
                ]);
            }
        }

        try {
            DB::beginTransaction();

            // Vérifier le stock uniquement si la facture est validée immédiatement, c'est une vente POS ET une facture réelle (FN)
            if ($isValidated && $validated['invoice_action'] === 'POS' && $validated['invoice_type'] === 'FN') {
                $stockCheck = $this->stockService->checkStockAvailability(
                    $validated['items'],
                    $validated['warehouse_id'] ?? null
                );

                if ($stockCheck['has_error']) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Stock insuffisant pour certains articles',
                        'stock_details' => $stockCheck['items'],
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            $customer = Customer::findOrFail($validated['customer_id']);
            $company = auth()->user()->company;

            if (! $company) {
                return response()->json([
                    'success' => false,
                    'message' => 'L\'utilisateur n\'est associé à aucune entreprise configurée.',
                ], Response::HTTP_FORBIDDEN);
            }

            $totals = $this->calculateTotals($validated['items']);
            $cashRegister = null;

            if (
                $isValidated
                && $validated['invoice_action'] === 'POS'
                && $validated['invoice_type'] === 'FN'
                && $validated['payment_type'] === '1'
            ) {
                $cashRegister = CashRegister::where('company_id', $company->id)
                    ->where('status', 'open')
                    ->whereNull('hotel_section')
                    ->lockForUpdate()
                    ->first();

                if (! $cashRegister) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Ouvrez la caisse avant de créer une facture payée en espèces.',
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            $invoice = Invoice::create([
                'invoice_number' => 'TEMP',
                'invoice_date' => now(),
                'invoice_type' => $validated['invoice_type'],
                'invoice_identifier' => $validated['invoice_action'],
                'invoice_currency' => $validated['invoice_currency'],
                'payment_type' => $validated['payment_type'] ?? '1',
                'payment_method_id' => $selectedPaymentMethod?->id,
                'tp_type' => $company->tp_type ?? 'PERSONNE MORALE',
                'tp_name' => $company->tp_name,
                'tp_TIN' => $company->tp_TIN,
                'tp_trade_number' => $company->tp_trade_number,
                'tp_phone_number' => $company->tp_phone_number,
                'tp_fiscal_center' => $company->tp_fiscal_center,
                'vat_taxpayer' => $company->vat_taxpayer,
                'ct_taxpayer' => $company->ct_taxpayer ?? '0',
                'tl_taxpayer' => $company->tl_taxpayer ?? '0',
                'customer_name' => $customer->customer_name,
                'customer_TIN' => $customer->customer_TIN,
                'customer_address' => $customer->customer_address,
                'vat_customer_payer' => $customer->vat_customer_payer,
                'invoice_amount_nvat' => $totals['total_ht'],
                'invoice_vat_amount' => $totals['total_vat'],
                'invoice_total_amount' => $totals['total_ttc'],
                'status' => $isValidated ? 'validated' : 'draft',
                'is_validated' => $isValidated,
                'validated_at' => $isValidated ? now() : null,
                'validated_by' => $isValidated ? auth()->id() : null,
                // Références pour avoir et remboursement
                'reference_invoice_id' => $validated['reference_invoice_id'] ?? null,
                'cancelled_invoice_ref' => $validated['reference_invoice_number'] ?? null,
                'cn_motif' => $validated['avoir_reason'] ?? $validated['refund_reason'] ?? null,
                'deposit_reference' => $validated['deposit_reference'] ?? null,
                'obr_submission_status' => 'PENDING',
                // Initialize payment status
                'payment_status' => 'unpaid',
                'total_paid' => 0,
                'company_id' => $company->id,
                'customer_id' => $customer->id,
                'warehouse_id' => $validated['warehouse_id'] ?? null,
                'user_id' => auth()->id(),
                'created_by' => auth()->id(),
                'created_by_id' => auth()->id(),
            ]);

            $invoiceNumber = Invoice::getInvoiceNumber($invoice->id);
            $invoice->invoice_number = $invoiceNumber;
            $invoice->save();

            foreach ($validated['items'] as $item) {
                $itemCalculations = $this->calculateItemAmounts($item);

                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'item_designation' => $item['item_designation'],
                    'item_quantity' => $item['item_quantity'],
                    'item_price' => $item['item_price'],
                    'item_ct' => $item['item_ct'] ?? 0,
                    'item_tl' => $item['item_tl'] ?? 0,
                    'item_ott_tax' => 0,
                    'item_tsce_tax' => 0,
                    'item_price_nvat' => $itemCalculations['price_nvat'],
                    'vat' => $item['vat'],
                    'item_price_wvat' => $itemCalculations['price_wvat'],
                    'item_total_amount' => $itemCalculations['total_amount'],
                    'product_id' => $item['product_id'] ?? null,
                    'purchase_price' => $this->resolveItemPurchasePrice($item, $invoice->warehouse_id),
                    'user_id' => auth()->id(),
                ]);
            }

            $stockMovements = null;
            if ($isValidated && $validated['invoice_action'] === 'POS' && $validated['invoice_type'] === 'FN') {
                $stockMovements = $this->stockService->processSaleStockMovement(
                    $validated['items'],
                    $invoice->id,
                    $invoiceNumber,
                    $validated['warehouse_id'] ?? null
                );
            }

            // Paiement enregistré dès la création : ventes POS payées, et toute vente
            // par argent électronique (facture de service comprise)
            if (
                $isValidated
                && $validated['invoice_type'] === 'FN'
                && in_array($validated['payment_type'], self::PAID_ON_VALIDATION_PAYMENT_TYPES, true)
                && ($validated['invoice_action'] === 'POS' || $validated['payment_type'] === '4')
            ) {
                $paymentMethod = $this->autoPaymentMethod($validated['payment_type'], $selectedPaymentMethod);

                $payment = Payment::create([
                    'invoice_id' => $invoice->id,
                    'amount' => $invoice->invoice_total_amount,
                    'payment_date' => now(),
                    'payment_method' => $paymentMethod,
                    'reference' => $invoice->invoice_number,
                    'note' => 'Paiement enregistré lors de la création de la facture.',
                    'created_by' => auth()->id(),
                    'company_id' => $company->id,
                ]);

                if ($validated['payment_type'] === '1' && $cashRegister) {
                    CashMovement::create([
                        'cash_register_id' => $cashRegister->id,
                        'invoice_id' => $invoice->id,
                        'payment_id' => $payment->id,
                        'type' => 'income',
                        'amount' => $payment->amount,
                        'description' => "Vente en espèces - facture #{$invoice->invoice_number}",
                        'reference' => $invoice->invoice_number,
                        'created_by' => auth()->id(),
                    ]);
                }

                $invoice->payment_status = 'paid';
                $invoice->total_paid = $invoice->invoice_total_amount;
                $invoice->saveQuietly();
            }

            DB::commit();

            $invoice->load(['company', 'customer', 'paymentMethod', 'invoiceItems.product']);

            $obrResult = null;
            if ($isValidated) {
                $obrResult = $this->obrService->sendInvoiceIfSuperAdmin($invoice, $request->user());
            }

            return response()->json([
                'success' => true,
                'message' => $isValidated
                    ? ($obrResult ? 'Facture créée et validée avec succès. Envoi OBR traité.' : 'Facture créée et validée avec succès.')
                    : 'Facture enregistrée en brouillon (non validée).',
                'data' => [
                    'invoice' => $invoice->fresh(['customer', 'paymentMethod', 'invoiceItems.product']),
                    'stock_movements' => $stockMovements,
                    'obr_result' => $obrResult,
                ],
            ], Response::HTTP_CREATED);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la création de la facture '.$e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Display the specified invoice.
     */
    public function show(Invoice $invoice)
    {
        return response()->json([
            'success' => true,
            'data' => $invoice->load(['company', 'customer', 'paymentMethod', 'invoiceItems.product.libelle', 'payments', 'latestObrLog', 'validatedBy', 'user']),
        ], Response::HTTP_OK);
    }

    /**
     * Update the specified invoice (Drafts can be modified freely; validated invoices cannot be altered directly if sent to OBR).
     */
    public function update(Request $request, Invoice $invoice)
    {
        if ($invoice->is_cancelled) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible de modifier une facture annulée.',
            ], Response::HTTP_BAD_REQUEST);
        }

        if ($invoice->is_validated && in_array($invoice->obr_submission_status, ['ACCEPTED', 'SENT'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Une facture validée et transmise à l\'OBR ne peut plus être modifiée directement (veuillez utiliser une facture d\'avoir ou l\'annuler).',
            ], Response::HTTP_BAD_REQUEST);
        }

        $validated = $request->validate([
            'invoice_date' => 'sometimes|date',
            'invoice_type' => 'sometimes|string',
            'invoice_currency' => 'sometimes|string|max:3',
            'customer_id' => 'sometimes|exists:customers,id',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'payment_type' => 'sometimes|string|max:50',
            'payment_method_id' => 'nullable|integer|exists:payment_methods,id',
            'items' => 'sometimes|array|min:1',
            'items.*.product_id' => 'nullable|exists:products,id',
            'items.*.warehouse_product_id' => 'nullable|exists:warehouse_products,id',
            'items.*.item_designation' => 'required_with:items|string',
            'items.*.item_quantity' => 'required_with:items|numeric|min:0.01',
            'items.*.item_price' => 'required_with:items|numeric|min:0',
            'items.*.vat' => 'required_with:items|numeric|min:0',
            'items.*.item_ct' => 'nullable|numeric|min:0',
            'items.*.item_tl' => 'nullable|numeric|min:0',
        ]);

        DB::transaction(function () use ($invoice, $validated) {
            if (isset($validated['customer_id'])) {
                $customer = Customer::find($validated['customer_id']);
                if ($customer) {
                    $invoice->customer_id = $customer->id;
                    $invoice->customer_name = $customer->customer_name;
                    $invoice->customer_TIN = $customer->customer_TIN;
                    $invoice->customer_address = $customer->customer_address;
                    $invoice->vat_customer_payer = $customer->vat_customer_payer;
                }
            }

            $invoice->update(collect($validated)->only([
                'invoice_currency',
                'invoice_type',
                'warehouse_id',
                'payment_type',
                'payment_method_id',
            ])->toArray());

            if (isset($validated['items'])) {
                $invoice->invoiceItems()->delete();

                $total_amount_nvat = 0;
                $total_vat_amount = 0;
                $total_amount = 0;

                foreach ($validated['items'] as $item) {
                    $itemCalculations = $this->calculateItemAmounts($item);

                    $invoice->invoiceItems()->create([
                        'item_designation' => $item['item_designation'],
                        'item_quantity' => $item['item_quantity'],
                        'item_price' => $item['item_price'],
                        'item_ct' => $item['item_ct'] ?? 0,
                        'item_tl' => $item['item_tl'] ?? 0,
                        'item_ott_tax' => 0,
                        'item_tsce_tax' => 0,
                        'item_price_nvat' => $itemCalculations['price_nvat'],
                        'vat' => $item['vat'],
                        'item_price_wvat' => $itemCalculations['price_wvat'],
                        'item_total_amount' => $itemCalculations['total_amount'],
                        'product_id' => $item['product_id'] ?? null,
                        'purchase_price' => $this->resolveItemPurchasePrice($item, $invoice->warehouse_id),
                        'user_id' => auth()->id(),
                    ]);

                    $total_amount_nvat += $itemCalculations['price_nvat'] * $item['item_quantity'];
                    $total_vat_amount += $itemCalculations['vat_amount'] * $item['item_quantity'];
                    $total_amount += $itemCalculations['total_amount'];
                }

                $invoice->update([
                    'invoice_amount_nvat' => $total_amount_nvat,
                    'invoice_vat_amount' => $total_vat_amount,
                    'invoice_total_amount' => $total_amount,
                ]);
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Facture mise à jour avec succès.',
            'data' => $invoice->load(['company', 'customer', 'invoiceItems.product', 'paymentMethod']),
        ], Response::HTTP_OK);
    }

    /**
     * Valider et émettre une facture (Brouillon -> Validée)
     */
    public function validateInvoice(Request $request, Invoice $invoice)
    {
        $this->normalizePaymentType($request);

        if ($invoice->is_cancelled) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible de valider une facture annulée.',
            ], Response::HTTP_BAD_REQUEST);
        }

        if ($invoice->is_validated) {
            return response()->json([
                'success' => false,
                'message' => 'Cette facture est déjà validée.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $validated = $request->validate([
            'customer_id' => 'sometimes|exists:customers,id',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'payment_type' => 'sometimes|string|max:50',
            'payment_method_id' => 'nullable|integer|exists:payment_methods,id',
            'invoice_currency' => 'sometimes|string|max:3',
            'items' => 'sometimes|array|min:1',
            'items.*.product_id' => 'nullable|exists:products,id',
            'items.*.warehouse_product_id' => 'nullable|exists:warehouse_products,id',
            'items.*.item_designation' => 'required_with:items|string|max:255',
            'items.*.item_quantity' => 'required_with:items|numeric|min:0.01',
            'items.*.item_price' => 'required_with:items|numeric',
            'items.*.vat' => 'required_with:items|numeric|min:0|max:100',
            'items.*.item_ct' => 'nullable|numeric|min:0',
            'items.*.item_tl' => 'nullable|numeric|min:0',
        ]);

        try {
            DB::beginTransaction();

            $company = auth()->user()->company;
            if (! $company) {
                return response()->json([
                    'success' => false,
                    'message' => 'L\'utilisateur n\'est associé à aucune entreprise configurée.',
                ], Response::HTTP_FORBIDDEN);
            }

            // 1. Mettre à jour les données client / paiement si fournies
            if (isset($validated['customer_id'])) {
                $customer = Customer::findOrFail($validated['customer_id']);
                $invoice->customer_id = $customer->id;
                $invoice->customer_name = $customer->customer_name;
                $invoice->customer_TIN = $customer->customer_TIN;
                $invoice->customer_address = $customer->customer_address;
                $invoice->vat_customer_payer = $customer->vat_customer_payer;
            }

            if (isset($validated['warehouse_id'])) {
                $invoice->warehouse_id = $validated['warehouse_id'];
            }
            if (isset($validated['payment_type'])) {
                $invoice->payment_type = $validated['payment_type'];
            }
            if (isset($validated['payment_method_id'])) {
                $invoice->payment_method_id = $validated['payment_method_id'];
            }
            if (isset($validated['invoice_currency'])) {
                $invoice->invoice_currency = $validated['invoice_currency'];
            }

            // 2. Mettre à jour les items si fournis
            if (isset($validated['items'])) {
                $invoice->invoiceItems()->delete();

                foreach ($validated['items'] as $item) {
                    $itemCalculations = $this->calculateItemAmounts($item);
                    InvoiceItem::create([
                        'invoice_id' => $invoice->id,
                        'item_designation' => $item['item_designation'],
                        'item_quantity' => $item['item_quantity'],
                        'item_price' => $item['item_price'],
                        'item_ct' => $item['item_ct'] ?? 0,
                        'item_tl' => $item['item_tl'] ?? 0,
                        'item_ott_tax' => 0,
                        'item_tsce_tax' => 0,
                        'item_price_nvat' => $itemCalculations['price_nvat'],
                        'vat' => $item['vat'],
                        'item_price_wvat' => $itemCalculations['price_wvat'],
                        'item_total_amount' => $itemCalculations['total_amount'],
                        'product_id' => $item['product_id'] ?? null,
                        'purchase_price' => $this->resolveItemPurchasePrice($item, $invoice->warehouse_id),
                        'user_id' => auth()->id(),
                    ]);
                }

                $totals = $this->calculateTotals($validated['items']);
                $invoice->invoice_amount_nvat = $totals['total_ht'];
                $invoice->invoice_vat_amount = $totals['total_vat'];
                $invoice->invoice_total_amount = $totals['total_ttc'];
            }

            // 3. Vérification & Sortie de stock
            $itemsForStock = isset($validated['items'])
                ? $validated['items']
                : $invoice->invoiceItems->map(fn ($item) => [
                    'product_id' => $item->product_id,
                    'warehouse_product_id' => null,
                    'item_designation' => $item->item_designation,
                    'item_quantity' => $item->item_quantity,
                    'item_price' => $item->item_price,
                    'vat' => $item->vat,
                ])->toArray();

            $warehouseId = $invoice->warehouse_id;

            if ($invoice->invoice_type === 'FN') {
                $stockCheck = $this->stockService->checkStockAvailability($itemsForStock, $warehouseId);
                if ($stockCheck['has_error']) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Stock insuffisant pour certains articles lors de la validation.',
                        'stock_details' => $stockCheck['items'],
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            $stockMovements = null;
            if ($invoice->invoice_type === 'FN') {
                $stockMovements = $this->stockService->processSaleStockMovement(
                    $itemsForStock,
                    $invoice->id,
                    $invoice->invoice_number,
                    $warehouseId
                );
            }

            // 4. Enregistrement Paiement & Caisse si payé
            if ($invoice->invoice_type === 'FN' && in_array($invoice->payment_type, self::PAID_ON_VALIDATION_PAYMENT_TYPES, true)) {
                $paymentMethod = $this->autoPaymentMethod($invoice->payment_type, $invoice->paymentMethod);

                $cashRegister = null;
                if ($invoice->payment_type === '1') {
                    $cashRegister = CashRegister::openForInvoice($invoice);

                    if (! $cashRegister) {
                        DB::rollBack();

                        return response()->json([
                            'success' => false,
                            'message' => 'Ouvrez la caisse avant de valider une facture payée en espèces.',
                        ], Response::HTTP_UNPROCESSABLE_ENTITY);
                    }
                }

                $payment = Payment::create([
                    'invoice_id' => $invoice->id,
                    'amount' => $invoice->invoice_total_amount,
                    'payment_date' => now(),
                    'payment_method' => $paymentMethod,
                    'reference' => $invoice->invoice_number,
                    'note' => 'Paiement enregistré lors de la validation de la facture.',
                    'created_by' => auth()->id(),
                    'company_id' => $company->id,
                ]);

                if ($invoice->payment_type === '1' && $cashRegister) {
                    CashMovement::create([
                        'cash_register_id' => $cashRegister->id,
                        'invoice_id' => $invoice->id,
                        'payment_id' => $payment->id,
                        'type' => 'income',
                        'amount' => $payment->amount,
                        'description' => "Validation facture #{$invoice->invoice_number}",
                        'reference' => $invoice->invoice_number,
                        'created_by' => auth()->id(),
                    ]);
                }

                $invoice->payment_status = 'paid';
                $invoice->total_paid = $invoice->invoice_total_amount;
            }

            // 5. Signature OBR et validation
            $obr = new ObrService;
            $invoice->electronic_signature = $obr->generateInvoiceIdentifier($invoice->invoice_number, $invoice->invoice_date);
            $invoice->obr_submission_status = 'PENDING';
            $invoice->is_validated = true;
            $invoice->status = 'validated';
            $invoice->validated_at = now();
            $invoice->validated_by = auth()->id();
            $invoice->save();

            DB::commit();

            $invoice->load(['company', 'customer', 'paymentMethod', 'invoiceItems.product', 'payments']);
            $obrResult = $this->obrService->sendInvoiceIfSuperAdmin($invoice, $request->user());

            return response()->json([
                'success' => true,
                'message' => 'Facture validée avec succès.',
                'data' => [
                    'invoice' => $invoice->fresh(['customer', 'paymentMethod', 'invoiceItems.product', 'payments']),
                    'stock_movements' => $stockMovements,
                    'obr_result' => $obrResult,
                ],
            ], Response::HTTP_OK);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("Erreur lors de la validation de la facture #{$invoice->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de la validation de la facture: '.$e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Remove the specified invoice (soft delete).
     */
    public function destroy(Invoice $invoice)
    {
        $invoice->delete();

        return response()->json([
            'success' => true,
            'message' => 'Invoice deleted successfully',
        ], Response::HTTP_OK);
    }

    /**
     * Restore a soft-deleted invoice.
     */
    public function restore($id)
    {
        $invoice = Invoice::withTrashed()->findOrFail($id);
        $invoice->restore();

        return response()->json([
            'success' => true,
            'message' => 'Invoice restored successfully',
            'data' => $invoice,
        ], Response::HTTP_OK);
    }

    /**
     * Calculer les montants d'un item
     */
    /**
     * Instantané du prix d'achat réel au moment de la vente, pour le calcul du bénéfice.
     * Ligne de stock explicitement fournie > stock du produit dans l'entrepôt de la facture.
     */
    private function resolveItemPurchasePrice(array $item, ?int $warehouseId): float
    {
        $query = WarehouseProduct::query();

        if (! empty($item['warehouse_product_id'])) {
            $query->whereKey($item['warehouse_product_id']);
        } elseif (! empty($item['product_id'])) {
            $query->where('product_id', $item['product_id']);

            if ($warehouseId) {
                $query->where('warehouse_id', $warehouseId);
            }
        } else {
            return 0.0;
        }

        return (float) ($query->value('purchase_price') ?? 0);
    }

    private function calculateItemAmounts(array $item): array
    {
        $quantity = $item['item_quantity'];
        $priceHT = $item['item_price'];
        $vatRate = $item['vat'];

        $priceNVAT = $priceHT;
        $vatAmount = ($priceHT * $vatRate) / 100;
        $priceWVAT = $priceHT + $vatAmount;
        $totalAmount = $priceWVAT * $quantity;

        return [
            'price_nvat' => round($priceNVAT, 2),
            'vat_amount' => round($vatAmount, 2),
            'price_wvat' => round($priceWVAT, 2),
            'total_amount' => round($totalAmount, 2),
        ];
    }

    /**
     * Calculer les totaux de la facture
     */
    private function calculateTotals(array $items): array
    {
        $totalHT = 0;
        $totalVAT = 0;

        foreach ($items as $item) {
            $calculations = $this->calculateItemAmounts($item);
            $totalHT += $calculations['price_nvat'] * $item['item_quantity'];
            $totalVAT += $calculations['vat_amount'] * $item['item_quantity'];
        }

        return [
            'total_ht' => round($totalHT, 2),
            'total_vat' => round($totalVAT, 2),
            'total_ttc' => round($totalHT + $totalVAT, 2),
        ];
    }

    /**
     * Synchroniser les factures en attente vers OBR (appelé par cron job)
     */
    public function syncPendingInvoices()
    {
        $pendingInvoices = Invoice::with(['company', 'customer', 'invoiceItems.product'])
            ->where('obr_submission_status', 'PENDING')
            ->where('is_cancelled', false)
            ->whereIn('invoice_type', ['FN', 'FA', 'FC', 'RC'])
            ->orderBy('invoice_date')
            ->limit(50)
            ->get();

        $results = ['total' => $pendingInvoices->count(), 'success' => 0, 'failed' => 0, 'errors' => []];

        foreach ($pendingInvoices as $invoice) {
            $result = $this->obrService->addInvoice($invoice);

            if ($result['success']) {
                $results['success']++;
            } else {
                $results['failed']++;
                $results['errors'][] = [
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'message' => $result['message'],
                ];
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Synchronisation OBR terminée.',
            'data' => $results,
        ], Response::HTTP_OK);
    }

    /**
     * Renvoyer une facture rejetée à OBR
     */
    public function resendToObr(Invoice $invoice)
    {
        if ($invoice->is_cancelled) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible d\'envoyer une facture annulée.',
            ], Response::HTTP_BAD_REQUEST);
        }

        if ($invoice->obr_submission_status === 'ACCEPTED') {
            return response()->json([
                'success' => true,
                'message' => 'Cette facture a déjà été acceptée par OBR.',
                'data' => $invoice->load(['customer', 'latestObrLog']),
            ], Response::HTTP_OK);
        }

        $result = $this->obrService->addInvoice(
            $invoice->load(['company', 'customer', 'invoiceItems.product'])
        );

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'] ?? ($result['success'] ? 'Facture envoyée à OBR.' : 'Erreur OBR.'),
            'data' => [
                'invoice' => $invoice->fresh(['customer', 'latestObrLog']),
                'obr_result' => $result,
            ],
        ], $result['success'] ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST);
    }

    public function obrInvoices(Request $request)
    {
        $perPage = max(1, min((int) $request->input('per_page', 20), 100));
        $statusGroup = $request->input('status_group', 'all');
        $companyId = auth()->user()->company_id;

        $query = Invoice::with(['customer', 'latestObrLog'])
            ->withCount('invoiceItems')
            ->where('company_id', $companyId)
            ->orderBy('created_at', 'desc');

        if ($statusGroup === 'sent') {
            $query->where('is_cancelled', false)
                ->whereIn('obr_submission_status', ['ACCEPTED', 'SENT']);
        } elseif ($statusGroup === 'unsent') {
            $query->where('is_cancelled', false)
                ->whereIn('obr_submission_status', ['PENDING', 'REJECTED']);
        } elseif ($statusGroup === 'cancelled') {
            $query->where('is_cancelled', true);
        }

        if ($request->filled('obr_status') && $request->obr_status !== 'all') {
            $query->where('obr_submission_status', $request->obr_status);
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhere('obr_invoice_identifier', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_TIN', 'like', "%{$search}%");
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->paginate($perPage),
            'stats' => [
                'total' => Invoice::where('company_id', $companyId)->count(),
                'sent' => Invoice::where('company_id', $companyId)
                    ->where('is_cancelled', false)
                    ->whereIn('obr_submission_status', ['ACCEPTED', 'SENT'])
                    ->count(),
                'unsent' => Invoice::where('company_id', $companyId)
                    ->where('is_cancelled', false)
                    ->whereIn('obr_submission_status', ['PENDING', 'REJECTED'])
                    ->count(),
                'cancelled' => Invoice::where('company_id', $companyId)
                    ->where('is_cancelled', true)
                    ->count(),
            ],
        ], Response::HTTP_OK);
    }

    /**
     * Obtenir les statistiques de synchronisation OBR
     */
    public function obrStats()
    {
        $stats = [
            'pending' => Invoice::where('obr_submission_status', 'PENDING')
                ->whereIn('invoice_type', ['FN', 'FA', 'FC', 'RC'])
                ->count(),
            'accepted' => Invoice::where('obr_submission_status', 'ACCEPTED')->count(),
            'rejected' => Invoice::where('obr_submission_status', 'REJECTED')->count(),
            'recent_errors' => Invoice::where('obr_submission_status', 'REJECTED')
                ->orderBy('updated_at', 'desc')
                ->limit(5)
                ->get(['id', 'invoice_number', 'obr_response_message', 'updated_at']),
        ];

        return response()->json([
            'success' => true,
            'data' => $stats,
        ], Response::HTTP_OK);
    }

    /**
     * Annuler une facture avec retour de stock
     */
    public function cancelInvoice(Request $request, Invoice $invoice)
    {
        $validated = $request->validate([
            'motif' => 'required|string|max:500',
            'restore_stock' => 'boolean',
        ]);

        // Vérifier si la facture peut être annulée
        if ($invoice->is_cancelled) {
            return response()->json([
                'success' => false,
                'message' => 'Cette facture est déjà annulée',
            ], Response::HTTP_BAD_REQUEST);
        }

        $invoiceIdentifier = $invoice->obr_invoice_identifier ?: $invoice->electronic_signature;
        $requireObrCancel = in_array($invoice->obr_submission_status, ['ACCEPTED', 'SENT'], true)
            || ! empty($invoice->obr_invoice_identifier);
        $obrCancelResult = null;

        if ($requireObrCancel) {
            if (! $invoiceIdentifier) {
                return response()->json([
                    'success' => false,
                    'message' => 'Identifiant OBR introuvable pour annuler cette facture.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $obrCancelResult = $this->obrService->cancelInvoice($invoiceIdentifier, $validated['motif']);
            ObrLog::logInvoiceCancelled($invoice, $obrCancelResult, $validated['motif']);

            if (! $obrCancelResult['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $obrCancelResult['message'] ?? 'Annulation refusée par OBR.',
                    'data' => ['obr_result' => $obrCancelResult],
                ], Response::HTTP_BAD_REQUEST);
            }
        }

        try {
            DB::beginTransaction();

            // 1. Restaurer le stock si demandé et si c'était une vente POS
            $stockRestored = [];
            $shouldRestoreStock = $request->boolean('restore_stock', true);

            if ($shouldRestoreStock && $invoice->invoice_identifier === 'POS') {
                $stockRestored = $this->restoreStockFromInvoice($invoice, $validated['motif']);
            }

            // 2. Mettre à jour la facture
            $invoice->update([
                'is_cancelled' => true,
                'cancelled_at' => now(),
                'cancelled_by' => auth()->id(),
                'cancel_reason' => $validated['motif'],
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Facture annulée avec succès',
                'data' => [
                    'invoice' => $invoice->fresh(),
                    'stock_restored' => $stockRestored,
                    'obr_cancelled' => $requireObrCancel,
                    'obr_result' => $obrCancelResult,
                ],
            ], Response::HTTP_OK);

        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Erreur lors de l\'annulation de la facture.', [
                'invoice_id' => $invoice->id,
                'exception' => $e,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Erreur lors de l\'annulation',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Restaurer le stock après annulation de facture
     */
    private function restoreStockFromInvoice(Invoice $invoice, string $motif): array
    {
        $stockRestored = [];

        foreach ($invoice->invoiceItems as $item) {
            if (! $item->product_id) {
                continue;
            }

            // Trouver le mouvement de stock original
            $originalMovement = StockMovement::where('item_movement_invoice_ref', $invoice->invoice_number)
                ->where('product_id', $item->product_id)
                ->whereIn('item_movement_type', ['VENTE', 'SN'])
                ->first();

            if ($originalMovement) {
                // Créer un mouvement de retour (ER = Entrée Retour)
                $returnMovement = StockMovement::create([
                    'system_or_device_id' => $originalMovement->system_or_device_id,
                    'product_id' => $item->product_id,
                    'warehouse_id' => $originalMovement->warehouse_id,
                    'item_code' => $originalMovement->item_code,
                    'item_designation' => $originalMovement->item_designation,
                    'item_quantity' => $item->item_quantity,
                    'item_measurement_unit' => $originalMovement->item_measurement_unit,
                    'item_purchase_or_sale_price' => $item->item_price,
                    'item_purchase_or_sale_currency' => $invoice->invoice_currency ?? 'BIF',
                    'item_movement_type' => 'ER', // Entrée Retour
                    'item_movement_invoice_ref' => $invoice->invoice_number,
                    'item_movement_description' => "Retour après annulation - {$motif}",
                    'item_movement_date' => now(),
                    'obr_submission_status' => 'PENDING',
                    'company_id' => $invoice->company_id,
                    'user_id' => auth()->id(),
                    'created_by' => auth()->id(),
                    'created_by_id' => auth()->id(),
                ]);

                // Mettre à jour le stock dans l'entrepôt
                $warehouseProduct = WarehouseProduct::where('warehouse_id', $originalMovement->warehouse_id)
                    ->where('product_id', $item->product_id)
                    ->first();

                if ($warehouseProduct) {
                    $warehouseProduct->increment('quantity', $item->item_quantity);
                }

                $stockRestored[] = [
                    'product_id' => $item->product_id,
                    'product_name' => $originalMovement->item_designation,
                    'quantity_restored' => $item->item_quantity,
                    'warehouse_id' => $originalMovement->warehouse_id,
                    'movement_id' => $returnMovement->id,
                ];
            }
        }

        return $stockRestored;
    }

    /**
     * Remplace un libellé de mode de paiement (« mobile », « cash »…) par son code.
     */
    private function normalizePaymentType(Request $request): void
    {
        $paymentType = $request->input('payment_type');

        if (is_string($paymentType) && isset(self::PAYMENT_TYPE_ALIASES[strtolower($paymentType)])) {
            $request->merge(['payment_type' => self::PAYMENT_TYPE_ALIASES[strtolower($paymentType)]]);
        }
    }

    /**
     * Méthode du paiement enregistré automatiquement selon le mode de paiement de la facture.
     */
    private function autoPaymentMethod(string $paymentType, ?PaymentMethod $paymentMethod): string
    {
        return match ($paymentType) {
            '1' => 'cash',
            '2' => 'bank_transfer',
            default => $paymentMethod?->method_type === 'other' ? 'other' : 'mobile_money',
        };
    }
}
