<?php

use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Les factures payées par argent électronique restaient « impayées » :
     * on enregistre le paiement manquant pour celles déjà validées.
     */
    public function up(): void
    {
        Invoice::withoutGlobalScopes()
            ->with('paymentMethod')
            ->where('invoice_type', 'FN')
            ->where('payment_type', '4')
            ->where('is_validated', true)
            ->where(fn ($q) => $q->where('is_cancelled', false)->orWhereNull('is_cancelled'))
            ->where(fn ($q) => $q->where('payment_status', '!=', 'paid')->orWhereNull('payment_status'))
            ->each(function (Invoice $invoice) {
                $remaining = (float) $invoice->invoice_total_amount - (float) $invoice->payments()->sum('amount');
                if ($remaining <= 0) {
                    $invoice->updatePaymentStatus();

                    return;
                }

                Payment::create([
                    'invoice_id' => $invoice->id,
                    'amount' => $remaining,
                    'payment_date' => $invoice->validated_at ?? $invoice->created_at,
                    'payment_method' => $invoice->paymentMethod?->method_type === 'other' ? 'other' : 'mobile_money',
                    'reference' => $invoice->invoice_number,
                    'note' => 'Paiement électronique enregistré automatiquement (correction).',
                    'created_by' => $invoice->validated_by ?? $invoice->user_id,
                    'company_id' => $invoice->company_id,
                ]);
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Payment::withoutGlobalScopes()
            ->where('note', 'Paiement électronique enregistré automatiquement (correction).')
            ->get()
            ->each->forceDelete();
    }
};
