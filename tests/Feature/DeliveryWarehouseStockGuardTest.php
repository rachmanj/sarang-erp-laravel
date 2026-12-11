<?php

namespace Tests\Feature;

use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderLine;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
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

class DeliveryWarehouseStockGuardTest extends TestCase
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

    /**
     * @return array{item: InventoryItem, branchStock: int, mainStock: int}
     */
    private function createItemWithWarehouseSplit(int $branchStock, int $mainStock): array
    {
        $category = ProductCategory::query()->firstOrFail();
        $currencyId = (int) DB::table('currencies')->value('id');

        $item = InventoryItem::query()->create([
            'code' => 'T-WH-GUARD-'.uniqid(),
            'name' => 'Warehouse Guard Test Item',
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

        $inventoryService = app(InventoryService::class);

        if ($branchStock > 0) {
            $inventoryService->processPurchaseTransaction(
                $item->id,
                $branchStock,
                1000.0,
                'purchase_invoice',
                null,
                'Branch stock seed',
                $this->branchWarehouse->id
            );
        }

        if ($mainStock > 0) {
            $inventoryService->processPurchaseTransaction(
                $item->id,
                $mainStock,
                1000.0,
                'purchase_invoice',
                null,
                'Main stock seed',
                $this->mainWarehouse->id
            );
        } elseif ($mainStock === 0) {
            InventoryWarehouseStock::query()->updateOrCreate(
                [
                    'item_id' => $item->id,
                    'warehouse_id' => $this->mainWarehouse->id,
                ],
                [
                    'quantity_on_hand' => 0,
                    'reserved_quantity' => 0,
                    'available_quantity' => 0,
                    'min_stock_level' => 0,
                    'max_stock_level' => 0,
                    'reorder_point' => 0,
                ]
            );
        } else {
            InventoryWarehouseStock::query()->updateOrCreate(
                [
                    'item_id' => $item->id,
                    'warehouse_id' => $this->mainWarehouse->id,
                ],
                [
                    'quantity_on_hand' => $mainStock,
                    'reserved_quantity' => 0,
                    'available_quantity' => $mainStock,
                    'min_stock_level' => 0,
                    'max_stock_level' => 0,
                    'reorder_point' => 0,
                ]
            );
            $item->refresh();
        }

        $item->refresh();

        return [
            'item' => $item,
            'branchStock' => $branchStock,
            'mainStock' => $mainStock,
        ];
    }

    private function createPendingDeliveryOrder(InventoryItem $item, Warehouse $shipFromWarehouse, int $orderedQty = 1): DeliveryOrder
    {
        $bpId = (int) DB::table('business_partners')->value('id');
        $entityId = (int) DB::table('company_entities')->value('id');
        $currencyId = (int) DB::table('currencies')->value('id');
        $revenueAccountId = (int) DB::table('accounts')->where('code', '4.1.1.01')->value('id');

        $so = SalesOrder::query()->create([
            'order_no' => 'T-SO-WHG-'.uniqid(),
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
            'do_number' => 'T-DO-WHG-'.uniqid(),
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

    public function test_approve_rejected_when_selected_warehouse_lacks_stock(): void
    {
        ['item' => $item] = $this->createItemWithWarehouseSplit(25, 0);

        $deliveryOrder = $this->createPendingDeliveryOrder($item, $this->mainWarehouse, 1);

        $blockers = app(DeliveryService::class)->getStockApprovalBlockers($deliveryOrder);

        $this->assertCount(1, $blockers);
        $this->assertStringContainsString($item->name, $blockers[0]);
        $this->assertStringContainsString($this->mainWarehouse->name, $blockers[0]);
        $this->assertStringContainsString('Available: 0', $blockers[0]);
        $this->assertStringContainsString('Required: 1', $blockers[0]);
    }

    public function test_approve_passes_and_reduces_only_selected_warehouse(): void
    {
        ['item' => $item] = $this->createItemWithWarehouseSplit(25, 0);

        $this->assertSame(25, (int) $item->fresh()->current_stock);
        $this->assertSame(25, $this->warehouseOnHand($item->id, $this->branchWarehouse->id));
        $this->assertSame(0, $this->warehouseOnHand($item->id, $this->mainWarehouse->id));

        $deliveryOrder = $this->createPendingDeliveryOrder($item, $this->branchWarehouse, 1);

        $deliveryService = app(DeliveryService::class);
        $this->assertSame([], $deliveryService->getStockApprovalBlockers($deliveryOrder));

        $deliveryService->approveDeliveryOrder($deliveryOrder->id, $this->actor->id);

        $item->refresh();
        $this->assertSame(24, (int) $item->current_stock);
        $this->assertSame(24, $this->warehouseOnHand($item->id, $this->branchWarehouse->id));
        $this->assertSame(0, $this->warehouseOnHand($item->id, $this->mainWarehouse->id));
    }

    public function test_sale_transaction_throws_for_empty_warehouse_but_can_opt_out(): void
    {
        ['item' => $item] = $this->createItemWithWarehouseSplit(10, 0);
        $inventoryService = app(InventoryService::class);

        $saleQty = 1;

        try {
            $inventoryService->processSaleTransaction(
                $item->id,
                $saleQty,
                1000.0,
                'delivery_order_line',
                88001,
                'Sale from empty main warehouse',
                $this->mainWarehouse->id
            );
            $this->fail('Expected warehouse stock guard exception.');
        } catch (\Exception $e) {
            $this->assertStringContainsString($this->mainWarehouse->name, $e->getMessage());
        }

        $countBefore = InventoryTransaction::query()
            ->where('item_id', $item->id)
            ->where('transaction_type', 'sale')
            ->count();

        $transaction = $inventoryService->processSaleTransaction(
            $item->id,
            $saleQty,
            1000.0,
            'delivery_order_line',
            88002,
            'Opt-out warehouse guard',
            $this->mainWarehouse->id,
            false
        );

        $this->assertInstanceOf(InventoryTransaction::class, $transaction);
        $this->assertSame(
            $countBefore + 1,
            InventoryTransaction::query()
                ->where('item_id', $item->id)
                ->where('transaction_type', 'sale')
                ->count()
        );
    }

    public function test_reversal_and_grpo_still_work(): void
    {
        ['item' => $item] = $this->createItemWithWarehouseSplit(15, 0);
        $inventoryService = app(InventoryService::class);
        $deliveryService = app(DeliveryService::class);

        $deliveryOrder = $this->createPendingDeliveryOrder($item, $this->branchWarehouse, 2);
        $deliveryService->approveDeliveryOrder($deliveryOrder->id, $this->actor->id);

        $this->assertSame(13, (int) $item->fresh()->current_stock);

        $deliveryService->cancelDeliveryOrder($deliveryOrder->id, 'Test cancel restore');

        $this->assertSame(15, (int) $item->fresh()->current_stock);
        $this->assertSame(15, $this->warehouseOnHand($item->id, $this->branchWarehouse->id));

        $inventoryService->processSaleTransaction(
            $item->id,
            5,
            1000.0,
            'delivery_order_line',
            88003,
            'Drive main negative with opt-out',
            $this->mainWarehouse->id,
            false
        );

        $this->assertSame(-5, $this->warehouseOnHand($item->id, $this->mainWarehouse->id));

        $inventoryService->processPurchaseTransaction(
            $item->id,
            3,
            1000.0,
            'goods_receipt',
            99001,
            'GRPO to negative main warehouse',
            $this->mainWarehouse->id
        );

        $this->assertSame(-2, $this->warehouseOnHand($item->id, $this->mainWarehouse->id));
        $this->assertSame(13, (int) $item->fresh()->current_stock);
    }
}
