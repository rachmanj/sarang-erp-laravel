<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\InventoryWarehouseStock;
use App\Models\ProductCategory;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WarehouseStockAuditCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function firstWarehouse(): Warehouse
    {
        return Warehouse::query()->firstOrFail();
    }

    private function secondWarehouse(Warehouse $first): Warehouse
    {
        return Warehouse::query()->where('id', '!=', $first->id)->firstOrFail();
    }

    private function createItem(Warehouse $warehouse, string $prefix): InventoryItem
    {
        $category = ProductCategory::query()->firstOrFail();
        $currencyId = (int) DB::table('currencies')->value('id');

        return InventoryItem::query()->create([
            'code' => $prefix.'-'.uniqid(),
            'name' => $prefix.' audit test item',
            'category_id' => $category->id,
            'default_warehouse_id' => $warehouse->id,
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

    private function createLedgerTransaction(InventoryItem $item, Warehouse $warehouse, int $ledgerQty): void
    {
        $userId = (int) DB::table('users')->orderBy('id')->value('id');

        InventoryTransaction::query()->create([
            'item_id' => $item->id,
            'warehouse_id' => $warehouse->id,
            'transaction_type' => $ledgerQty < 0 ? 'sale' : 'purchase',
            'quantity' => $ledgerQty,
            'unit_cost' => 1000,
            'total_cost' => abs($ledgerQty) * 1000,
            'reference_type' => null,
            'reference_id' => null,
            'transaction_date' => now()->toDateString(),
            'notes' => 'Audit test',
            'created_by' => $userId,
        ]);
    }

    private function createItemWithStock(Warehouse $warehouse, int $cacheQty, int $ledgerQty, string $prefix): InventoryItem
    {
        $item = $this->createItem($warehouse, $prefix);

        if ($ledgerQty !== 0) {
            $this->createLedgerTransaction($item, $warehouse, $ledgerQty);
        }

        InventoryWarehouseStock::query()->create([
            'item_id' => $item->id,
            'warehouse_id' => $warehouse->id,
            'quantity_on_hand' => $cacheQty,
            'reserved_quantity' => 0,
            'available_quantity' => $cacheQty,
            'min_stock_level' => 0,
            'max_stock_level' => 0,
            'reorder_point' => 0,
        ]);

        return $item;
    }

    /**
     * Item with ledger transactions but no cache row yet.
     */
    private function createLedgerOnlyItem(Warehouse $warehouse, int $ledgerQty, string $prefix): InventoryItem
    {
        $item = $this->createItem($warehouse, $prefix);

        $this->createLedgerTransaction($item, $warehouse, $ledgerQty);

        return $item;
    }

    /**
     * @return array{quantity_on_hand: int, available_quantity: int}|null
     */
    private function stockRow(InventoryItem $item, Warehouse $warehouse): ?array
    {
        $row = DB::table('inventory_warehouse_stock')
            ->where('item_id', $item->id)
            ->where('warehouse_id', $warehouse->id)
            ->first();

        if ($row === null) {
            return null;
        }

        return [
            'quantity_on_hand' => (int) $row->quantity_on_hand,
            'available_quantity' => (int) $row->available_quantity,
        ];
    }

    /**
     * @return list<string>
     */
    private function backupTableNames(): array
    {
        $rows = DB::select("SHOW TABLES LIKE 'inventory_warehouse_stock_bak_%'");
        $tables = array_map(static fn ($row) => (string) array_values((array) $row)[0], $rows);
        sort($tables);

        return $tables;
    }

    /**
     * @return array<string, int|string>
     */
    private function tableSnapshot(string $table): array
    {
        $rows = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();

        return [
            'count' => count($rows),
            'md5' => md5(serialize($rows)),
        ];
    }

    /**
     * @return list<string>
     */
    private function tableNames(): array
    {
        $rows = DB::select('SHOW TABLES');
        $tables = array_map(static fn ($row) => (string) array_values((array) $row)[0], $rows);
        sort($tables);

        return $tables;
    }

    public function test_json_output_reports_negative_totals_and_drift(): void
    {
        $wh1 = $this->firstWarehouse();
        $wh2 = $this->secondWarehouse($wh1);

        $this->createItemWithStock($wh1, cacheQty: -5, ledgerQty: -5, prefix: 'T-AUD-A');
        $this->createItemWithStock($wh1, cacheQty: 10, ledgerQty: -2, prefix: 'T-AUD-B');
        $this->createItemWithStock($wh2, cacheQty: 0, ledgerQty: 4, prefix: 'T-AUD-C');

        $exitCode = Artisan::call('inventory:warehouse-stock-audit', ['--json' => true]);

        $this->assertSame(0, $exitCode);

        $json = json_decode(Artisan::output(), true);
        $this->assertIsArray($json);

        $this->assertSame(1, $json['summary']['negative_totals']['rows']);
        $this->assertSame(-5, $json['summary']['negative_totals']['total']);
        $this->assertSame(1, $json['summary']['negative_totals']['distinct_items']);

        $this->assertSame(2, $json['summary']['drift']['pairs']);
        $this->assertSame(1, $json['summary']['drift']['cache_above_ledger']);
        $this->assertSame(1, $json['summary']['drift']['cache_below_ledger']);
        $this->assertSame(16, $json['summary']['drift']['total_abs_gap']);

        $this->assertCount(1, $json['negative_rows']);
        $this->assertSame(-5, $json['negative_rows'][0]['cache']);
        $this->assertSame(-5, $json['negative_rows'][0]['ledger']);
        $this->assertSame(0, $json['negative_rows'][0]['selisih']);

        $this->assertCount(2, $json['drift_rows']);
    }

    public function test_warehouse_filter_limits_results_to_single_warehouse(): void
    {
        $wh1 = $this->firstWarehouse();
        $wh2 = $this->secondWarehouse($wh1);

        $this->createItemWithStock($wh1, cacheQty: -5, ledgerQty: -5, prefix: 'T-AUD-A');
        $this->createItemWithStock($wh1, cacheQty: 10, ledgerQty: -2, prefix: 'T-AUD-B');
        $this->createItemWithStock($wh2, cacheQty: 0, ledgerQty: 4, prefix: 'T-AUD-C');

        $exitCode = Artisan::call('inventory:warehouse-stock-audit', [
            '--json' => true,
            '--warehouse' => (string) $wh1->id,
        ]);

        $this->assertSame(0, $exitCode);

        $json = json_decode(Artisan::output(), true);
        $this->assertIsArray($json);

        $this->assertSame(1, $json['summary']['negative_totals']['rows']);
        $this->assertSame(-5, $json['summary']['negative_totals']['total']);

        $this->assertSame(1, $json['summary']['drift']['pairs']);
        $this->assertSame(1, $json['summary']['drift']['cache_above_ledger']);
        $this->assertSame(0, $json['summary']['drift']['cache_below_ledger']);
        $this->assertSame(12, $json['summary']['drift']['total_abs_gap']);

        $this->assertCount(1, $json['summary']['negative_by_warehouse']);
        $this->assertSame($wh1->id, $json['summary']['negative_by_warehouse'][0]['id']);
    }

    public function test_warehouse_filter_accepts_case_insensitive_name(): void
    {
        $wh1 = $this->firstWarehouse();
        $wh2 = $this->secondWarehouse($wh1);

        $this->createItemWithStock($wh1, cacheQty: -7, ledgerQty: -7, prefix: 'T-AUD-A');
        $this->createItemWithStock($wh2, cacheQty: 5, ledgerQty: 5, prefix: 'T-AUD-D');

        $exitCode = Artisan::call('inventory:warehouse-stock-audit', [
            '--json' => true,
            '--warehouse' => strtoupper($wh2->name),
        ]);

        $this->assertSame(0, $exitCode);

        $json = json_decode(Artisan::output(), true);
        $this->assertIsArray($json);

        $this->assertSame(0, $json['summary']['negative_totals']['rows']);
        $this->assertSame(0, $json['summary']['negative_totals']['total']);
        $this->assertSame(0, $json['summary']['drift']['pairs']);
    }

    public function test_command_is_read_only(): void
    {
        $wh1 = $this->firstWarehouse();
        $wh2 = $this->secondWarehouse($wh1);

        $this->createItemWithStock($wh1, cacheQty: -5, ledgerQty: -5, prefix: 'T-AUD-A');
        $this->createItemWithStock($wh1, cacheQty: 10, ledgerQty: -2, prefix: 'T-AUD-B');
        $this->createItemWithStock($wh2, cacheQty: 0, ledgerQty: 4, prefix: 'T-AUD-C');

        $stockBefore = $this->tableSnapshot('inventory_warehouse_stock');
        $txnBefore = $this->tableSnapshot('inventory_transactions');
        $tablesBefore = $this->tableNames();

        $exitCode = Artisan::call('inventory:warehouse-stock-audit');

        $this->assertSame(0, $exitCode);

        $stockAfter = $this->tableSnapshot('inventory_warehouse_stock');
        $txnAfter = $this->tableSnapshot('inventory_transactions');
        $tablesAfter = $this->tableNames();

        $this->assertSame($stockBefore, $stockAfter);
        $this->assertSame($txnBefore, $txnAfter);
        $this->assertSame($tablesBefore, $tablesAfter);
    }

    public function test_apply_syncs_drift_both_directions_creates_missing_rows_and_zeroes_cache_only_rows(): void
    {
        $wh1 = $this->firstWarehouse();

        $above = $this->createItemWithStock($wh1, cacheQty: 10, ledgerQty: 2, prefix: 'T-APP-A');
        $below = $this->createItemWithStock($wh1, cacheQty: 3, ledgerQty: 7, prefix: 'T-APP-B');
        $ledgerOnly = $this->createLedgerOnlyItem($wh1, 5, prefix: 'T-APP-C');
        $cacheOnly = $this->createItemWithStock($wh1, cacheQty: 9, ledgerQty: 0, prefix: 'T-APP-D');

        $exitCode = Artisan::call('inventory:warehouse-stock-audit', ['--apply' => true, '--json' => true]);

        $this->assertSame(0, $exitCode);

        $json = json_decode(Artisan::output(), true);
        $this->assertIsArray($json);

        $this->assertSame(26, $json['before']['total_abs_gap']);
        $this->assertSame(3, $json['updated_pairs']);
        $this->assertSame(1, $json['inserted_rows']);
        $this->assertSame(0, $json['after']['total_abs_gap']);
        $this->assertSame(0, $json['after']['pairs']);

        $this->assertSame(['quantity_on_hand' => 2, 'available_quantity' => 2], $this->stockRow($above, $wh1));
        $this->assertSame(['quantity_on_hand' => 7, 'available_quantity' => 7], $this->stockRow($below, $wh1));
        $this->assertSame(['quantity_on_hand' => 5, 'available_quantity' => 5], $this->stockRow($ledgerOnly, $wh1));
        $this->assertSame(['quantity_on_hand' => 0, 'available_quantity' => 0], $this->stockRow($cacheOnly, $wh1));
    }

    public function test_apply_preserves_reserved_quantity_when_updating_available(): void
    {
        $wh1 = $this->firstWarehouse();

        $item = $this->createItemWithStock($wh1, cacheQty: 10, ledgerQty: 2, prefix: 'T-APP-R');

        DB::table('inventory_warehouse_stock')
            ->where('item_id', $item->id)
            ->where('warehouse_id', $wh1->id)
            ->update(['reserved_quantity' => 1, 'available_quantity' => 9]);

        Artisan::call('inventory:warehouse-stock-audit', ['--apply' => true]);

        $this->assertSame(['quantity_on_hand' => 2, 'available_quantity' => 1], $this->stockRow($item, $wh1));
    }

    public function test_apply_creates_backup_table_matching_prior_state(): void
    {
        $wh1 = $this->firstWarehouse();
        $wh2 = $this->secondWarehouse($wh1);

        $this->createItemWithStock($wh1, cacheQty: 10, ledgerQty: 2, prefix: 'T-APP-A');
        $this->createLedgerOnlyItem($wh2, 4, prefix: 'T-APP-C');

        $backupsBefore = $this->backupTableNames();

        $beforeRows = DB::table('inventory_warehouse_stock')->orderBy('id')->get()
            ->map(fn ($row) => (array) $row)->all();

        $exitCode = Artisan::call('inventory:warehouse-stock-audit', ['--apply' => true, '--json' => true]);

        $this->assertSame(0, $exitCode);

        $json = json_decode(Artisan::output(), true);
        $this->assertIsArray($json);

        $backupsAfter = $this->backupTableNames();

        $this->assertCount(count($backupsBefore) + 1, $backupsAfter);
        $this->assertContains($json['backup_table'], $backupsAfter);

        $backupRows = DB::table($json['backup_table'])->orderBy('id')->get()
            ->map(fn ($row) => (array) $row)->all();

        $this->assertSame($beforeRows, $backupRows);
    }

    public function test_apply_is_idempotent(): void
    {
        $wh1 = $this->firstWarehouse();

        $this->createItemWithStock($wh1, cacheQty: 10, ledgerQty: 2, prefix: 'T-APP-A');
        $this->createLedgerOnlyItem($wh1, 5, prefix: 'T-APP-C');

        $firstExit = Artisan::call('inventory:warehouse-stock-audit', ['--apply' => true, '--json' => true]);
        $this->assertSame(0, $firstExit);

        $snapshot = $this->tableSnapshot('inventory_warehouse_stock');
        $backupsAfterFirst = $this->backupTableNames();

        $secondExit = Artisan::call('inventory:warehouse-stock-audit', ['--apply' => true, '--json' => true]);
        $this->assertSame(0, $secondExit);

        $secondJson = json_decode(Artisan::output(), true);
        $this->assertIsArray($secondJson);

        $this->assertSame(0, $secondJson['updated_pairs']);
        $this->assertSame(0, $secondJson['inserted_rows']);
        $this->assertSame(0, $secondJson['after']['total_abs_gap']);

        $this->assertSame($snapshot, $this->tableSnapshot('inventory_warehouse_stock'));
        $this->assertCount(count($backupsAfterFirst) + 1, $this->backupTableNames());

        $thirdExit = Artisan::call('inventory:warehouse-stock-audit', ['--apply' => true]);
        $this->assertSame(0, $thirdExit);
        $this->assertStringContainsString('jumlah selisih: 0', Artisan::output());
    }

    public function test_apply_with_warehouse_filter_only_touches_that_warehouse(): void
    {
        $wh1 = $this->firstWarehouse();
        $wh2 = $this->secondWarehouse($wh1);

        $inScope = $this->createItemWithStock($wh1, cacheQty: 10, ledgerQty: 2, prefix: 'T-APP-A');
        $outOfScope = $this->createItemWithStock($wh2, cacheQty: 8, ledgerQty: 1, prefix: 'T-APP-B');
        $ledgerOnlyInScope = $this->createLedgerOnlyItem($wh1, 5, prefix: 'T-APP-C');

        $exitCode = Artisan::call('inventory:warehouse-stock-audit', [
            '--apply' => true,
            '--json' => true,
            '--warehouse' => (string) $wh1->id,
        ]);

        $this->assertSame(0, $exitCode);

        $json = json_decode(Artisan::output(), true);
        $this->assertIsArray($json);

        $this->assertSame(1, $json['updated_pairs']);
        $this->assertSame(1, $json['inserted_rows']);
        $this->assertSame(0, $json['after']['total_abs_gap']);

        $this->assertSame(['quantity_on_hand' => 2, 'available_quantity' => 2], $this->stockRow($inScope, $wh1));
        $this->assertSame(['quantity_on_hand' => 5, 'available_quantity' => 5], $this->stockRow($ledgerOnlyInScope, $wh1));

        $this->assertSame(['quantity_on_hand' => 8, 'available_quantity' => 8], $this->stockRow($outOfScope, $wh2));
    }
}
