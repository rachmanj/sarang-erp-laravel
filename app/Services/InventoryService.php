<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\InventoryValuation;
use App\Models\InventoryWarehouseStock;
use App\Models\Warehouse;
use App\Services\Accounting\JournalBuilders\InventoryAdjustmentJournalBuilder;
use App\Services\Accounting\PostingService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class InventoryService
{
    public function processPurchaseTransaction(int $itemId, int $quantity, float $unitCost, ?string $referenceType = null, ?int $referenceId = null, ?string $notes = null, ?int $warehouseId = null, ?int $purchaseInvoiceLineId = null)
    {
        return DB::transaction(function () use ($itemId, $quantity, $unitCost, $referenceType, $referenceId, $notes, $warehouseId, $purchaseInvoiceLineId) {
            $item = InventoryItem::query()->whereKey($itemId)->lockForUpdate()->firstOrFail();
            $totalCost = $quantity * $unitCost;

            $warehouseId = $this->resolveWarehouseId($item, $warehouseId);

            // Create purchase transaction
            $transaction = InventoryTransaction::create([
                'item_id' => $itemId,
                'warehouse_id' => $warehouseId,
                'transaction_type' => 'purchase',
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'total_cost' => $totalCost,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'purchase_invoice_line_id' => $purchaseInvoiceLineId,
                'transaction_date' => now()->toDateString(),
                'notes' => $notes ?? 'Purchase transaction',
                'created_by' => Auth::id(),
            ]);

            $this->updateWarehouseStock($itemId, $warehouseId, $quantity);

            // Update valuation
            $this->updateItemValuation($item);

            // Log the transaction
            app(AuditLogService::class)->logInventoryTransaction(
                'created',
                $transaction->id,
                null,
                $transaction->getAttributes(),
                "Purchase transaction: {$quantity} units at {$unitCost}"
            );

            return $transaction;
        });
    }

    public function ledgerStockOnHand(int $itemId, int $warehouseId): int
    {
        return (int) (InventoryTransaction::query()
            ->where('item_id', $itemId)
            ->where('warehouse_id', $warehouseId)
            ->where(function ($query) {
                $query->whereNull('transfer_status')
                    ->orWhere('transfer_status', '<>', 'cancelled');
            })
            ->sum('quantity') ?? 0);
    }

    public function processSaleTransaction(int $itemId, int $quantity, float $unitCost, ?string $referenceType = null, ?int $referenceId = null, ?string $notes = null, ?int $warehouseId = null, bool $enforceWarehouseStock = true)
    {
        return DB::transaction(function () use ($itemId, $quantity, $unitCost, $referenceType, $referenceId, $notes, $warehouseId, $enforceWarehouseStock) {
            $item = InventoryItem::query()->whereKey($itemId)->lockForUpdate()->firstOrFail();

            $warehouseId = $this->resolveWarehouseId($item, $warehouseId);

            if ($item->current_stock < $quantity) {
                throw new \Exception("Insufficient stock. Available: {$item->current_stock}, Required: {$quantity}");
            }

            if ($enforceWarehouseStock) {
                $warehouseStock = InventoryWarehouseStock::query()
                    ->where('item_id', $itemId)
                    ->where('warehouse_id', $warehouseId)
                    ->lockForUpdate()
                    ->first();

                $warehouseOnHand = $this->ledgerStockOnHand($itemId, $warehouseId);

                if ($warehouseOnHand < $quantity) {
                    $warehouseName = Warehouse::query()->whereKey($warehouseId)->value('name') ?? "#{$warehouseId}";
                    $itemLabel = $item->code ?: $item->name;

                    throw new \Exception("Insufficient stock at {$warehouseName} for {$itemLabel}. Available: {$warehouseOnHand}, Required: {$quantity}");
                }

                if ($warehouseStock) {
                    $warehouseStock->quantity_on_hand = $warehouseOnHand;
                    $warehouseStock->updateAvailableQuantity();
                    $warehouseStock->save();
                } else {
                    InventoryWarehouseStock::query()->create([
                        'item_id' => $itemId,
                        'warehouse_id' => $warehouseId,
                        'quantity_on_hand' => $warehouseOnHand,
                        'reserved_quantity' => 0,
                        'available_quantity' => $warehouseOnHand,
                        'min_stock_level' => 0,
                        'max_stock_level' => 0,
                        'reorder_point' => 0,
                    ]);
                }
            }

            $this->assertCanConsumeFifoLayers($item, (float) $quantity);

            $totalCost = $quantity * $unitCost;

            $transaction = InventoryTransaction::create([
                'item_id' => $itemId,
                'warehouse_id' => $warehouseId,
                'transaction_type' => 'sale',
                'quantity' => -$quantity,
                'unit_cost' => $unitCost,
                'total_cost' => -$totalCost,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'transaction_date' => now()->toDateString(),
                'notes' => $notes ?? 'Sale transaction',
                'created_by' => Auth::id(),
            ]);

            $this->updateWarehouseStock($itemId, $warehouseId, -$quantity);

            try {
                $this->logSalePhysicalStockObservations(
                    $item,
                    $warehouseId,
                    $quantity,
                    $referenceType,
                    $referenceId
                );
            } catch (\Throwable $e) {
                Log::debug('inventory.sale_physical_stock_observation_failed', [
                    'item_id' => $itemId,
                    'warehouse_id' => $warehouseId,
                    'error' => $e->getMessage(),
                ]);
            }

            $this->updateItemValuation($item);

            return $transaction;
        });
    }

    public function processAdjustmentTransaction(
        int $itemId,
        int $quantity,
        float $unitCost,
        ?string $notes = null,
        ?int $warehouseId = null,
        bool $postJournal = false,
        ?int $counterAccountId = null,
    ) {
        return DB::transaction(function () use ($itemId, $quantity, $unitCost, $notes, $warehouseId, $postJournal, $counterAccountId) {
            $item = InventoryItem::findOrFail($itemId);

            if ($quantity < 0) {
                $this->assertCanConsumeFifoLayers($item, abs((float) $quantity));
            }

            $totalCost = $quantity * $unitCost;

            $warehouseId = $this->resolveWarehouseId($item, $warehouseId);

            // Create adjustment transaction
            $transaction = InventoryTransaction::create([
                'item_id' => $itemId,
                'warehouse_id' => $warehouseId,
                'transaction_type' => 'adjustment',
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'total_cost' => $totalCost,
                'reference_type' => 'stock_adjustment',
                'reference_id' => null,
                'transaction_date' => now()->toDateString(),
                'notes' => $notes ?? 'Stock adjustment',
                'created_by' => Auth::id(),
            ]);

            $this->updateWarehouseStock($itemId, $warehouseId, $quantity);

            // Update valuation
            $this->updateItemValuation($item);

            if ($postJournal) {
                $this->postInventoryAdjustmentJournal($transaction, $counterAccountId);
            }

            return $transaction;
        });
    }

    private function postInventoryAdjustmentJournal(InventoryTransaction $transaction, ?int $counterAccountId = null): void
    {
        if (abs((float) $transaction->total_cost) < 0.005) {
            return;
        }

        $alreadyPosted = DB::table('journals')
            ->where('source_type', 'inventory_adjustment')
            ->where('source_id', $transaction->id)
            ->exists();

        if ($alreadyPosted) {
            return;
        }

        $transaction->loadMissing(['item']);

        $builder = app(InventoryAdjustmentJournalBuilder::class);
        $draft = $builder->build($transaction, $counterAccountId);

        $payload = [
            'date' => $draft->date ?? now()->toDateString(),
            'description' => $draft->description,
            'source_type' => 'inventory_adjustment',
            'source_id' => $transaction->id,
            'posted_by' => Auth::id() ?? $transaction->created_by,
            'company_entity_id' => app(CompanyEntityService::class)->getDefaultEntity()->id,
            'lines' => $draft->lines,
        ];

        app(PostingService::class)->postJournal($payload);
    }

    public function processTransferTransaction(int $fromItemId, int $toItemId, int $quantity, float $unitCost, ?string $notes = null)
    {
        return DB::transaction(function () use ($fromItemId, $toItemId, $quantity, $unitCost, $notes) {
            $fromItem = InventoryItem::findOrFail($fromItemId);
            $toItem = InventoryItem::findOrFail($toItemId);

            // Check stock availability
            if ($fromItem->current_stock < $quantity) {
                throw new \Exception("Insufficient stock in source item. Available: {$fromItem->current_stock}, Required: {$quantity}");
            }

            $this->assertCanConsumeFifoLayers($fromItem, (float) $quantity);

            $totalCost = $quantity * $unitCost;

            $fromWarehouseId = $this->resolveWarehouseId($fromItem, null);
            $toWarehouseId = $this->resolveWarehouseId($toItem, null);

            // Create outgoing transaction
            InventoryTransaction::create([
                'item_id' => $fromItemId,
                'warehouse_id' => $fromWarehouseId,
                'transaction_type' => 'transfer',
                'quantity' => -$quantity,
                'unit_cost' => $unitCost,
                'total_cost' => -$totalCost,
                'reference_type' => 'stock_transfer',
                'reference_id' => $toItemId,
                'transaction_date' => now()->toDateString(),
                'notes' => $notes ?? "Transfer to {$toItem->name}",
                'created_by' => Auth::id(),
            ]);

            // Create incoming transaction
            InventoryTransaction::create([
                'item_id' => $toItemId,
                'warehouse_id' => $toWarehouseId,
                'transaction_type' => 'transfer',
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'total_cost' => $totalCost,
                'reference_type' => 'stock_transfer',
                'reference_id' => $fromItemId,
                'transaction_date' => now()->toDateString(),
                'notes' => $notes ?? "Transfer from {$fromItem->name}",
                'created_by' => Auth::id(),
            ]);

            $this->updateWarehouseStock($fromItemId, $fromWarehouseId, -$quantity);
            $this->updateWarehouseStock($toItemId, $toWarehouseId, $quantity);

            // Update valuations for both items
            $this->updateItemValuationSafely($fromItem);
            $this->updateItemValuationSafely($toItem);

            return true;
        });
    }

    public function updateItemValuation(InventoryItem $item)
    {
        return $this->persistItemValuation($item, $this->calculateUnitCost($item));
    }

    public function updateItemValuationSafely(InventoryItem $item): InventoryValuation
    {
        try {
            return $this->updateItemValuation($item->fresh());
        } catch (\Throwable) {
            return $this->updateItemValuationAfterDataRepair($item->fresh());
        }
    }

    /**
     * Recalculate valuation after correcting historical inventory rows.
     * Uses tolerant FIFO replay so past sales that consumed phantom duplicate stock do not abort the repair.
     */
    public function updateItemValuationAfterDataRepair(InventoryItem $item): InventoryValuation
    {
        return $this->persistItemValuation($item, $this->calculateUnitCostForRepair($item));
    }

    private function persistItemValuation(InventoryItem $item, float $unitCost): InventoryValuation
    {
        $currentStock = $item->current_stock;
        $valuationDate = now()->toDateString();

        $existingValuation = InventoryValuation::where('item_id', $item->id)
            ->where('valuation_date', $valuationDate)
            ->first();

        if ($existingValuation && $existingValuation->quantity_on_hand == $currentStock) {
            return $existingValuation;
        }

        $totalValue = $currentStock * $unitCost;

        return InventoryValuation::updateOrCreate(
            [
                'item_id' => $item->id,
                'valuation_date' => $valuationDate,
            ],
            [
                'quantity_on_hand' => $currentStock,
                'unit_cost' => $unitCost,
                'total_value' => $totalValue,
                'valuation_method' => $item->valuation_method,
            ]
        );
    }

    public function calculateUnitCostForRepair(InventoryItem $item): float
    {
        $transactions = $item->transactions()
            ->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        if ($transactions->isEmpty()) {
            return (float) $item->purchase_price;
        }

        return match ($item->valuation_method) {
            'fifo' => $this->calculateFIFOCost($transactions, strict: false),
            'weighted_average' => $this->calculateMovingAverageCost($transactions)
                ?: (float) $item->purchase_price,
            default => (float) $item->purchase_price,
        };
    }

    public function getRemainingFifoLayers(InventoryItem $item): array
    {
        $transactions = $item->transactions()
            ->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        return $this->buildFifoLayers($transactions);
    }

    public function getFifoReplayError(InventoryItem $item): ?string
    {
        if ($this->shouldSkipFifoValidation($item)) {
            return null;
        }

        try {
            $this->getRemainingFifoLayers($item);

            return null;
        } catch (\Throwable $exception) {
            return $exception->getMessage();
        }
    }

    /**
     * @return list<array{
     *     before_transaction_id: int,
     *     transaction_date: string,
     *     shortfall: float,
     *     unit_cost: float,
     *     warehouse_id: int|null
     * }>
     */
    public function findFifoLayerDeficits(InventoryItem $item): array
    {
        if ($this->shouldSkipFifoValidation($item)) {
            return [];
        }

        $transactions = $item->transactions()
            ->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $layers = [];
        $deficits = [];

        foreach ($transactions as $transaction) {
            $type = $transaction->transaction_type;
            $qty = (float) $transaction->quantity;
            $unitCost = (float) $transaction->unit_cost;

            if (($type === 'purchase' && $qty > 0)
                || ($type === 'adjustment' && $qty > 0)
                || ($type === 'transfer' && $qty > 0 && $unitCost > 0)) {
                $layers[] = ['quantity' => $qty, 'unit_cost' => $unitCost];

                continue;
            }

            if (in_array($type, ['sale', 'adjustment', 'transfer'], true) && $qty < 0) {
                if ($type === 'transfer' && $unitCost <= 0) {
                    continue;
                }

                $need = abs($qty);
                $available = array_sum(array_column($layers, 'quantity'));

                if ($available + 0.00001 < $need) {
                    $deficits[] = [
                        'before_transaction_id' => (int) $transaction->id,
                        'transaction_date' => $transaction->transaction_date->format('Y-m-d'),
                        'shortfall' => round($need - $available, 4),
                        'unit_cost' => $unitCost > 0 ? $unitCost : (float) $item->purchase_price,
                        'warehouse_id' => $transaction->warehouse_id ?? $item->default_warehouse_id,
                    ];
                }

                $this->consumeFifoLayersWithCost($layers, $need);
            }
        }

        return $deficits;
    }

    public function getTolerantFifoLayerQuantity(InventoryItem $item): float
    {
        if ($this->shouldSkipFifoValidation($item)) {
            return (float) $item->current_stock;
        }

        $transactions = $item->transactions()
            ->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $layers = $this->buildFifoLayers($transactions, strict: false);

        return (float) array_sum(array_column($layers, 'quantity'));
    }

    public function getAvailableFifoQuantity(InventoryItem $item): float
    {
        if ($this->shouldSkipFifoValidation($item)) {
            return (float) $item->current_stock;
        }

        return array_sum(array_column($this->getRemainingFifoLayers($item), 'quantity'));
    }

    public function assertCanConsumeFifoLayers(InventoryItem $item, float $quantity): void
    {
        if ($this->shouldSkipFifoValidation($item)) {
            return;
        }

        $available = $this->getAvailableFifoQuantity($item);

        if ($available + 0.00001 < $quantity) {
            throw new \Exception(
                'Insufficient FIFO inventory layers to consume '.$quantity.' units. Available: '.(int) $available.'.'
            );
        }
    }

    public function calculateFifoConsumptionUnitCost(InventoryItem $item, float $quantity): float
    {
        $this->assertCanConsumeFifoLayers($item, $quantity);

        $layers = $this->getRemainingFifoLayers($item);
        $totalCost = 0.0;
        $this->consumeFifoLayersWithCost($layers, $quantity, $totalCost);

        return $quantity > 0 ? round($totalCost / $quantity, 4) : 0;
    }

    public function calculateFifoConsumptionUnitCostBeforeTransaction(
        InventoryItem $item,
        float $quantity,
        int $beforeTransactionId
    ): float {
        $transactions = $item->transactions()
            ->where('id', '<', $beforeTransactionId)
            ->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $layers = $this->buildFifoLayers($transactions);
        $totalCost = 0.0;
        $unconsumed = $this->consumeFifoLayersWithCost($layers, $quantity, $totalCost);

        if ($unconsumed > 0.00001) {
            throw new \Exception(
                'Cannot derive FIFO cost before transaction '.$beforeTransactionId.': insufficient layers for '
                .$quantity.' units. Available: '.(int) ($quantity - $unconsumed).'.'
            );
        }

        return $quantity > 0 ? round($totalCost / $quantity, 4) : 0.0;
    }

    public function assertPurchaseTransactionRemovable(InventoryTransaction $transaction): void
    {
        if ($transaction->transaction_type !== 'purchase' || (float) $transaction->quantity <= 0) {
            throw new \InvalidArgumentException('Expected a positive purchase inventory transaction.');
        }

        $item = InventoryItem::query()->findOrFail($transaction->item_id);
        $quantity = (int) round((float) $transaction->quantity);

        if ($item->current_stock < $quantity) {
            throw new \Exception(
                "Cannot reverse {$quantity} units of {$item->name}. "
                ."On hand: {$item->current_stock}. Some units may already have been sold or transferred."
            );
        }

        if ($this->shouldSkipFifoValidation($item)) {
            return;
        }

        $transactions = $item->transactions()
            ->where('id', '!=', $transaction->id)
            ->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $this->buildFifoLayers($transactions);
    }

    public function removePurchaseInventoryTransaction(InventoryTransaction $transaction): void
    {
        $this->assertPurchaseTransactionRemovable($transaction);

        $item = InventoryItem::query()->findOrFail($transaction->item_id);
        $quantity = (int) round((float) $transaction->quantity);

        $warehouseId = $this->resolveWarehouseId(
            $item,
            $transaction->warehouse_id ? (int) $transaction->warehouse_id : null
        );
        $this->updateWarehouseStock((int) $transaction->item_id, $warehouseId, -$quantity);

        $transaction->delete();

        $this->updateItemValuation($item->fresh());
    }

    public function calculateUnitCost(InventoryItem $item)
    {
        $transactions = $item->transactions()
            ->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        if ($transactions->isEmpty()) {
            return $item->purchase_price;
        }

        switch ($item->valuation_method) {
            case 'fifo':
                return $this->calculateFIFOCost($transactions);
            case 'weighted_average':
                return $this->calculateMovingAverageCost($transactions);
            default:
                return $item->purchase_price;
        }
    }

    private function calculateFIFOCost($transactions, bool $strict = true): float
    {
        $layers = $this->buildFifoLayers($transactions, $strict);

        if ($layers === []) {
            $purchaseAverage = $this->calculateWeightedAverageCost(
                $transactions->where('transaction_type', 'purchase')
            );

            return $purchaseAverage > 0 ? round($purchaseAverage, 4) : 0;
        }

        $totalQty = array_sum(array_column($layers, 'quantity'));
        $totalCost = array_sum(array_map(
            fn (array $layer) => $layer['quantity'] * $layer['unit_cost'],
            $layers
        ));

        return $totalQty > 0 ? round($totalCost / $totalQty, 4) : 0;
    }

    /**
     * @return array<int, array{quantity: float, unit_cost: float}>
     */
    private function buildFifoLayers($transactions, bool $strict = true): array
    {
        $layers = [];

        foreach ($transactions as $transaction) {
            $type = $transaction->transaction_type;
            $qty = (float) $transaction->quantity;
            $unitCost = (float) $transaction->unit_cost;

            if ($type === 'purchase' && $qty > 0) {
                $layers[] = ['quantity' => $qty, 'unit_cost' => $unitCost];

                continue;
            }

            if ($type === 'adjustment' && $qty > 0) {
                $layers[] = ['quantity' => $qty, 'unit_cost' => $unitCost];

                continue;
            }

            if ($type === 'transfer' && $qty > 0 && $unitCost > 0) {
                $layers[] = ['quantity' => $qty, 'unit_cost' => $unitCost];

                continue;
            }

            if (in_array($type, ['sale', 'adjustment', 'transfer'], true) && $qty < 0) {
                if ($type === 'transfer' && $unitCost <= 0) {
                    continue;
                }

                if ($strict) {
                    $this->consumeFifoLayers($layers, abs($qty));
                } else {
                    $this->consumeFifoLayersWithCost($layers, abs($qty));
                }
            }
        }

        return array_values(array_filter(
            $layers,
            fn (array $layer) => $layer['quantity'] > 0.00001
        ));
    }

    /**
     * @param  array<int, array{quantity: float, unit_cost: float}>  $layers
     */
    private function shouldSkipFifoValidation(InventoryItem $item): bool
    {
        return $item->item_type === 'service' || $item->valuation_method !== 'fifo';
    }

    private function consumeFifoLayers(array &$layers, float $quantityToConsume): void
    {
        $unconsumedQuantity = $this->consumeFifoLayersWithCost($layers, $quantityToConsume);

        if ($unconsumedQuantity > 0.00001) {
            throw new \Exception('Insufficient FIFO inventory layers to consume '.$quantityToConsume.' units.');
        }
    }

    /**
     * @param  array<int, array{quantity: float, unit_cost: float}>  $layers
     * @return float Unconsumed quantity remaining after the operation
     */
    private function consumeFifoLayersWithCost(array &$layers, float $quantityToConsume, ?float &$totalCost = null): float
    {
        $remaining = $quantityToConsume;
        $consumedCost = 0.0;

        foreach ($layers as $index => $layer) {
            if ($remaining <= 0) {
                break;
            }

            $consumed = min($remaining, $layer['quantity']);
            $layers[$index]['quantity'] -= $consumed;
            $remaining -= $consumed;
            $consumedCost += $consumed * $layer['unit_cost'];
        }

        if ($totalCost !== null) {
            $totalCost = $consumedCost;
        }

        return $remaining;
    }

    private function calculateMovingAverageCost($transactions): float
    {
        $quantity = 0.0;
        $totalCost = 0.0;

        foreach ($transactions as $transaction) {
            $qty = (float) $transaction->quantity;

            if ($qty > 0) {
                $quantity += $qty;
                $totalCost += (float) $transaction->total_cost;
            } elseif ($qty < 0) {
                $average = $quantity > 0 ? $totalCost / $quantity : 0.0;
                $outQty = abs($qty);
                $totalCost -= $outQty * $average;
                $quantity -= $outQty;
            }
        }

        return $quantity > 0 ? $totalCost / $quantity : 0.0;
    }

    private function calculateWeightedAverageCost($transactions)
    {
        $totalCost = 0;
        $totalQuantity = 0;

        foreach ($transactions as $transaction) {
            $totalCost += $transaction->total_cost;
            $totalQuantity += $transaction->quantity;
        }

        return $totalQuantity > 0 ? $totalCost / $totalQuantity : 0;
    }

    public function getLowStockItems()
    {
        return InventoryItem::with('category')
            ->active()
            ->lowStock()
            ->orderBy('name')
            ->get();
    }

    public function getInventoryValuationReport()
    {
        return InventoryItem::with(['category', 'valuations'])
            ->active()
            ->get()
            ->map(function ($item) {
                $latestValuation = $item->valuations()
                    ->orderBy('valuation_date', 'desc')
                    ->first();

                return [
                    'item' => $item,
                    'current_stock' => $item->current_stock,
                    'current_value' => $item->current_value,
                    'latest_valuation' => $latestValuation,
                ];
            });
    }

    public function checkReorderPoints()
    {
        $lowStockItems = $this->getLowStockItems();

        return $lowStockItems->map(function ($item) {
            return [
                'item' => $item,
                'current_stock' => $item->current_stock,
                'reorder_point' => $item->reorder_point,
                'shortage' => $item->reorder_point - $item->current_stock,
            ];
        });
    }

    public function generateInventoryReport(?string $startDate = null, ?string $endDate = null)
    {
        $startDate = $startDate ?? now()->startOfMonth()->toDateString();
        $endDate = $endDate ?? now()->endOfMonth()->toDateString();

        $items = InventoryItem::with(['category', 'transactions'])
            ->active()
            ->get()
            ->map(function ($item) use ($startDate, $endDate) {
                $transactions = $item->transactions()
                    ->whereBetween('transaction_date', [$startDate, $endDate])
                    ->get();

                $purchases = $transactions->where('transaction_type', 'purchase');
                $sales = $transactions->where('transaction_type', 'sale');
                $adjustments = $transactions->where('transaction_type', 'adjustment');

                return [
                    'item' => $item,
                    'opening_stock' => $this->getOpeningStock($item, $startDate),
                    'purchases' => $purchases->sum('quantity'),
                    'sales' => abs($sales->sum('quantity')),
                    'adjustments' => $adjustments->sum('quantity'),
                    'closing_stock' => $item->current_stock,
                    'total_purchase_value' => $purchases->sum('total_cost'),
                    'total_sale_value' => abs($sales->sum('total_cost')),
                ];
            });

        return $items;
    }

    private function getOpeningStock(InventoryItem $item, string $startDate)
    {
        $openingTransactions = $item->transactions()
            ->where('transaction_date', '<', $startDate)
            ->get();

        $openingIn = $openingTransactions->where('transaction_type', 'purchase')->sum('quantity');
        $openingOut = $openingTransactions->whereIn('transaction_type', ['sale', 'adjustment'])->sum('quantity');

        return $openingIn - $openingOut;
    }

    public function resolveWarehouseId(InventoryItem $item, ?int $warehouseId = null): int
    {
        if ($warehouseId) {
            return $warehouseId;
        }

        $resolved = $item->default_warehouse_id ?? Warehouse::query()->min('id');

        if (! $resolved) {
            throw new RuntimeException("Cannot resolve warehouse for inventory item {$item->code}.");
        }

        return (int) $resolved;
    }

    private function logSalePhysicalStockObservations(
        InventoryItem $item,
        int $warehouseId,
        int $quantitySold,
        ?string $referenceType,
        ?int $referenceId
    ): void {
        $physicalAtWarehouseAfter = (float) (DB::table('inventory_warehouse_stock')
            ->where('item_id', $item->id)
            ->where('warehouse_id', $warehouseId)
            ->value('quantity_on_hand') ?? 0);

        $physicalAtWarehouseBefore = $physicalAtWarehouseAfter + $quantitySold;

        $ledgerCurrentStock = (float) $item->fresh()->current_stock;
        $physicalStockTotal = (float) DB::table('inventory_warehouse_stock')
            ->where('item_id', $item->id)
            ->sum('quantity_on_hand');

        if ($physicalAtWarehouseBefore < $quantitySold) {
            Log::warning('inventory.sale_exceeds_physical_stock', [
                'item_id' => $item->id,
                'item_code' => $item->code,
                'quantity_dijual' => $quantitySold,
                'ledger_current_stock' => $ledgerCurrentStock,
                'physical_stock_sebelum' => $physicalAtWarehouseBefore,
                'warehouse_id' => $warehouseId,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'user_id' => Auth::id(),
            ]);
        }

        if (abs($physicalStockTotal - $ledgerCurrentStock) > 0.0001) {
            Log::warning('inventory.sale_ledger_physical_mismatch', [
                'item_id' => $item->id,
                'item_code' => $item->code,
                'ledger_current_stock' => $ledgerCurrentStock,
                'physical_stock_total' => $physicalStockTotal,
                'selisih' => $ledgerCurrentStock - $physicalStockTotal,
            ]);
        }
    }

    private function updateWarehouseStock(int $itemId, int $warehouseId, int $quantityChange)
    {
        return app(InventoryWarehouseStockService::class)->applyDelta($itemId, $warehouseId, $quantityChange);
    }
}
