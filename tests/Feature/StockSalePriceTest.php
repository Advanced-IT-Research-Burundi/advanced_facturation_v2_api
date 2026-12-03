<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * La page stock (et ses exports Excel/PDF) doit afficher le prix réellement
 * facturé au POS.
 */
class StockSalePriceTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create();
        $user = User::factory()->create(['company_id' => $this->company->id]);
        $this->actingAs($user);

        $this->warehouse = Warehouse::factory()->create(['company_id' => $this->company->id]);
        $product = Product::factory()->create([
            'company_id' => $this->company->id,
            'item_designation' => 'Produit test',
            'price' => 1500,
            'price_promo' => null,
        ]);

        $stock = WarehouseProduct::create([
            'product_id' => $product->id,
            'warehouse_id' => $this->warehouse->id,
            'quantity' => 10,
            'unit_price' => 1500,
            'price_promo' => 1200,
            'currency' => 'BIF',
            'user_id' => $user->id,
        ]);
        // Donnée historique : prix du stock différent du prix catalogue
        $stock->updateQuietly(['unit_price' => 1000]);
    }

    private function actingAsUserWithRole(string $roleName): void
    {
        $user = User::factory()->create(['company_id' => $this->company->id]);
        $user->roles()->attach(Role::factory()->create(['name' => $roleName, 'permissions' => []]));
        $this->actingAs($user->fresh());
    }

    private function dashboardSalePrice(): float
    {
        return (float) $this->getJson("/api/warehouses/{$this->warehouse->id}/dashboard")
            ->assertOk()
            ->json('data.stocks.0.sale_price');
    }

    private function posPrice(): float
    {
        return (float) $this->getJson("/api/pos-products?stock_id={$this->warehouse->id}")
            ->assertOk()
            ->json('data.0.price');
    }

    public function test_stock_page_shows_the_price_charged_at_the_pos(): void
    {
        $this->actingAsUserWithRole('admin');

        $this->assertSame(1500.0, $this->posPrice());
        $this->assertSame(1500.0, $this->dashboardSalePrice());
    }

    public function test_stock_page_shows_the_promo_price_charged_to_a_super_admin(): void
    {
        $this->actingAsUserWithRole('super_admin');

        $this->assertSame(1200.0, $this->posPrice());
        $this->assertSame(1200.0, $this->dashboardSalePrice());
    }

    public function test_falls_back_to_stock_price_when_product_has_no_price(): void
    {
        $this->actingAsUserWithRole('admin');
        Product::query()->update(['price' => 0]);

        $this->assertSame(1000.0, $this->posPrice());
        $this->assertSame(1000.0, $this->dashboardSalePrice());
    }
}
