<?php

namespace Tests\Feature;

use App\Models\CashMovement;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ElectronicInvoicePaymentTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create();
        $this->user = User::factory()->create(['company_id' => $this->company->id]);
    }

    private function makeInvoice(string $paymentType, array $attributes = []): Invoice
    {
        return Invoice::factory()->create([
            'company_id' => $this->company->id,
            'customer_id' => Customer::factory()->create(['company_id' => $this->company->id])->id,
            'user_id' => $this->user->id,
            'invoice_type' => 'FN',
            'payment_type' => $paymentType,
            'payment_method_id' => null,
            'invoice_total_amount' => 1000,
            'total_paid' => 0,
            'payment_status' => 'unpaid',
            'is_validated' => false,
            'is_cancelled' => false,
            ...$attributes,
        ]);
    }

    public function test_validated_electronic_invoice_is_paid_without_cash_movement(): void
    {
        $invoice = $this->makeInvoice('4');

        $this->actingAs($this->user);
        $this->postJson("/api/invoices/{$invoice->id}/validate")->assertOk();

        $invoice->refresh();
        $this->assertSame('paid', $invoice->payment_status);
        $this->assertEquals(1000, $invoice->total_paid);
        $payment = Payment::where('invoice_id', $invoice->id)->sole();
        $this->assertSame('mobile_money', $payment->payment_method);
        $this->assertSame(0, CashMovement::count());
    }

    public function test_electronic_payment_method_of_type_other_is_kept(): void
    {
        $this->actingAs($this->user);
        $method = PaymentMethod::create([
            'name' => 'Carte prépayée',
            'method_type' => 'other',
            'is_active' => true,
        ]);
        $invoice = $this->makeInvoice('4', ['payment_method_id' => $method->id]);

        $this->postJson("/api/invoices/{$invoice->id}/validate")->assertOk();

        $this->assertSame('other', Payment::where('invoice_id', $invoice->id)->sole()->payment_method);
    }

    public function test_credit_invoice_stays_unpaid_after_validation(): void
    {
        $invoice = $this->makeInvoice('3');

        $this->actingAs($this->user);
        $this->postJson("/api/invoices/{$invoice->id}/validate")->assertOk();

        $this->assertSame('unpaid', $invoice->fresh()->payment_status);
        $this->assertSame(0, Payment::count());
    }

    public function test_correction_migration_marks_existing_electronic_invoices_as_paid(): void
    {
        $electronic = $this->makeInvoice('4', ['is_validated' => true]);
        $cancelled = $this->makeInvoice('4', ['is_validated' => true, 'is_cancelled' => true]);
        $credit = $this->makeInvoice('3', ['is_validated' => true]);
        $draft = $this->makeInvoice('4');

        $migration = require database_path('migrations/2026_11_20_164924_mark_electronic_invoices_as_paid.php');
        $migration->up();

        $this->assertSame('paid', $electronic->fresh()->payment_status);
        $this->assertSame('unpaid', $cancelled->fresh()->payment_status);
        $this->assertSame('unpaid', $credit->fresh()->payment_status);
        $this->assertSame('unpaid', $draft->fresh()->payment_status);
        $this->assertSame(1, Payment::count());

        $migration->down();
        $this->assertSame('unpaid', $electronic->fresh()->payment_status);
    }

    private function createServiceInvoice(string $paymentType): Invoice
    {
        $this->actingAs($this->user);

        $response = $this->postJson('/api/invoices', [
            'invoice_type' => 'FN',
            'invoice_action' => 'SERVICE',
            'invoice_currency' => 'BIF',
            'payment_type' => $paymentType,
            'customer_id' => Customer::factory()->create(['company_id' => $this->company->id])->id,
            'items' => [[
                'item_designation' => 'Prestation',
                'item_quantity' => 1,
                'item_price' => 1000,
                'vat' => 0,
            ]],
        ])->assertCreated();

        return Invoice::findOrFail($response->json('data.id') ?? $response->json('data.invoice.id'));
    }

    public function test_service_invoice_paid_by_mobile_money_label_is_paid(): void
    {
        $invoice = $this->createServiceInvoice('mobile');

        $this->assertSame('4', $invoice->payment_type);
        $this->assertSame('paid', $invoice->payment_status);
        $this->assertEquals(1000, $invoice->total_paid);
        $this->assertSame('mobile_money', Payment::where('invoice_id', $invoice->id)->sole()->payment_method);
        $this->assertSame(0, CashMovement::count());
    }

    public function test_service_invoice_paid_by_electronic_code_is_paid(): void
    {
        $invoice = $this->createServiceInvoice('4');

        $this->assertSame('paid', $invoice->payment_status);
    }

    public function test_service_invoice_payment_labels_are_stored_as_codes(): void
    {
        $this->assertSame('1', $this->createServiceInvoice('cash')->payment_type);
        $this->assertSame('2', $this->createServiceInvoice('banque')->payment_type);
    }

    public function test_validating_with_mobile_label_marks_the_invoice_paid(): void
    {
        $invoice = $this->makeInvoice('1');

        $this->actingAs($this->user);
        $this->postJson("/api/invoices/{$invoice->id}/validate", ['payment_type' => 'mobile'])->assertOk();

        $invoice->refresh();
        $this->assertSame('4', $invoice->payment_type);
        $this->assertSame('paid', $invoice->payment_status);
        $this->assertSame(0, CashMovement::count());
    }

    public function test_correction_migration_pays_service_invoices_saved_with_mobile_label(): void
    {
        $mobile = $this->makeInvoice('mobile', ['is_validated' => true]);
        $cash = $this->makeInvoice('cash', ['is_validated' => true]);
        $alreadyPaid = $this->makeInvoice('4', ['is_validated' => true, 'payment_status' => 'paid', 'total_paid' => 1000]);
        $alreadyPaid->payments()->create([
            'amount' => 1000,
            'payment_date' => now(),
            'payment_method' => 'mobile_money',
            'created_by' => $this->user->id,
            'company_id' => $this->company->id,
        ]);

        $migration = require database_path('migrations/2026_12_05_072131_normalize_invoice_payment_types_and_pay_electronic_invoices.php');
        $migration->up();

        $this->assertSame('4', $mobile->fresh()->payment_type);
        $this->assertSame('paid', $mobile->fresh()->payment_status);
        $this->assertSame('1', $cash->fresh()->payment_type);
        $this->assertSame('unpaid', $cash->fresh()->payment_status);
        $this->assertSame(1, Payment::where('invoice_id', $alreadyPaid->id)->count());
        $this->assertSame(2, Payment::count());

        $migration->down();
        $this->assertSame('unpaid', $mobile->fresh()->payment_status);
        $this->assertSame(1, Payment::count());
    }
}
