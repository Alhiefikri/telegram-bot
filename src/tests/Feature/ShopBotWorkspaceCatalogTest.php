<?php

namespace Tests\Feature;

use App\Enums\SupplierProvider;
use App\Enums\UserRole;
use App\Models\Product;
use App\Models\ProductSupplierSource;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Suppliers\SupplierCatalogSync;
use Illuminate\Support\Facades\Http;
use Tests\Support\NonTransactionalDatabaseTestCase;

final class ShopBotWorkspaceCatalogTest extends NonTransactionalDatabaseTestCase
{
    public function test_synced_native_api_price_and_stock_reach_the_workspace_without_another_api_request(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Owner]));
        $product = Product::factory()->create();
        $supplier = Supplier::forceCreate([
            'name' => 'ToolOraX (ShopBot)', 'provider' => SupplierProvider::ToolOrax->value,
            'api_key' => 'fixture-shopbot-key', 'currency' => 'USD', 'exchange_rate_idr' => '15789.8',
            'is_active' => true, 'currency_confirmed' => true,
        ]);
        $base = SupplierProvider::ToolOrax->baseUrl();
        Http::preventStrayRequests();
        Http::fake([
            $base.'/me' => Http::response(['ok' => true, 'balance' => 100]),
            $base.'/products' => Http::response(['ok' => true, 'count' => 1, 'products' => [
                ['id' => 104, 'name' => 'Veo3 45K Credits (W25D)', 'unit_price' => 3.925, 'stock_count' => 20],
            ]]),
        ]);

        $synced = app(SupplierCatalogSync::class)->sync($supplier);
        $this->assertTrue($synced, $supplier->fresh()->last_error ?? 'ShopBot catalog did not sync.');
        ProductSupplierSource::forceCreate([
            'product_id' => $product->id, 'supplier_catalog_item_id' => $supplier->catalogItems()->sole()->id,
            'priority' => 10, 'is_active' => true,
        ]);

        $this->getJson(route('admin.products.workspace', $product))->assertOk()
            ->assertJsonPath('sources.0.catalog.external_id', '104')
            ->assertJsonPath('sources.0.supplier.is_fresh', true)
            ->assertJsonPath('sources.0.cost.currency', 'USD')
            ->assertJsonPath('sources.0.cost.unit', '3.925')
            ->assertJsonPath('sources.0.cost.idr', 61975)
            ->assertJsonPath('sources.0.catalog.stock', 20)
            ->assertDontSee('fixture-shopbot-key');
        Http::assertSentCount(2);
    }
}
