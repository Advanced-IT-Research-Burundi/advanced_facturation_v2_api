<?php

use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    private const NOTE = 'Paiement électronique enregistré automatiquement (correction factures de service).';

    /**
     * Libellés enregistrés par la facture de service à la place des codes de paiement.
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

    /**
     * Les factures de service payées par « Mobile Money » portaient le libellé « mobile »
     * au lieu du code 4 et restaient « impayées » : on remet les codes, puis on
     * enregistre le paiement manquant des factures électroniques validées.
     */
    public function up(): void
    {
        foreach (self::PAYMENT_TYPE_ALIASES as $alias => $code) {
            Invoice::withoutGlobalScopes()->where('payment_type', $alias)->update(['payment_type' => $code]);
        }

        Invoice::withoutGlobalScopes()
            ->with('paymentMethod')
            ->where('invoice_type', 'FN')
            ->where('payment_type', '4')
            ->where('is_validated', true)
            ->where(fn ($q) => $q->where('is_cancelled', false)->orWhereNull('is_cancelled'))
            ->where(fn ($q) => $q->where('payment_status', '!=', 'paid')->orWhereNull('payment_status'))
            ->each(function (Invoice $invoice) {
                $remaining = (float) $invoice->invoice_total_amount - (float) $invoice->payments()->withoutGlobalScopes()->sum('amount');

                if ($remaining > 0) {
                    Payment::create([
                        'invoice_id' => $invoice->id,
                        'amount' => $remaining,
                        'payment_date' => $invoice->validated_at ?? $invoice->created_at,
                        'payment_method' => $invoice->paymentMethod?->method_type === 'other' ? 'other' : 'mobile_money',
                        'reference' => $invoice->invoice_number,
                        'note' => self::NOTE,
                        'created_by' => $invoice->validated_by ?? $invoice->user_id,
                        'company_id' => $invoice->company_id,
                    ]);
                }

                $invoice->updatePaymentStatus();
            });
    }

    /**
     * Les codes de paiement restent normalisés ; seuls les paiements ajoutés sont retirés.
     */
    public function down(): void
    {
        Payment::withoutGlobalScopes()
            ->where('note', self::NOTE)
            ->get()
            ->each(function (Payment $payment) {
                $invoice = Invoice::withoutGlobalScopes()->find($payment->invoice_id);
                $payment->forceDelete();
                $invoice?->updatePaymentStatus();
            });
    }
};
