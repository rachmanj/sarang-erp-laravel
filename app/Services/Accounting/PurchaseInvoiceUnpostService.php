<?php

namespace App\Services\Accounting;

use App\Models\Accounting\PurchaseInvoice;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Services\Documents\Support\DocumentDeletionSupport;
use App\Services\InventoryService;
use App\Services\PurchaseInvoiceService;

class PurchaseInvoiceUnpostService
{
    public function __construct(
        private PostingService $postingService,
        private DocumentDeletionSupport $deletionSupport,
        private InventoryService $inventoryService,
        private PurchaseInvoiceService $purchaseInvoiceService,
    ) {}

    /**
     * @return array<int, string>
     */
    public function getUnpostBlockers(PurchaseInvoice $invoice): array
    {
        $reasons = [];

        if ($invoice->status !== 'posted') {
            $reasons[] = 'Invoice is not posted';
        }

        if ((float) $invoice->paymentAllocations()->sum('amount') > 0) {
            $reasons[] = 'Invoice has payment allocations (Rp '.number_format($invoice->total_allocated, 2).')';
        }

        if ($invoice->closure_status === 'closed'
            && $invoice->closed_by_document_type !== 'direct_cash_purchase') {
            $reasons[] = 'Invoice has been closed';
        }

        if ($invoice->is_direct_purchase && ! $invoice->is_opening_balance) {
            $transactions = InventoryTransaction::query()
                ->where('reference_type', 'purchase_invoice')
                ->where('reference_id', $invoice->id)
                ->where('transaction_type', 'purchase')
                ->with('item')
                ->orderBy('id')
                ->get();

            foreach ($transactions as $transaction) {
                try {
                    $this->inventoryService->assertPurchaseTransactionRemovable($transaction);
                } catch (\Throwable $exception) {
                    $reasons[] = $exception->getMessage();
                }
            }
        }

        return $reasons;
    }

    public function canUnpost(PurchaseInvoice $invoice): bool
    {
        return $this->getUnpostBlockers($invoice) === [];
    }

    public function unpost(PurchaseInvoice $invoice, bool $deleteTax = true): void
    {
        if ($invoice->status !== 'posted') {
            return;
        }

        $this->deletionSupport->reverseJournalsFor(['purchase_invoice'], (int) $invoice->id);

        if ($invoice->is_direct_purchase && ! $invoice->is_opening_balance) {
            $this->reverseDirectPurchaseInventory($invoice);
        }

        if ($deleteTax) {
            $this->deletionSupport->deleteTaxTransactions('purchase_invoice', (int) $invoice->id);
        }

        $unpostAttributes = [
            'status' => 'draft',
            'posted_at' => null,
        ];

        if ($invoice->closed_by_document_type === 'direct_cash_purchase') {
            $unpostAttributes = array_merge($unpostAttributes, [
                'closure_status' => 'open',
                'closed_at' => null,
                'closed_by_document_type' => null,
                'closed_by_document_id' => null,
                'closed_by_user_id' => null,
            ]);
        }

        $invoice->forceFill($unpostAttributes)->save();
    }

    /**
     * @return array<int, string>
     */
    public function repairBrokenDirectPurchaseReversal(PurchaseInvoice $invoice): array
    {
        $messages = [];

        $brokenAdjustments = InventoryTransaction::query()
            ->where('reference_type', 'purchase_invoice')
            ->where('reference_id', $invoice->id)
            ->where('transaction_type', 'adjustment')
            ->where('quantity', '<', 0)
            ->get();

        foreach ($brokenAdjustments as $adjustment) {
            $adjustment->delete();
            $messages[] = "Removed broken reversal adjustment #{$adjustment->id}.";
        }

        $invoice->loadMissing(['lines.inventoryItem', 'lines.warehouse']);

        foreach ($invoice->lines as $line) {
            if (! $line->inventory_item_id) {
                continue;
            }

            $existingPurchase = InventoryTransaction::query()
                ->where('purchase_invoice_line_id', $line->id)
                ->where('transaction_type', 'purchase')
                ->first();

            if ($existingPurchase) {
                continue;
            }

            $existingByReference = InventoryTransaction::query()
                ->where('reference_type', 'purchase_invoice')
                ->where('reference_id', $invoice->id)
                ->where('item_id', $line->inventory_item_id)
                ->where('transaction_type', 'purchase')
                ->first();

            if ($existingByReference) {
                if (! $existingByReference->purchase_invoice_line_id) {
                    $existingByReference->update(['purchase_invoice_line_id' => $line->id]);
                    $messages[] = "Linked restored purchase transaction #{$existingByReference->id} to PI line #{$line->id}.";
                }

                continue;
            }

            $this->purchaseInvoiceService->createInventoryTransaction($line, $invoice);
            $messages[] = "Recreated purchase inventory for {$line->inventoryItem?->code} (qty {$line->qty}).";
        }

        $itemIds = $invoice->lines
            ->pluck('inventory_item_id')
            ->filter()
            ->unique()
            ->all();

        foreach ($itemIds as $itemId) {
            $item = InventoryItem::find($itemId);
            if ($item) {
                $this->inventoryService->updateItemValuation($item);
            }
        }

        return $messages;
    }

    private function reverseDirectPurchaseInventory(PurchaseInvoice $invoice): void
    {
        $transactions = InventoryTransaction::query()
            ->where('reference_type', 'purchase_invoice')
            ->where('reference_id', $invoice->id)
            ->where('transaction_type', 'purchase')
            ->orderBy('id')
            ->get();

        foreach ($transactions as $transaction) {
            $this->inventoryService->removePurchaseInventoryTransaction($transaction);
        }
    }
}
