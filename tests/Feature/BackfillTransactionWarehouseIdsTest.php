<?php

namespace Tests\Feature;

use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderLine;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\ProductCategory;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BackfillTransactionWarehouseIdsTest extends TestCase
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
        $this->mainWarehouse = Warehouse::query()->where('code', 'WH001')->firstOrFail();
        $this->branchWarehouse = Warehouse::query()->where('code', 'WH002')->firstOrFail();
    }

    private function createItem(?int $defaultWarehouseId): InventoryItem
    {
        $category = ProductCategory::query()->firstOrFail();
        $currencyId = (int) DB::table('currencies')->value('id');

        return InventoryItem::query()->create([
            'code' => 'T-BACKFILL-'.uniqid(),
            'name' => 'Backfill warehouse id test item',
            'category_id' => $category->id,
            'default_warehouse_id' => $defaultWarehouseId,
            'unit_of_measure' => 'pcs',
            'purchase_currency_id' => $currencyId,
            'selling_currency_id' => $currencyId,
            'purchase_price' => 1000,
            'selling_price' => 1200,
            'valuation_method' => 'fifo',
            'item_type' => 'item',
            'is_active' => true,
        ]);
    }

    private function createTransaction(
        InventoryItem $item,
        string $type,
        int $quantity,
        ?int $warehouseId = null,
        ?string $referenceType = null,
        ?int $referenceId = null
    ): InventoryTransaction {
        return InventoryTransaction::query()->create([
            'item_id' => $item->id,
            'warehouse_id' => $warehouseId,
            'transaction_type' => $type,
            'quantity' => $quantity,
            'unit_cost' => 1000,
            'total_cost' => abs($quantity) * 1000,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'transaction_date' => now()->toDateString(),
            'notes' => 'Backfill warehouse id test',
            'created_by' => $this->actor->id,
        ]);
    }

    private function createDeliveryOrderLine(InventoryItem $item, Warehouse $warehouse): DeliveryOrderLine
    {
        $bpId = (int) DB::table('business_partners')->value('id');
        $entityId = (int) DB::table('company_entities')->value('id');
        $currencyId = (int) DB::table('currencies')->value('id');
        $revenueAccountId = (int) DB::table('accounts')->where('code', '4.1.1.01')->value('id');

        $salesOrder = SalesOrder::query()->create([
            'order_no' => 'T-SO-BF-'.uniqid(),
            'date' => now()->toDateString(),
            'business_partner_id' => $bpId,
            'company_entity_id' => $entityId,
            'currency_id' => $currencyId,
            'exchange_rate' => 1,
            'warehouse_id' => $warehouse->id,
            'status' => 'processing',
            'approval_status' => 'approved',
            'total_amount' => 100000,
            'created_by' => $this->actor->id,
        ]);

        $salesOrderLine = SalesOrderLine::query()->create([
            'order_id' => $salesOrder->id,
            'account_id' => $revenueAccountId,
            'inventory_item_id' => $item->id,
            'item_code' => $item->code,
            'item_name' => $item->name,
            'qty' => 1,
            'delivered_qty' => 0,
            'pending_qty' => 1,
            'unit_price' => 10000,
            'amount' => 10000,
        ]);

        $deliveryOrder = DeliveryOrder::query()->create([
            'do_number' => 'T-DO-BF-'.uniqid(),
            'sales_order_id' => $salesOrder->id,
            'business_partner_id' => $bpId,
            'company_entity_id' => $entityId,
            'warehouse_id' => $warehouse->id,
            'delivery_address' => 'Test delivery address',
            'planned_delivery_date' => now()->toDateString(),
            'status' => 'draft',
            'approval_status' => 'pending',
            'created_by' => $this->actor->id,
        ]);

        return DeliveryOrderLine::query()->create([
            'delivery_order_id' => $deliveryOrder->id,
            'sales_order_line_id' => $salesOrderLine->id,
            'inventory_item_id' => $item->id,
            'item_code' => $item->code,
            'item_name' => $item->name,
            'ordered_qty' => 1,
            'picked_qty' => 0,
            'unit_price' => 10000,
            'amount' => 10000,
            'status' => 'pending',
        ]);
    }

    private function backupTableCount(): int
    {
        return (int) DB::table('information_schema.tables')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', 'like', 'inventory_transactions_bak_%')
            ->count();
    }

    public function test_sale_with_delivery_order_line_gets_do_warehouse(): void
    {
        $item = $this->createItem($this->mainWarehouse->id);
        $line = $this->createDeliveryOrderLine($item, $this->branchWarehouse);
        $transaction = $this->createTransaction($item, 'sale', -5, null, 'delivery_order_line', $line->id);

        $exitCode = Artisan::call('inventory:backfill-transaction-warehouse-ids', [
            '--execute' => true,
            '--force' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertSame($this->branchWarehouse->id, (int) InventoryTransaction::query()->find($transaction->id)->warehouse_id);
        $this->assertSame(0, (int) DB::table('inventory_transactions')->whereNull('warehouse_id')->count());
    }

    public function test_adjustment_null_fills_negative_warehouse_instead_of_positive(): void
    {
        $item = $this->createItem($this->mainWarehouse->id);
        $this->createTransaction($item, 'sale', -7, $this->mainWarehouse->id);
        $this->createTransaction($item, 'purchase', 10, $this->branchWarehouse->id);
        $nullTransaction = $this->createTransaction($item, 'adjustment', 3, null);

        Artisan::call('inventory:backfill-transaction-warehouse-ids', [
            '--execute' => true,
            '--force' => true,
        ]);

        $this->assertSame($this->mainWarehouse->id, (int) InventoryTransaction::query()->find($nullTransaction->id)->warehouse_id);
    }

    public function test_positive_net_larger_than_negatives_fills_negative_then_dominant(): void
    {
        $item = $this->createItem($this->mainWarehouse->id);
        $this->createTransaction($item, 'sale', -4, $this->mainWarehouse->id);
        $this->createTransaction($item, 'purchase', 20, $this->branchWarehouse->id);
        $first = $this->createTransaction($item, 'adjustment', 4, null);
        $second = $this->createTransaction($item, 'adjustment', 6, null);

        Artisan::call('inventory:backfill-transaction-warehouse-ids', [
            '--execute' => true,
            '--force' => true,
        ]);

        $this->assertSame($this->mainWarehouse->id, (int) $first->fresh()->warehouse_id);
        $this->assertSame($this->branchWarehouse->id, (int) $second->fresh()->warehouse_id);
    }

    public function test_item_without_warehoused_ledger_uses_default_warehouse(): void
    {
        $item = $this->createItem($this->branchWarehouse->id);
        $transaction = $this->createTransaction($item, 'adjustment', 5, null);

        Artisan::call('inventory:backfill-transaction-warehouse-ids', [
            '--execute' => true,
            '--force' => true,
        ]);

        $this->assertSame($this->branchWarehouse->id, (int) $transaction->fresh()->warehouse_id);
    }

    public function test_item_without_warehoused_ledger_and_null_default_uses_warehouse_one(): void
    {
        $item = $this->createItem(null);
        $transaction = $this->createTransaction($item, 'adjustment', 5, null);

        Artisan::call('inventory:backfill-transaction-warehouse-ids', [
            '--execute' => true,
            '--force' => true,
        ]);

        $this->assertSame(1, (int) $transaction->fresh()->warehouse_id);
        $this->assertSame($this->mainWarehouse->id, (int) $transaction->fresh()->warehouse_id);
    }

    public function test_transfer_pairs_net_zero_fill_to_dominant_without_shifting_net(): void
    {
        $item = $this->createItem($this->mainWarehouse->id);
        $this->createTransaction($item, 'purchase', 50, $this->mainWarehouse->id);
        $out = $this->createTransaction($item, 'transfer', 10, null);
        $in = $this->createTransaction($item, 'transfer', -10, null);

        $mainNetBefore = (int) DB::table('inventory_transactions')
            ->where('item_id', $item->id)
            ->where('warehouse_id', $this->mainWarehouse->id)
            ->sum('quantity');

        Artisan::call('inventory:backfill-transaction-warehouse-ids', [
            '--execute' => true,
            '--force' => true,
        ]);

        $this->assertSame($this->mainWarehouse->id, (int) $out->fresh()->warehouse_id);
        $this->assertSame($this->mainWarehouse->id, (int) $in->fresh()->warehouse_id);

        $mainNetAfter = (int) DB::table('inventory_transactions')
            ->where('item_id', $item->id)
            ->where('warehouse_id', $this->mainWarehouse->id)
            ->sum('quantity');

        $this->assertSame($mainNetBefore, $mainNetAfter);
    }

    public function test_dry_run_does_not_change_database(): void
    {
        $item = $this->createItem($this->mainWarehouse->id);
        $this->createTransaction($item, 'purchase', 50, $this->mainWarehouse->id);
        $this->createTransaction($item, 'adjustment', 3, null);

        $before = DB::table('inventory_transactions')
            ->where('item_id', $item->id)
            ->orderBy('id')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        $exitCode = Artisan::call('inventory:backfill-transaction-warehouse-ids');

        $this->assertSame(0, $exitCode);
        $after = DB::table('inventory_transactions')
            ->where('item_id', $item->id)
            ->orderBy('id')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        $this->assertSame($before, $after);
        $this->assertStringContainsString('DRY-RUN', Artisan::output());
    }

    public function test_execute_without_force_is_rejected_and_changes_nothing(): void
    {
        $item = $this->createItem($this->mainWarehouse->id);
        $this->createTransaction($item, 'adjustment', 3, null);

        $exitCode = Artisan::call('inventory:backfill-transaction-warehouse-ids', [
            '--execute' => true,
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertSame(1, (int) DB::table('inventory_transactions')->whereNull('warehouse_id')->count());
        $this->assertStringContainsString('--force', Artisan::output());
    }

    public function test_execute_creates_backup_table_containing_null_rows_before(): void
    {
        $item = $this->createItem($this->mainWarehouse->id);
        $this->createTransaction($item, 'purchase', 50, $this->mainWarehouse->id);
        $nullRow = $this->createTransaction($item, 'adjustment', 3, null);

        $exitCode = Artisan::call('inventory:backfill-transaction-warehouse-ids', [
            '--execute' => true,
            '--force' => true,
        ]);

        $this->assertSame(0, $exitCode);

        $output = Artisan::output();
        $this->assertMatchesRegularExpression('/inventory_transactions_bak_\d{8}_\d{6}/', $output);

        preg_match('/inventory_transactions_bak_\d{8}_\d{6}/', $output, $matches);
        $this->assertNotEmpty($matches);
        $backupTable = $matches[0];

        $this->assertTrue(Schema::hasTable($backupTable));

        $backupRows = DB::table($backupTable)->get();
        $this->assertCount(1, $backupRows);
        $this->assertSame((int) $nullRow->id, (int) $backupRows->first()->id);
        $this->assertNull($backupRows->first()->warehouse_id);
    }

    public function test_second_run_reports_no_null_rows_and_creates_no_extra_backup(): void
    {
        $item = $this->createItem($this->mainWarehouse->id);
        $this->createTransaction($item, 'purchase', 50, $this->mainWarehouse->id);
        $this->createTransaction($item, 'adjustment', 3, null);

        Artisan::call('inventory:backfill-transaction-warehouse-ids', [
            '--execute' => true,
            '--force' => true,
        ]);

        $rowsBefore = DB::table('inventory_transactions')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();

        $exitCode = Artisan::call('inventory:backfill-transaction-warehouse-ids', [
            '--execute' => true,
            '--force' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('tidak ada baris null', strtolower(Artisan::output()));

        $rowsAfter = DB::table('inventory_transactions')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $this->assertSame($rowsBefore, $rowsAfter);
        $this->assertSame(1, $this->backupTableCount());
    }

    public function test_item_option_only_touches_that_item(): void
    {
        $itemA = $this->createItem($this->mainWarehouse->id);
        $itemB = $this->createItem($this->mainWarehouse->id);

        $this->createTransaction($itemA, 'adjustment', 3, null);
        $this->createTransaction($itemB, 'adjustment', 4, null);

        $exitCode = Artisan::call('inventory:backfill-transaction-warehouse-ids', [
            '--item' => $itemA->code,
            '--execute' => true,
            '--force' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertSame(0, (int) DB::table('inventory_transactions')->where('item_id', $itemA->id)->whereNull('warehouse_id')->count());
        $this->assertSame(1, (int) DB::table('inventory_transactions')->where('item_id', $itemB->id)->whereNull('warehouse_id')->count());
    }

    public function test_quantity_total_unchanged_after_backfill(): void
    {
        $item = $this->createItem($this->mainWarehouse->id);
        $this->createTransaction($item, 'purchase', 50, $this->mainWarehouse->id);
        $this->createTransaction($item, 'adjustment', 7, null);
        $this->createTransaction($item, 'sale', -2, $this->branchWarehouse->id);

        $before = (int) DB::table('inventory_transactions')->where('item_id', $item->id)->sum('quantity');

        Artisan::call('inventory:backfill-transaction-warehouse-ids', [
            '--execute' => true,
            '--force' => true,
        ]);

        $after = (int) DB::table('inventory_transactions')->where('item_id', $item->id)->sum('quantity');
        $this->assertSame($before, $after);
        $this->assertStringContainsString('baris NULL tersisa: 0', Artisan::output());
    }
}
