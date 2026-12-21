<?php

namespace Tests\Unit\Models;

use App\Models\OrderItem;
use App\Models\Product;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ManualStockAvailabilityTest extends TestCase
{
    #[DataProvider('availability')]
    public function test_manual_stock_counts_only_unreserved_numeric_units(int $stock, int $reserved, int $expected): void
    {
        $product = (new Product)->forceFill([
            'manual_stock' => true,
            'stock' => $stock,
            'reserved_stock' => $reserved,
            'local_stock_items_exists' => true,
            'local_available_stock_items_count' => 0,
            'supplier_available_stock' => 50,
            'supplier_available_until' => now()->addHour(),
        ]);

        $this->assertSame(0, $product->supplierAvailableStock());
        $this->assertSame($expected, $product->availableStock());
        $this->assertSame($expected > 0, $product->isAvailable());
    }

    public static function availability(): array
    {
        return [
            'unreserved' => [3, 0, 3],
            'partially reserved' => [3, 2, 1],
            'fully reserved' => [3, 3, 0],
            'zero stock' => [0, 0, 0],
        ];
    }

    public function test_manual_order_item_reserves_every_unit_without_credentials(): void
    {
        $item = new OrderItem(['quantity' => 3, 'local_quantity' => 3, 'supplier_quantity' => 0, 'manual_stock' => true]);

        $this->assertSame(3, $item->localStockQuantity());
        $this->assertArrayNotHasKey('manual_stock', $item->toArray());
    }
}
