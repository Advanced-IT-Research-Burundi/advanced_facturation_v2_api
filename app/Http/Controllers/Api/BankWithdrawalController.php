<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankWithdrawal;
use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\Company;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Sorties de la caisse Banque : vers la banque (validée par un admin)
 * ou vers la caisse d'un utilisateur (validée par le destinataire).
 */
class BankWithdrawalController extends Controller
{
    /**
     * Liste des sorties : toutes avec l'accès complet, sinon celles reçues ou demandées
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'status' => 'nullable|in:pending,accepted,rejected,cancelled',
            'destination' => 'nullable|in:bank,user_cash',
            'per_page' => 'nullable|integer',
        ]);

        $user = $request->user();
        $companyId = $user->company_id;
        $hasFullAccess = $this->hasFullCashAccess($user);
        $perPage = max(1, min((int) $request->get('per_page', 25), 100));

        $withdrawals = BankWithdrawal::with(['toUser:id,name', 'createdBy:id,name', 'validatedBy:id,name'])
            ->where('company_id', $companyId)
            ->when(! $hasFullAccess, function ($query) use ($user) {
                $query->where(fn ($q) => $q->where('to_user_id', $user->id)->orWhere('created_by', $user->id));
            })
            ->when($request->filled('start_date'), fn ($q) => $q->whereDate('transfer_date', '>=', $request->start_date))
            ->when($request->filled('end_date'), fn ($q) => $q->whereDate('transfer_date', '<=', $request->end_date))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('destination'), fn ($q) => $q->where('destination', $request->destination))
            ->orderByDesc('transfer_date')
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $incomingPending = BankWithdrawal::where('company_id', $companyId)
            ->where('destination', 'user_cash')
            ->where('to_user_id', $user->id)
            ->where('status', 'pending')
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(amount), 0) as total')
            ->first();

        return response()->json([
            'success' => true,
            'data' => [
                'has_full_access' => $hasFullAccess,
                'can_validate_bank' => $this->isAdminUser($user),
                'available' => $hasFullAccess ? BankWithdrawal::availableBankBalance($companyId) : null,
                'incoming_pending' => [
                    'count' => (int) $incomingPending->count,
                    'total' => (float) $incomingPending->total,
                ],
                'withdrawals' => $withdrawals,
            ],
        ]);
    }

    /**
     * Demande de sortie de la caisse Banque (en attente de validation)
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'destination' => 'required|in:bank,user_cash',
            'to_user_id' => 'required_if:destination,user_cash|nullable|integer',
            'amount' => 'required|numeric|min:0.01',
            'bank_name' => 'nullable|string|max:255',
            'reference' => 'nullable|string|max:255',
            'note' => 'nullable|string|max:255',
        ]);

        $user = $request->user();
        $companyId = $user->company_id;

        if (! $this->hasFullCashAccess($user)) {
            return $this->error("Vous n'avez pas l'accès complet à la gestion de caisse.", 403);
        }

        $toUser = null;
        if ($request->destination === 'user_cash') {
            $toUser = User::where('company_id', $companyId)->find($request->to_user_id);
            if (! $toUser) {
                return $this->error('Utilisateur introuvable.', 404);
            }
            if ($toUser->id === $user->id && ! $this->isAdminUser($user)) {
                return $this->error('Vous ne pouvez pas transférer la Banque vers votre propre caisse.', 403);
            }
        }

        return DB::transaction(function () use ($request, $user, $companyId, $toUser) {
            // Sérialiser les sorties de la société pour ne jamais dépasser le solde
            Company::whereKey($companyId)->lockForUpdate()->first();

            $available = BankWithdrawal::availableBankBalance($companyId);
            if ((float) $request->amount > $available) {
                return $this->error('Montant supérieur au disponible en Banque ('.number_format($available, 2, ',', ' ').' FBU).', 422);
            }

            $withdrawal = BankWithdrawal::create([
                'company_id' => $companyId,
                'destination' => $request->destination,
                'to_user_id' => $toUser?->id,
                'created_by' => $user->id,
                'amount' => $request->amount,
                'transfer_date' => Carbon::today(),
                'bank_name' => $request->destination === 'bank' ? $request->bank_name : null,
                'reference' => $request->reference,
                'note' => $request->note,
                'status' => 'pending',
            ]);

            $message = $request->destination === 'bank'
                ? "Sortie vers la banque envoyée, en attente de validation par l'administrateur"
                : 'Transfert envoyé, en attente de validation par le destinataire';

            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => $withdrawal->load(['toUser:id,name', 'createdBy:id,name']),
            ], 201);
        });
    }

    /**
     * Validation : l'admin pour la banque, le destinataire pour une caisse utilisateur
     */
    public function accept(Request $request, $id): JsonResponse
    {
        $user = $request->user();

        return DB::transaction(function () use ($user, $id) {
            Company::whereKey($user->company_id)->lockForUpdate()->first();

            $withdrawal = BankWithdrawal::where('company_id', $user->company_id)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($check = $this->checkCanValidate($withdrawal, $user)) {
                return $check;
            }

            if ((float) $withdrawal->amount > BankWithdrawal::availableBankBalance($user->company_id, $withdrawal->id)) {
                return $this->error("La caisse Banque n'a plus assez de fonds pour cette sortie.", 422);
            }

            $movement = null;
            if ($withdrawal->destination === 'user_cash') {
                $register = $this->openRegister($user->company_id);
                if (! $register) {
                    return $this->error('Aucune caisse ouverte.', 422);
                }

                $movement = CashMovement::create([
                    'cash_register_id' => $register->id,
                    'type' => 'adjustment',
                    'amount' => (float) $withdrawal->amount,
                    'description' => 'Transfert reçu de la Banque'.($withdrawal->reference ? ' - '.$withdrawal->reference : ''),
                    'reference' => 'BNK-OUT-'.$withdrawal->id,
                    'created_by' => $withdrawal->to_user_id,
                ]);
            }

            $withdrawal->update([
                'status' => 'accepted',
                'validated_by' => $user->id,
                'validated_at' => now(),
                'cash_register_id' => $movement?->cash_register_id,
                'cash_movement_id' => $movement?->id,
            ]);

            $message = $withdrawal->destination === 'bank'
                ? 'Sortie vers la banque validée'
                : 'Transfert validé, montant ajouté à votre caisse';

            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => $withdrawal->fresh(['toUser:id,name', 'createdBy:id,name', 'validatedBy:id,name']),
            ]);
        });
    }

    /**
     * Refus : l'admin pour la banque, le destinataire pour une caisse utilisateur
     */
    public function reject(Request $request, $id): JsonResponse
    {
        $user = $request->user();

        return DB::transaction(function () use ($user, $id) {
            $withdrawal = BankWithdrawal::where('company_id', $user->company_id)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($check = $this->checkCanValidate($withdrawal, $user)) {
                return $check;
            }

            $withdrawal->update([
                'status' => 'rejected',
                'validated_by' => $user->id,
                'validated_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Sortie refusée',
            ]);
        });
    }

    /**
     * Le demandeur (ou un admin) annule une sortie en attente
     */
    public function cancel(Request $request, $id): JsonResponse
    {
        $user = $request->user();

        return DB::transaction(function () use ($user, $id) {
            $withdrawal = BankWithdrawal::where('company_id', $user->company_id)
                ->lockForUpdate()
                ->findOrFail($id);

            if ($withdrawal->created_by !== $user->id && ! $this->isAdminUser($user)) {
                return $this->error('Seul le demandeur peut annuler cette sortie.', 403);
            }
            if ($withdrawal->status !== 'pending') {
                return $this->error("Cette sortie n'est plus en attente.", 422);
            }

            $withdrawal->update(['status' => 'cancelled']);

            return response()->json([
                'success' => true,
                'message' => 'Sortie annulée',
            ]);
        });
    }

    private function checkCanValidate(BankWithdrawal $withdrawal, User $user): ?JsonResponse
    {
        if ($withdrawal->destination === 'bank' && ! $this->isAdminUser($user)) {
            return $this->error("Seul l'administrateur peut valider une sortie vers la banque.", 403);
        }
        if ($withdrawal->destination === 'user_cash' && $withdrawal->to_user_id !== $user->id) {
            return $this->error('Seul le destinataire peut valider ou refuser ce transfert.', 403);
        }
        if ($withdrawal->status !== 'pending') {
            return $this->error("Cette sortie n'est plus en attente.", 422);
        }

        return null;
    }

    private function openRegister(int $companyId): ?CashRegister
    {
        return CashRegister::where('company_id', $companyId)
            ->where('status', 'open')
            ->whereNull('hotel_section')
            ->first();
    }

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
        ], $status);
    }

    /**
     * Accès complet à la caisse : admin ou permission "finance"
     */
    private function hasFullCashAccess(User $user): bool
    {
        return $this->isAdminUser($user)
            || $user->roles->contains(fn ($role) => in_array('finance', $role->permissions ?? []));
    }

    private function isAdminUser(User $user): bool
    {
        return $user->roles->contains(function ($role) {
            $name = strtolower($role->name ?? '');
            $label = strtolower($role->label ?? '');

            return in_array($name, ['admin', 'super_admin'])
                || in_array($label, ['administrateur', 'super administrateur']);
        });
    }
}
