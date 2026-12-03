<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Sortie d'argent de la caisse Banque, vers la banque ou vers la caisse d'un utilisateur.
 * Le montant ne sort de la caisse Banque qu'à la validation (admin pour la banque, destinataire pour un utilisateur).
 */
class BankWithdrawal extends Model
{
    protected $fillable = [
        'company_id',
        'destination',
        'to_user_id',
        'cash_register_id',
        'created_by',
        'amount',
        'transfer_date',
        'bank_name',
        'reference',
        'note',
        'status',
        'validated_by',
        'validated_at',
        'cash_movement_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'transfer_date' => 'date:Y-m-d',
        'validated_at' => 'datetime',
    ];

    const DESTINATIONS = [
        'bank' => 'Banque',
        'user_cash' => 'Caisse utilisateur',
    ];

    public function toUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }

    public function cashRegister(): BelongsTo
    {
        return $this->belongsTo(CashRegister::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function validatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    /**
     * Solde de la caisse Banque : transferts entrants validés moins sorties validées
     */
    public static function bankBalance(int $companyId): float
    {
        $in = (float) BankTransfer::where('company_id', $companyId)->where('status', 'accepted')->sum('amount');
        $out = (float) static::where('company_id', $companyId)->where('status', 'accepted')->sum('amount');

        return $in - $out;
    }

    /**
     * Montant de la caisse Banque disponible pour une nouvelle sortie (solde moins sorties en attente)
     */
    public static function availableBankBalance(int $companyId, ?int $exceptId = null): float
    {
        $pending = (float) static::where('company_id', $companyId)
            ->where('status', 'pending')
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->sum('amount');

        return max(0, static::bankBalance($companyId) - $pending);
    }
}
