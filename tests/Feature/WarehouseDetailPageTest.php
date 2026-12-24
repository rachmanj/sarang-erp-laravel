<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\InventoryWarehouseStock;
use App\Models\ProductCategory;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WarehouseDetailPageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Warehouse $warehouse;

    private ProductCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();

        $this->user = User::factory()->create([
            'username' => 'whdetailuser',
            'password' => bcrypt('password'),
        ]);
        $this->user->givePermissionTo('warehouse.view');

        $this->warehouse = Warehouse::query()->create([
            'code' => 'CLK307-WH',
            'name' => 'CLK307 Warehouse',
            'address' => 'Test address',
            'is_active' => true,
        ]);

        $this->category = ProductCategory::query()->create([
            'code' => 'CLK307-CAT',
            'name' => 'CLK307 Category',
            'description' => 'Category for warehouse detail tests',
            'is_active' => true,
        ]);
    }

    private function createItem(string $code = 'CLK307-ITEM'): InventoryItem
    {
        return InventoryItem::query()->create([
            'code' => $code,
            'name' => 'CLK307 Test Item',
            'category_id' => $this->category->id,
            'default_warehouse_id' => $this->warehouse->id,
            'unit_of_measure' => 'pcs',
            'purchase_price' => 1000,
            'selling_price' => 1500,
            'valuation_method' => 'fifo',
            'item_type' => 'item',
            'is_active' => true,
        ]);
    }

    private function createStockRow(InventoryItem $item, int $quantityOnHand, int $reorderPoint): InventoryWarehouseStock
    {
        return InventoryWarehouseStock::query()->create([
            'item_id' => $item->id,
            'warehouse_id' => $this->warehouse->id,
            'quantity_on_hand' => $quantityOnHand,
            'reserved_quantity' => 0,
            'available_quantity' => $quantityOnHand,
            'min_stock_level' => 0,
            'max_stock_level' => 100,
            'reorder_point' => $reorderPoint,
        ]);
    }

    public function test_warehouse_show_is_ok_and_lists_item_code(): void
    {
        $item = $this->createItem('CLK307-ITEM');
        $this->createStockRow($item, 5, 10);

        $response = $this->actingAs($this->user)->get(route('warehouses.show', $this->warehouse->id));

        $response->assertOk();
        $response->assertSee('CLK307-ITEM');
    }

    public function test_low_stock_page_is_ok(): void
    {
        $item = $this->createItem('CLK307-LOW');
        $this->createStockRow($item, 0, 10);

        $response = $this->actingAs($this->user)->get(route('warehouses.low-stock'));

        $response->assertOk();
        $response->assertSee('CLK307-LOW');
    }

    public function test_warehouse_show_survives_missing_item_row(): void
    {
        // Defensive: a stock row pointing to a non-existent item must not crash the page.
        // inventory_warehouse_stock.item_id has a FK (onDelete cascade), so an orphan row is
        // only possible if the FK is absent; when it is enforced we skip instead of forcing it.
        try {
            DB::table('inventory_warehouse_stock')->insert([
                'item_id' => 999999,
                'warehouse_id' => $this->warehouse->id,
                'quantity_on_hand' => 5,
                'reserved_quantity' => 0,
                'available_quantity' => 5,
                'min_stock_level' => 0,
                'max_stock_level' => 100,
                'reorder_point' => 10,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // FK constraint (onDelete cascade) prevents orphan rows on this schema.
            $this->markTestSkipped('FK constraint prevents orphan inventory_warehouse_stock rows; defensive case skipped.');
        }

        $show = $this->actingAs($this->user)->get(route('warehouses.show', $this->warehouse->id));
        $show->assertOk();

        $lowStock = $this->actingAs($this->user)->get(route('warehouses.low-stock'));
        $lowStock->assertOk();
    }

    public function test_low_stock_specific_warehouse_is_ok(): void
    {
        $item = $this->createItem('CLK307-SPEC');
        $this->createStockRow($item, 2, 10);

        $response = $this->actingAs($this->user)->get(route('warehouses.low-stock-specific', $this->warehouse->id));

        $response->assertOk();
    }
}
