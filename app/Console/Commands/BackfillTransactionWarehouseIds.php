<?php

namespace App\Console\Commands;

use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BackfillTransactionWarehouseIds extends Command
{
    protected $signature = 'inventory:backfill-transaction-warehouse-ids
                            {--item= : Limit to a single item code}
                            {--limit= : Maximum number of items to process}
                            {--execute : Apply changes (requires --force)}
                            {--force : Confirm writing changes together with --execute}
                            {--json : Output JSON summary}';

    protected $description = 'Backfill missing warehouse_id on inventory_transactions (sale via delivery order, then negative-ledger warehouses, then dominant warehouse)';

    private int $nullRowsBefore = 0;

    private int $filledSaleDo = 0;

    private int $filledNegative = 0;

    private int $filledDominant = 0;

    private int $itemsProcessed = 0;

    /** @var array<int, int> */
    private array $unitsByWarehouse = [];

    public function handle(): int
    {
        $execute = (bool) $this->option('execute');
        $force = (bool) $this->option('force');
        $json = (bool) $this->option('json');

        if ($execute && ! $force) {
            $this->error('Refusing to write: pass both --execute and --force to apply changes.');

            return self::FAILURE;
        }

        $itemIds = $this->resolveItemIds();

        if ($itemIds === null) {
            return self::FAILURE;
        }

        $this->nullRowsBefore = $this->countNullRows($itemIds);

        if ($this->nullRowsBefore === 0) {
            if ($json) {
                $this->line(json_encode([
                    'mode' => $execute ? 'execute' : 'dry-run',
                    'null_rows_before' => 0,
                    'filled_sale_do' => 0,
                    'filled_negative' => 0,
                    'filled_dominant' => 0,
                    'null_rows_after' => 0,
                    'units_by_warehouse' => new \stdClass(),
                    'backup_table' => null,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            } else {
                $this->info('Tidak ada baris NULL.');
                $this->line('baris NULL tersisa: 0');
            }

            return self::SUCCESS;
        }

        $backupTable = null;

        if ($execute) {
            $backupTable = $this->createBackupTable();
            $this->info("Backup table created: {$backupTable}");
        } else {
            $this->comment('DRY-RUN mode: no database writes will be performed.');
        }

        if ($execute) {
            DB::transaction(function () use ($itemIds): void {
                foreach ($itemIds as $itemId) {
                    $this->processItem($itemId, true);
                }
            });
        } else {
            foreach ($itemIds as $itemId) {
                $this->processItem($itemId, false);
            }
        }

        $nullRowsAfter = $this->countNullRows($itemIds);

        $summary = [
            'mode' => $execute ? 'execute' : 'dry-run',
            'null_rows_before' => $this->nullRowsBefore,
            'filled_sale_do' => $this->filledSaleDo,
            'filled_negative' => $this->filledNegative,
            'filled_dominant' => $this->filledDominant,
            'null_rows_after' => $nullRowsAfter,
            'units_by_warehouse' => (object) $this->unitsByWarehouse,
            'backup_table' => $backupTable,
        ];

        if ($json) {
            $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $modeLabel = $execute ? 'EXECUTE' : 'DRY-RUN';

        $this->newLine();
        $this->info("Summary ({$modeLabel}):");
        $this->line("Items processed: {$this->itemsProcessed}");
        $this->line("Baris NULL sebelum: {$this->nullRowsBefore}");
        $this->line("Terisi via sale-DO: {$this->filledSaleDo}");
        $this->line("Terisi via minus-dulu: {$this->filledNegative}");
        $this->line("Terisi via dominan: {$this->filledDominant}");
        $this->line("Baris NULL sesudah: {$nullRowsAfter}");
        $this->line("baris NULL tersisa: {$nullRowsAfter}");

        if ($this->unitsByWarehouse !== []) {
            $this->line('Total unit dipindahkan per gudang:');
            ksort($this->unitsByWarehouse);

            foreach ($this->unitsByWarehouse as $warehouseId => $units) {
                $name = DB::table('warehouses')->where('id', $warehouseId)->value('name');
                $label = $name !== null ? "{$name} (#{$warehouseId})" : "#{$warehouseId}";
                $this->line("  {$label}: {$units}");
            }
        }

        if ($backupTable !== null) {
            $this->line("Backup table: {$backupTable}");
        }

        return self::SUCCESS;
    }

    /**
     * @return list<int>|null null when --item code was not found
     */
    private function resolveItemIds(): ?array
    {
        $itemCode = $this->option('item');

        if ($itemCode !== null && $itemCode !== '') {
            $item = InventoryItem::query()->where('code', $itemCode)->first();

            if ($item === null) {
                $this->error("Item with code '{$itemCode}' not found.");

                return null;
            }

            return [$item->id];
        }

        $limit = $this->option('limit');
        $limitInt = $limit !== null && $limit !== '' ? max(1, (int) $limit) : null;

        $query = DB::table('inventory_transactions')
            ->whereNull('warehouse_id')
            ->distinct()
            ->orderBy('item_id');

        if ($limitInt !== null) {
            $query->limit($limitInt);
        }

        return $query->pluck('item_id')->map(fn ($id) => (int) $id)->all();
    }

    private function countNullRows(array $itemIds): int
    {
        if ($itemIds === []) {
            return 0;
        }

        return (int) DB::table('inventory_transactions')
            ->whereIn('item_id', $itemIds)
            ->whereNull('warehouse_id')
            ->count();
    }

    private function createBackupTable(): string
    {
        $suffix = now()->format('Ymd_His');
        $tableName = 'inventory_transactions_bak_'.$suffix;
        $attempt = 0;

        while (Schema::hasTable($tableName)) {
            $attempt++;
            $tableName = 'inventory_transactions_bak_'.$suffix.'_'.$attempt;

            if ($attempt > 99) {
                throw new \RuntimeException("Unable to allocate unique backup table name for suffix {$suffix}");
            }
        }

        DB::statement('CREATE TABLE `'.$tableName.'` AS SELECT * FROM `inventory_transactions` WHERE `warehouse_id` IS NULL');

        return $tableName;
    }

    /**
     * @param array<int, array{id: int, quantity: int, type: string, ref_type: string|null, ref_id: int|null}> $nullRows
     * @return array<int, int>
     */
    private function ledgerByWarehouse(int $itemId): array
    {
        $rows = InventoryTransaction::query()
            ->where('item_id', $itemId)
            ->whereNotNull('warehouse_id')
            ->where(function ($query) {
                $query->whereNull('transfer_status')
                    ->orWhere('transfer_status', '<>', 'cancelled');
            })
            ->get(['warehouse_id', 'quantity']);

        $ledger = [];

        foreach ($rows as $row) {
            $warehouseId = (int) $row->warehouse_id;
            $ledger[$warehouseId] = ($ledger[$warehouseId] ?? 0) + (int) $row->quantity;
        }

        return $ledger;
    }

    /**
     * @param array<int, int> $ledger
     */
    private function dominantWarehouseId(array $ledger, InventoryItem $item): int
    {
        if ($ledger !== []) {
            $max = max($ledger);
            $candidates = array_filter($ledger, static fn (int $qty): bool => $qty === $max);

            return (int) min(array_keys($candidates));
        }

        if ($item->default_warehouse_id) {
            return (int) $item->default_warehouse_id;
        }

        return 1;
    }

    /**
     * @param list<array{id: int, quantity: int}> $remaining
     * @param array<int, int> $ledger
     * @param array<int, array{warehouse_id: int, rule: string, quantity: int}> $assignments
     */
    private function assignRemaining(array $remaining, array $ledger, InventoryItem $item, array &$assignments): void
    {
        if ($remaining === []) {
            return;
        }

        $netNull = array_sum(array_column($remaining, 'quantity'));
        $dominant = $this->dominantWarehouseId($ledger, $item);

        $negatives = [];

        foreach ($ledger as $warehouseId => $qty) {
            if ($qty < 0) {
                $negatives[$warehouseId] = $qty;
            }
        }

        asort($negatives);

        $sisa = $netNull;

        foreach ($negatives as $warehouseId => $qty) {
            if ($sisa <= 0) {
                break;
            }

            if ($remaining === []) {
                break;
            }

            $target = min(abs($qty), $sisa);
            $assigned = 0;
            $stillRemaining = [];

            foreach ($remaining as $row) {
                if ($assigned < $target && $row['quantity'] > 0) {
                    $assignments[$row['id']] = [
                        'warehouse_id' => $warehouseId,
                        'rule' => 'negative',
                        'quantity' => $row['quantity'],
                    ];
                    $assigned += $row['quantity'];
                } else {
                    $stillRemaining[] = $row;
                }
            }

            $remaining = $stillRemaining;
            $sisa -= $assigned;
        }

        foreach ($remaining as $row) {
            $assignments[$row['id']] = [
                'warehouse_id' => $dominant,
                'rule' => 'dominant',
                'quantity' => $row['quantity'],
            ];
        }
    }

    /**
     * @return array<int, int> map of delivery_order_line id => warehouse id
     */
    private function deliveryOrderWarehouseMap(array $lineIds): array
    {
        $map = [];

        foreach (array_chunk($lineIds, 500) as $chunk) {
            $rows = DB::table('delivery_order_lines as dol')
                ->join('delivery_orders as do', 'do.id', '=', 'dol.delivery_order_id')
                ->whereIn('dol.id', $chunk)
                ->whereNotNull('do.warehouse_id')
                ->select('dol.id', 'do.warehouse_id')
                ->get();

            foreach ($rows as $row) {
                $map[(int) $row->id] = (int) $row->warehouse_id;
            }
        }

        return $map;
    }

    private function processItem(int $itemId, bool $persist): void
    {
        $item = InventoryItem::query()->find($itemId);

        if ($item === null) {
            return;
        }

        $nullRows = InventoryTransaction::query()
            ->where('item_id', $itemId)
            ->whereNull('warehouse_id')
            ->orderBy('id')
            ->get()
            ->map(static fn (InventoryTransaction $transaction): array => [
                'id' => (int) $transaction->id,
                'quantity' => (int) $transaction->quantity,
                'type' => (string) $transaction->transaction_type,
                'ref_type' => $transaction->reference_type !== null ? (string) $transaction->reference_type : null,
                'ref_id' => $transaction->reference_id !== null ? (int) $transaction->reference_id : null,
            ])
            ->all();

        if ($nullRows === []) {
            return;
        }

        $this->itemsProcessed++;

        $ledger = $this->ledgerByWarehouse($itemId);

        $saleLineIds = [];

        foreach ($nullRows as $row) {
            if ($row['type'] === 'sale' && $row['ref_type'] === 'delivery_order_line' && $row['ref_id'] !== null) {
                $saleLineIds[] = $row['ref_id'];
            }
        }

        $doWarehouseByLine = $this->deliveryOrderWarehouseMap(array_values(array_unique($saleLineIds)));

        $assignments = [];
        $remaining = [];

        foreach ($nullRows as $row) {
            if ($row['type'] === 'sale' && $row['ref_type'] === 'delivery_order_line' && $row['ref_id'] !== null
                && isset($doWarehouseByLine[$row['ref_id']])) {
                $warehouseId = $doWarehouseByLine[$row['ref_id']];
                $assignments[$row['id']] = [
                    'warehouse_id' => $warehouseId,
                    'rule' => 'sale_do',
                    'quantity' => $row['quantity'],
                ];

                continue;
            }

            $remaining[] = $row;
        }

        $this->assignRemaining($remaining, $ledger, $item, $assignments);

        foreach ($assignments as $rowId => $assignment) {
            if ($persist) {
                InventoryTransaction::query()
                    ->whereKey($rowId)
                    ->whereNull('warehouse_id')
                    ->update([
                        'warehouse_id' => $assignment['warehouse_id'],
                        'updated_at' => now(),
                    ]);
            }

            if ($assignment['rule'] === 'sale_do') {
                $this->filledSaleDo++;
            } elseif ($assignment['rule'] === 'negative') {
                $this->filledNegative++;
            } else {
                $this->filledDominant++;
            }

            $warehouseId = $assignment['warehouse_id'];
            $this->unitsByWarehouse[$warehouseId] = ($this->unitsByWarehouse[$warehouseId] ?? 0) + $assignment['quantity'];
        }
    }
}
