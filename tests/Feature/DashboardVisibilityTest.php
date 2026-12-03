<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Customer $customer;

    protected User $cashier;

    protected User $colleague;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create();
        $this->customer = Customer::factory()->create(['company_id' => $this->company->id]);
        $this->cashier = User::factory()->create(['company_id' => $this->company->id]);
        $this->colleague = User::factory()->create(['company_id' => $this->company->id]);
        $this->admin = User::factory()->create(['company_id' => $this->company->id]);
        $this->admin->roles()->attach(Role::factory()->create(['name' => 'admin', 'permissions' => []]));

        $this->createInvoice($this->cashier, 1000, 'Produit caissier');
        $this->createInvoice($this->cashier, 700, 'Produit ancien', now()->subDays(40));
        $this->createInvoice($this->colleague, 500, 'Produit collègue');
    }

    private function createInvoice(User $user, float $amount, string $product, $createdAt = null): Invoice
    {
        $invoice = Invoice::factory()->create([
            'company_id' => $this->company->id,
            'customer_id' => $this->customer->id,
            'user_id' => $user->id,
            'invoice_type' => 'FN',
            'invoice_total_amount' => $amount,
            'invoice_vat_amount' => 0,
            'invoice_amount_nvat' => $amount,
        ]);
        $invoice->forceFill(['created_at' => $createdAt ?? now()])->save();

        InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id,
            'item_designation' => $product,
            'item_quantity' => 1,
            'item_total_amount' => $amount,
            'user_id' => $user->id,
        ]);

        return $invoice;
    }

    public function test_non_admin_dashboard_only_shows_own_invoices_of_last_30_days(): void
    {
        $this->actingAs($this->cashier);

        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('data.revenue.total', 1000)
            ->assertJsonPath('data.revenue.growth', 0)
            ->assertJsonCount(1, 'data.recent_invoices');

        $this->getJson('/api/analytics/dashboard-stats')
            ->assertOk()
            ->assertJsonPath('data.sales.current', 1000)
            ->assertJsonPath('data.sales.previous', 0)
            ->assertJsonPath('data.invoices.current', 1)
            ->assertJsonPath('data.sales.today', 1000);
    }

    public function test_non_admin_analytics_never_go_back_further_than_30_days(): void
    {
        $this->actingAs($this->cashier);
        $since = now()->subDays(90)->format('Y-m-d');
        $today = now()->format('Y-m-d');

        $this->getJson('/api/analytics/sales-chart?period=month')
            ->assertOk()
            ->assertJsonPath('data.totals.total_sales', 1000);

        $this->getJson("/api/analytics/top-customers?start_date={$since}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('data.total_revenue', 1000);

        $products = $this->getJson("/api/analytics/top-products?start_date={$since}&end_date={$today}")
            ->assertOk()
            ->json('data.products');
        $this->assertSame(['Produit caissier'], array_column($products, 'product_name'));
    }

    public function test_admin_still_sees_whole_company_history(): void
    {
        $this->actingAs($this->admin);
        $since = now()->subDays(90)->format('Y-m-d');
        $today = now()->format('Y-m-d');

        $this->getJson('/api/dashboard?limit=10')
            ->assertOk()
            ->assertJsonCount(3, 'data.recent_invoices');

        $this->getJson("/api/analytics/top-customers?start_date={$since}&end_date={$today}")
            ->assertOk()
            ->assertJsonPath('data.total_revenue', 2200);
    }
}
