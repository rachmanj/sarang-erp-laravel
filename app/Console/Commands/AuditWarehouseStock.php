<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AuditWarehouseStock extends Command
{
    protected $signature = 'inventory:warehouse-stock-audit
                            {--warehouse= : Filter satu gudang (id atau nama, case-insensitive)}
                            {--limit=25 : Jumlah baris per tabel daftar}
                            {--json : Keluarkan JSON alih-alih tabel}
                            {--apply : Terapkan sinkronisasi cache ke ledger (menulis ke inventory_warehouse_stock)}';

    protected $description = 'Audit saldo stok gudang negatif dan selisih cache vs buku besar (read-only)';

    private ?int $warehouseId = null;

    private ?string $warehouseFilterLabel = null;

    public function handle(): int
    {
        if (! $this->resolveWarehouseFilter()) {
            return self::FAILURE;
        }

        if ($this->option('apply')) {
            return $this->apply();
        }

        $limit = max(1, (int) $this->option('limit'));

        $data = [
            'summary' => [
                'negative_by_warehouse' => $this->negativeByWarehouse(),
                'negative_totals' => $this->negativeTotals(),
                'drift' => $this->driftSummary(),
            ],
            'negative_rows' => $this->negativeRows($limit),
            'drift_rows' => $this->driftRows($limit),
        ];

        if ((bool) $this->option('json')) {
            $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->renderTables($data);

        return self::SUCCESS;
    }

    /**
     * Sinkronkan cache inventory_warehouse_stock ke ledger per pasangan
     * (item_id, warehouse_id). Idempoten: jalan kedua menghasilkan 0 perubahan.
     */
    private function apply(): int
    {
        $before = $this->driftSummary();

        $backupTable = $this->createBackupTable();

        $updated = 0;
        $inserted = 0;

        DB::transaction(function () use (&$updated, &$inserted): void {
            foreach ($this->applyPairs() as $pair) {
                $ledgerQty = (int) $pair->ledger_qty;
                $cacheQty = (int) $pair->cache_qty;
                $reserved = (int) $pair->reserved_quantity;
                $hasCacheRow = $pair->stock_id !== null;

                if ($hasCacheRow) {
                    if ($cacheQty === $ledgerQty) {
                        continue;
                    }

                    DB::table('inventory_warehouse_stock')
                        ->where('item_id', (int) $pair->item_id)
                        ->where('warehouse_id', (int) $pair->warehouse_id)
                        ->update([
                            'quantity_on_hand' => $ledgerQty,
                            'available_quantity' => $ledgerQty - $reserved,
                            'updated_at' => now(),
                        ]);

                    $updated++;
                } elseif ($ledgerQty !== 0) {
                    DB::table('inventory_warehouse_stock')->insert([
                        'item_id' => (int) $pair->item_id,
                        'warehouse_id' => (int) $pair->warehouse_id,
                        'quantity_on_hand' => $ledgerQty,
                        'reserved_quantity' => 0,
                        'available_quantity' => $ledgerQty,
                        'min_stock_level' => 0,
                        'max_stock_level' => 0,
                        'reorder_point' => 0,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $inserted++;
                }
            }
        });

        $after = $this->driftSummary();

        $data = [
            'apply' => true,
            'backup_table' => $backupTable,
            'before' => [
                'pairs' => $before['pairs'],
                'cache_above_ledger' => $before['cache_above_ledger'],
                'cache_below_ledger' => $before['cache_below_ledger'],
                'total_abs_gap' => $before['total_abs_gap'],
            ],
            'updated_pairs' => $updated,
            'inserted_rows' => $inserted,
            'jumlah_selisih' => $after['total_abs_gap'],
            'after' => [
                'pairs' => $after['pairs'],
                'total_abs_gap' => $after['total_abs_gap'],
            ],
        ];

        if ((bool) $this->option('json')) {
            $this->line(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->renderApplySummary($data);

        return self::SUCCESS;
    }

    /**
     * Snapshot cadangan inventory_warehouse_stock sebelum menulis.
     */
    private function createBackupTable(): string
    {
        $suffix = now()->format('Ymd_His');
        $tableName = 'inventory_warehouse_stock_bak_'.$suffix;
        $attempt = 0;

        while (Schema::hasTable($tableName)) {
            $attempt++;
            $tableName = 'inventory_warehouse_stock_bak_'.$suffix.'_'.$attempt;

            if ($attempt > 99) {
                throw new \RuntimeException("Unable to allocate unique backup table name for suffix {$suffix}");
            }
        }

        DB::statement("CREATE TABLE `{$tableName}` AS SELECT * FROM `inventory_warehouse_stock`");

        return $tableName;
    }

    /**
     * Pasangan (item_id, warehouse_id) yang muncul di cache atau ledger, lengkap
     * dengan cache_qty, reserved_quantity, ledger_qty, dan penanda baris cache.
     *
     * @return list<object{item_id: int, warehouse_id: int, stock_id: int|null, cache_qty: int, reserved_quantity: int, ledger_qty: int}>
     */
    private function applyPairs(): array
    {
        $stockFilter = $this->whereFilter('inventory_warehouse_stock.warehouse_id');
        $txnWhere = $this->ledgerWhereFilter();

        $sql = "SELECT
                k.item_id,
                k.warehouse_id,
                s.id AS stock_id,
                COALESCE(s.quantity_on_hand, 0) AS cache_qty,
                COALESCE(s.reserved_quantity, 0) AS reserved_quantity,
                COALESCE(t.ledger_qty, 0) AS ledger_qty
            FROM (
                SELECT item_id, warehouse_id
                FROM inventory_warehouse_stock
                WHERE 1 = 1 {$stockFilter}
                GROUP BY item_id, warehouse_id
                UNION
                SELECT item_id, warehouse_id
                FROM inventory_transactions
                WHERE {$txnWhere}
                GROUP BY item_id, warehouse_id
            ) AS k
            LEFT JOIN inventory_warehouse_stock s
                ON s.item_id = k.item_id AND s.warehouse_id = k.warehouse_id
            LEFT JOIN (
                SELECT item_id, warehouse_id, SUM(quantity) AS ledger_qty
                FROM inventory_transactions
                WHERE {$txnWhere}
                GROUP BY item_id, warehouse_id
            ) AS t ON t.item_id = k.item_id AND t.warehouse_id = k.warehouse_id";

        return DB::select($sql);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function renderApplySummary(array $data): void
    {
        $this->info('Inventory Warehouse Stock Audit — apply (sync cache ke ledger)');

        if ($this->warehouseFilterLabel !== null) {
            $this->line("Filter gudang: {$this->warehouseFilterLabel} (id {$this->warehouseId})");
        }

        $this->newLine();
        $this->line('Sebelum:');
        $this->line("  Pasangan cache != ledger : {$data['before']['pairs']}");
        $this->line("  Total selisih absolut    : {$data['before']['total_abs_gap']}");

        $this->newLine();
        $this->line("Tabel cadangan: {$data['backup_table']}");
        $this->line("Jumlah pasangan diubah: {$data['updated_pairs']}");
        $this->line("Jumlah baris cache baru: {$data['inserted_rows']}");

        $this->newLine();
        $this->line('Sesudah:');
        $this->line("  Pasangan cache != ledger : {$data['after']['pairs']}");
        $this->line("  Total selisih absolut    : {$data['after']['total_abs_gap']}");
        $this->line("jumlah selisih: {$data['after']['total_abs_gap']}");
    }

    private function resolveWarehouseFilter(): bool
    {
        $filter = $this->option('warehouse');

        if ($filter === null || $filter === '') {
            return true;
        }

        if (ctype_digit((string) $filter)) {
            $id = (int) $filter;
            $warehouse = DB::table('warehouses')->where('id', $id)->first(['id', 'name']);

            if ($warehouse === null) {
                $this->error("Warehouse with id '{$id}' not found.");

                return false;
            }

            $this->warehouseId = $id;
            $this->warehouseFilterLabel = (string) $warehouse->name;

            return true;
        }

        $warehouse = DB::table('warehouses')
            ->whereRaw('LOWER(name) = ?', [mb_strtolower((string) $filter)])
            ->first(['id', 'name']);

        if ($warehouse === null) {
            $this->error("Warehouse with name '{$filter}' not found.");

            return false;
        }

        $this->warehouseId = (int) $warehouse->id;
        $this->warehouseFilterLabel = (string) $warehouse->name;

        return true;
    }

    private function whereFilter(string $column): string
    {
        return $this->warehouseId === null ? '' : " AND {$column} = {$this->warehouseId}";
    }

    private function ledgerWhereFilter(): string
    {
        return $this->warehouseId === null
            ? '(transfer_status IS NULL OR transfer_status <> \'cancelled\')'
            : "(transfer_status IS NULL OR transfer_status <> 'cancelled') AND inventory_transactions.warehouse_id = {$this->warehouseId}";
    }

    /**
     * Derived table of every (item_id, warehouse_id) pair present in either
     * inventory_warehouse_stock or inventory_transactions, with cache and ledger
     * sums computed in SQL (ledger filters out cancelled transfers).
     */
    private function pairsSql(): string
    {
        $stockFilter = $this->whereFilter('inventory_warehouse_stock.warehouse_id');
        $txnWhere = $this->ledgerWhereFilter();

        return "SELECT
            k.item_id,
            k.warehouse_id,
            COALESCE(stock.cache_qty, 0) AS cache_qty,
            COALESCE(txn.ledger_qty, 0) AS ledger_qty
        FROM (
            SELECT item_id, warehouse_id
            FROM inventory_warehouse_stock
            WHERE 1 = 1 {$stockFilter}
            GROUP BY item_id, warehouse_id
            UNION
            SELECT item_id, warehouse_id
            FROM inventory_transactions
            WHERE {$txnWhere}
            GROUP BY item_id, warehouse_id
        ) AS k
        LEFT JOIN (
            SELECT item_id, warehouse_id, SUM(quantity_on_hand) AS cache_qty
            FROM inventory_warehouse_stock
            WHERE 1 = 1 {$stockFilter}
            GROUP BY item_id, warehouse_id
        ) AS stock ON stock.item_id = k.item_id AND stock.warehouse_id = k.warehouse_id
        LEFT JOIN (
            SELECT item_id, warehouse_id, SUM(quantity) AS ledger_qty
            FROM inventory_transactions
            WHERE {$txnWhere}
            GROUP BY item_id, warehouse_id
        ) AS txn ON txn.item_id = k.item_id AND txn.warehouse_id = k.warehouse_id";
    }

    /**
     * @return list<array{id: int, name: string, rows: int, total: int}>
     */
    private function negativeByWarehouse(): array
    {
        $stockFilter = $this->whereFilter('s.warehouse_id');

        $rows = DB::select("SELECT
                w.id AS warehouse_id,
                w.name AS warehouse_name,
                COUNT(*) AS negative_rows,
                COALESCE(SUM(s.quantity_on_hand), 0) AS negative_total
            FROM inventory_warehouse_stock s
            JOIN warehouses w ON w.id = s.warehouse_id
            WHERE s.quantity_on_hand < 0 {$stockFilter}
            GROUP BY w.id, w.name
            ORDER BY w.id ASC");

        return array_map(static fn ($row): array => [
            'id' => (int) $row->warehouse_id,
            'name' => (string) $row->warehouse_name,
            'rows' => (int) $row->negative_rows,
            'total' => (int) $row->negative_total,
        ], $rows);
    }

    /**
     * @return array{rows: int, total: int, distinct_items: int}
     */
    private function negativeTotals(): array
    {
        $stockFilter = $this->whereFilter('inventory_warehouse_stock.warehouse_id');

        $row = DB::selectOne("SELECT
                COUNT(*) AS neg_rows,
                COALESCE(SUM(quantity_on_hand), 0) AS total,
                COUNT(DISTINCT item_id) AS distinct_items
            FROM inventory_warehouse_stock
            WHERE quantity_on_hand < 0 {$stockFilter}");

        return [
            'rows' => (int) $row->neg_rows,
            'total' => (int) $row->total,
            'distinct_items' => (int) $row->distinct_items,
        ];
    }

    /**
     * @return array{pairs: int, cache_above_ledger: int, cache_below_ledger: int, total_abs_gap: int}
     */
    private function driftSummary(): array
    {
        $pairs = $this->pairsSql();

        $row = DB::selectOne("SELECT
                COUNT(*) AS pairs,
                COALESCE(SUM(CASE WHEN cache_qty > ledger_qty THEN 1 ELSE 0 END), 0) AS cache_above_ledger,
                COALESCE(SUM(CASE WHEN cache_qty < ledger_qty THEN 1 ELSE 0 END), 0) AS cache_below_ledger,
                COALESCE(SUM(ABS(cache_qty - ledger_qty)), 0) AS total_abs_gap
            FROM ({$pairs}) AS p
            WHERE cache_qty <> ledger_qty");

        return [
            'pairs' => (int) $row->pairs,
            'cache_above_ledger' => (int) $row->cache_above_ledger,
            'cache_below_ledger' => (int) $row->cache_below_ledger,
            'total_abs_gap' => (int) $row->total_abs_gap,
        ];
    }

    /**
     * @return list<array{code: string, name: string, warehouse_name: string, cache: int, ledger: int, selisih: int}>
     */
    private function negativeRows(int $limit): array
    {
        $pairs = $this->pairsSql();

        $rows = DB::select("SELECT
                i.code AS item_code,
                i.name AS item_name,
                w.name AS warehouse_name,
                p.cache_qty,
                p.ledger_qty,
                (p.cache_qty - p.ledger_qty) AS selisih
            FROM ({$pairs}) AS p
            JOIN inventory_items i ON i.id = p.item_id
            JOIN warehouses w ON w.id = p.warehouse_id
            WHERE p.cache_qty < 0
            ORDER BY p.cache_qty ASC, p.item_id ASC, p.warehouse_id ASC
            LIMIT {$limit}");

        return array_map(static fn ($row): array => [
            'code' => (string) $row->item_code,
            'name' => (string) $row->item_name,
            'warehouse_name' => (string) $row->warehouse_name,
            'cache' => (int) $row->cache_qty,
            'ledger' => (int) $row->ledger_qty,
            'selisih' => (int) $row->selisih,
        ], $rows);
    }

    /**
     * @return list<array{code: string, warehouse_name: string, cache: int, ledger: int, selisih: int}>
     */
    private function driftRows(int $limit): array
    {
        $pairs = $this->pairsSql();

        $rows = DB::select("SELECT
                i.code AS item_code,
                w.name AS warehouse_name,
                p.cache_qty,
                p.ledger_qty,
                (p.cache_qty - p.ledger_qty) AS selisih
            FROM ({$pairs}) AS p
            JOIN inventory_items i ON i.id = p.item_id
            LEFT JOIN warehouses w ON w.id = p.warehouse_id
            WHERE p.cache_qty <> p.ledger_qty
            ORDER BY ABS(p.cache_qty - p.ledger_qty) DESC, p.item_id ASC, p.warehouse_id ASC
            LIMIT {$limit}");

        return array_map(static fn ($row): array => [
            'code' => (string) $row->item_code,
            'warehouse_name' => $row->warehouse_name === null ? '(tanpa gudang)' : (string) $row->warehouse_name,
            'cache' => (int) $row->cache_qty,
            'ledger' => (int) $row->ledger_qty,
            'selisih' => (int) $row->selisih,
        ], $rows);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function renderTables(array $data): void
    {
        $this->info('Inventory Warehouse Stock Audit (read-only)');

        if ($this->warehouseFilterLabel !== null) {
            $this->line("Filter gudang: {$this->warehouseFilterLabel} (id {$this->warehouseId})");
        }

        $this->newLine();
        $this->line('Stok negatif per gudang:');
        $this->table(
            ['ID', 'Gudang', 'Baris Negatif', 'Total Unit'],
            array_map(static fn (array $r): array => [
                (string) $r['id'],
                $r['name'],
                (string) $r['rows'],
                (string) $r['total'],
            ], $data['summary']['negative_by_warehouse'])
        );

        $nt = $data['summary']['negative_totals'];
        $this->line("TOTAL: {$nt['rows']} baris, {$nt['total']} unit, {$nt['distinct_items']} item distinct");

        $this->newLine();
        $d = $data['summary']['drift'];
        $this->line('Drift cache vs buku besar:');
        $this->line("  Pasangan cache != ledger : {$d['pairs']}");
        $this->line("  Cache > ledger           : {$d['cache_above_ledger']}");
        $this->line("  Cache < ledger           : {$d['cache_below_ledger']}");
        $this->line("  Total selisih absolut    : {$d['total_abs_gap']}");

        $this->newLine();
        $this->line('Daftar negatif teratas:');
        $this->table(
            ['Code', 'Item', 'Gudang', 'Cache', 'Ledger', 'Selisih'],
            array_map(static fn (array $r): array => [
                $r['code'],
                $r['name'],
                $r['warehouse_name'],
                (string) $r['cache'],
                (string) $r['ledger'],
                (string) $r['selisih'],
            ], $data['negative_rows'])
        );

        $this->newLine();
        $this->line('Daftar drift teratas:');
        $this->table(
            ['Code', 'Gudang', 'Cache', 'Ledger', 'Selisih'],
            array_map(static fn (array $r): array => [
                $r['code'],
                $r['warehouse_name'],
                (string) $r['cache'],
                (string) $r['ledger'],
                (string) $r['selisih'],
            ], $data['drift_rows'])
        );
    }
}
