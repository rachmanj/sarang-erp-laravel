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

class WarehouseStockGuardLedgerTest extends TestCase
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

    private function createItem(): InventoryItem
    {
        $category = ProductCategory::query()->firstOrFail();
        $currencyId = (int) DB::table('currencies')->value('id');

        return InventoryItem::query()->create([
            'code' => 'T-LEDGER-'.uniqid(),
            'name' => 'Ledger Guard Test Item',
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
    }

    private function seedLedger(InventoryItem $item, Warehouse $warehouse, int $qty): void
    {
        app(InventoryService::class)->processPurchaseTransaction(
            $item->id,
            $qty,
            1000.0,
            'purchase_invoice',
            null,
            'Ledger seed',
            $warehouse->id
        );
    }

    private function setCache(InventoryItem $item, Warehouse $warehouse, int $qty): void
    {
        InventoryWarehouseStock::query()->updateOrCreate(
            [
                'item_id' => $item->id,
                'warehouse_id' => $warehouse->id,
            ],
            [
                'quantity_on_hand' => $qty,
                'reserved_quantity' => 0,
                'available_quantity' => $qty,
                'min_stock_level' => 0,
                'max_stock_level' => 0,
                'reorder_point' => 0,
            ]
        );
    }

    private function warehouseOnHand(int $itemId, int $warehouseId): int
    {
        return (int) (InventoryWarehouseStock::query()
            ->where('item_id', $itemId)
            ->where('warehouse_id', $warehouseId)
            ->value('quantity_on_hand') ?? 0);
    }

    private function ledgerStock(int $itemId, int $warehouseId): int
    {
        return (int) (InventoryTransaction::query()
            ->where('item_id', $itemId)
            ->where('warehouse_id', $warehouseId)
            ->where(function ($q) {
                $q->whereNull('transfer_status')
                    ->orWhere('transfer_status', '<>', 'cancelled');
            })
            ->sum('quantity') ?? 0);
    }

    private function createPendingDeliveryOrder(InventoryItem $item, Warehouse $shipFromWarehouse, int $orderedQty = 1): DeliveryOrder
    {
        $bpId = (int) DB::table('business_partners')->value('id');
        $entityId = (int) DB::table('company_entities')->value('id');
        $currencyId = (int) DB::table('currencies')->value('id');
        $revenueAccountId = (int) DB::table('accounts')->where('code', '4.1.1.01')->value('id');

        $so = SalesOrder::query()->create([
            'order_no' => 'T-SO-LDG-'.uniqid(),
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
            'do_number' => 'T-DO-LDG-'.uniqid(),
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

    public function test_approval_blocker_uses_ledger_not_inflated_cache(): void
    {
        $item = $this->createItem();
        $this->setCache($item, $this->mainWarehouse, 50);

        $deliveryOrder = $this->createPendingDeliveryOrder($item, $this->mainWarehouse, 5);

        $blockers = app(DeliveryService::class)->getStockApprovalBlockers($deliveryOrder);

        $this->assertCount(1, $blockers);
        $this->assertStringContainsString($this->mainWarehouse->name, $blockers[0]);
        $this->assertStringContainsString('Available: 0', $blockers[0]);
    }

    public function test_sale_transaction_rejected_when_ledger_insufficient_despite_cache(): void
    {
        $item = $this->createItem();
        $this->seedLedger($item, $this->branchWarehouse, 5);
        $this->setCache($item, $this->mainWarehouse, 50);

        try {
            app(InventoryService::class)->processSaleTransaction(
                $item->id,
                5,
                1000.0,
                'delivery_order_line',
                1,
                'Test sale from empty ledger warehouse',
                $this->mainWarehouse->id
            );
            $this->fail('Expected warehouse stock guard exception.');
        } catch (\Exception $e) {
            $this->assertStringContainsString($this->mainWarehouse->name, $e->getMessage());
            $this->assertStringContainsString('Available: 0', $e->getMessage());
        }
    }

    public function test_sale_transaction_succeeds_using_ledger_and_syncs_cache(): void
    {
        $item = $this->createItem();
        $this->seedLedger($item, $this->mainWarehouse, 5);
        $this->setCache($item, $this->mainWarehouse, 0);

        $transaction = app(InventoryService::class)->processSaleTransaction(
            $item->id,
            3,
            1000.0,
            'delivery_order_line',
            2,
            'Test sale using ledger',
            $this->mainWarehouse->id
        );

        $this->assertInstanceOf(InventoryTransaction::class, $transaction);
        $this->assertSame(2, $this->warehouseOnHand($item->id, $this->mainWarehouse->id));
        $this->assertSame(-3, (int) InventoryTransaction::query()
            ->where('item_id', $item->id)
            ->where('transaction_type', 'sale')
            ->sum('quantity'));
    }

    public function test_cache_is_resynced_on_sale_when_cache_above_ledger(): void
    {
        $item = $this->createItem();
        $this->seedLedger($item, $this->mainWarehouse, 10);
        $this->setCache($item, $this->mainWarehouse, 25);

        app(InventoryService::class)->processSaleTransaction(
            $item->id,
            4,
            1000.0,
            'delivery_order_line',
            3,
            'Test sale resyncs cache',
            $this->mainWarehouse->id
        );

        $this->assertSame(6, $this->warehouseOnHand($item->id, $this->mainWarehouse->id));
        $this->assertSame(6, $this->ledgerStock($item->id, $this->mainWarehouse->id));
    }
}
