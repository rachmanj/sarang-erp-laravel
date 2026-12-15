<?php

namespace Tests\Feature;

use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderLine;
use App\Models\InventoryItem;
use App\Models\InventoryWarehouseStock;
use App\Models\ProductCategory;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DeliveryService;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DeliveryCancelStockWarehouseTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Warehouse $mainWarehouse;

    private Warehouse $branchWarehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->actor = User::factory()->create();
        $this->actingAs($this->actor);

        $this->mainWarehouse = Warehouse::query()->where('code', 'WH001')->firstOrFail();
        $this->branchWarehouse = Warehouse::query()->where('code', 'WH002')->firstOrFail();
    }

    private function createItemWithDefaultBranchAndMainStock(int $mainStock): InventoryItem
    {
        $category = ProductCategory::query()->firstOrFail();
        $currencyId = (int) DB::table('currencies')->value('id');

        $item = InventoryItem::query()->create([
            'code' => 'T-CANCEL-WH-'.uniqid(),
            'name' => 'Cancel Warehouse Restore Test Item',
            'category_id' => $category->id,
            'default_warehouse_id' => $this->branchWarehouse->id,
            'unit_of_measure' => 'EA',
            'purchase_currency_id' => $currencyId,
            'selling_currency_id' => $currencyId,
            'purchase_price' => 1000,
            'selling_price' => 1200,
            'valuation_method' => 'fifo',
            'item_type' => 'item',
            'is_active' => true,
        ]);

        if ($mainStock > 0) {
            app(InventoryService::class)->processPurchaseTransaction(
                $item->id,
                $mainStock,
                1000.0,
                'purchase_invoice',
                null,
                'Main stock seed',
                $this->mainWarehouse->id
            );
        }

        return $item->fresh();
    }

    private function createPendingDeliveryOrder(InventoryItem $item, Warehouse $shipFromWarehouse, int $orderedQty): DeliveryOrder
    {
        $bpId = (int) DB::table('business_partners')->value('id');
        $entityId = (int) DB::table('company_entities')->value('id');
        $currencyId = (int) DB::table('currencies')->value('id');
        $revenueAccountId = (int) DB::table('accounts')->where('code', '4.1.1.01')->value('id');

        $so = SalesOrder::query()->create([
            'order_no' => 'T-SO-CANCEL-'.uniqid(),
            'date' => now()->toDateString(),
            'business_partner_id' => $bpId,
            'company_entity_id' => $entityId,
            'currency_id' => $currencyId,
            'exchange_rate' => 1,
            'warehouse_id' => $shipFromWarehouse->id,
            'status' => 'processing',
            'approval_status' => 'approved',
            'total_amount' => 100000,
            'created_by' => $this->actor->id,
        ]);

        $soLine = SalesOrderLine::query()->create([
            'order_id' => $so->id,
            'account_id' => $revenueAccountId,
            'inventory_item_id' => $item->id,
            'item_code' => $item->code,
            'item_name' => $item->name,
            'qty' => $orderedQty,
            'delivered_qty' => 0,
            'pending_qty' => $orderedQty,
            'unit_price' => 10000,
            'amount' => $orderedQty * 10000,
        ]);

        $deliveryOrder = DeliveryOrder::query()->create([
            'do_number' => 'T-DO-CANCEL-'.uniqid(),
            'sales_order_id' => $so->id,
            'business_partner_id' => $bpId,
            'company_entity_id' => $entityId,
            'warehouse_id' => $shipFromWarehouse->id,
            'delivery_address' => 'Test delivery address',
            'planned_delivery_date' => now()->toDateString(),
            'status' => 'draft',
            'approval_status' => 'pending',
            'created_by' => $this->actor->id,
        ]);

        DeliveryOrderLine::query()->create([
            'delivery_order_id' => $deliveryOrder->id,
            'sales_order_line_id' => $soLine->id,
            'inventory_item_id' => $item->id,
            'item_code' => $item->code,
            'item_name' => $item->name,
            'ordered_qty' => $orderedQty,
            'picked_qty' => 0,
            'unit_price' => 10000,
            'amount' => $orderedQty * 10000,
            'status' => 'pending',
        ]);

        return $deliveryOrder->fresh(['lines.inventoryItem']);
    }

    private function warehouseOnHand(int $itemId, int $warehouseId): int
    {
        return (int) (InventoryWarehouseStock::query()
            ->where('item_id', $itemId)
            ->where('warehouse_id', $warehouseId)
            ->value('quantity_on_hand') ?? 0);
    }

    public function test_cancel_restores_stock_to_delivery_warehouse(): void
    {
        $item = $this->createItemWithDefaultBranchAndMainStock(13);

        $this->assertSame(13, $this->warehouseOnHand($item->id, $this->mainWarehouse->id));
        $this->assertSame(0, $this->warehouseOnHand($item->id, $this->branchWarehouse->id));

        $deliveryOrder = $this->createPendingDeliveryOrder($item, $this->mainWarehouse, 8);

        $deliveryService = app(DeliveryService::class);
        $deliveryService->approveDeliveryOrder($deliveryOrder->id, $this->actor->id);

        $this->assertSame(5, $this->warehouseOnHand($item->id, $this->mainWarehouse->id));
        $this->assertSame(0, $this->warehouseOnHand($item->id, $this->branchWarehouse->id));

        $deliveryService->cancelDeliveryOrder($deliveryOrder->id, 'Test cancel restore');

        $this->assertSame(13, $this->warehouseOnHand($item->id, $this->mainWarehouse->id));
        $this->assertSame(0, $this->warehouseOnHand($item->id, $this->branchWarehouse->id));
    }

    public function test_reverse_restores_stock_to_delivery_warehouse(): void
    {
        $item = $this->createItemWithDefaultBranchAndMainStock(13);

        $this->assertSame(13, $this->warehouseOnHand($item->id, $this->mainWarehouse->id));
        $this->assertSame(0, $this->warehouseOnHand($item->id, $this->branchWarehouse->id));

        $deliveryOrder = $this->createPendingDeliveryOrder($item, $this->mainWarehouse, 8);

        $deliveryService = app(DeliveryService::class);
        $deliveryService->approveDeliveryOrder($deliveryOrder->id, $this->actor->id);
        $deliveryService->markAsDelivered($deliveryOrder->id, now()->toDateTimeString(), $this->actor->id);

        $this->assertSame(5, $this->warehouseOnHand($item->id, $this->mainWarehouse->id));
        $this->assertSame(0, $this->warehouseOnHand($item->id, $this->branchWarehouse->id));

        $deliveryService->reverseDeliveryOrder($deliveryOrder->id, 'Test reverse restore', $this->actor->id);

        $this->assertSame(13, $this->warehouseOnHand($item->id, $this->mainWarehouse->id));
        $this->assertSame(0, $this->warehouseOnHand($item->id, $this->branchWarehouse->id));
    }
}
