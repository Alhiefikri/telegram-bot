<?php

namespace Tests\Unit;

use App\Models\Supplier;
use App\Models\SupplierCatalogItem;
use App\Services\Admin\AdminProductWorkspaceData;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AdminProductWorkspaceSupplierCostTest extends TestCase
{
    #[DataProvider('supplierCosts')]
    public function test_catalog_cost_keeps_native_amount_and_only_converts_with_a_valid_rate(
        ?string $itemCurrency, string $walletCurrency, string $rate, ?string $usdRate, ?int $micros, array $expected,
    ): void {
        $item = new SupplierCatalogItem(['currency' => $itemCurrency, 'unit_price_micros' => $micros]);
        $item->setRelation('supplier', new Supplier(['currency' => $walletCurrency, 'exchange_rate_idr' => $rate]));

        $this->assertSame($expected, app(AdminProductWorkspaceData::class)->catalogCost($item, $usdRate));
    }

    public static function supplierCosts(): array
    {
        return [
            'legacy SKU uses wallet currency' => [null, 'USDT', '15789.8', null, 3_925_000,
                ['unit' => '3.925', 'currency' => 'USDT', 'idr' => 61975, 'usd' => '3.925000', 'implausible' => false]],
            'smallest USDT increment rounds up to a rupiah' => ['USDT', 'USDT', '16000', null, 1,
                ['unit' => '0.000001', 'currency' => 'USDT', 'idr' => 1, 'usd' => '0.000001', 'implausible' => false]],
            'zero is an observed price' => ['USD', 'USD', '16000', null, 0,
                ['unit' => '0', 'currency' => 'USD', 'idr' => 0, 'usd' => '0.000000', 'implausible' => false]],
            'missing price stays missing' => ['USDT', 'USDT', '16000', null, null,
                ['unit' => null, 'currency' => 'USDT', 'idr' => null, 'usd' => null, 'implausible' => false]],
            'other currency uses stored USD rate for estimate' => ['VND', 'VND', '0.692308', '16000', 69_000_000_000,
                ['unit' => '69000', 'currency' => 'VND', 'idr' => 47770, 'usd' => '2.985625', 'implausible' => false]],
            'missing USD rate still allows rupiah conversion' => ['VND', 'VND', '0.692308', null, 69_000_000_000,
                ['unit' => '69000', 'currency' => 'VND', 'idr' => 47770, 'usd' => null, 'implausible' => false]],
            'implausible conversion retains native price' => ['VND', 'VND', '18000', '16000', 69_000_000_000,
                ['unit' => '69000', 'currency' => 'VND', 'idr' => null, 'usd' => null, 'implausible' => true]],
            'mismatched wallet currency cannot convert a SKU' => ['USD', 'VND', '0.692308', '16000', 1_250_000,
                ['unit' => '1.25', 'currency' => 'USD', 'idr' => null, 'usd' => '1.250000', 'implausible' => true]],
        ];
    }
}
