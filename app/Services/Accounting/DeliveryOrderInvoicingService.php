<?php

namespace App\Services\Accounting;

use App\Models\DeliveryOrder;
use Illuminate\Support\Facades\DB;

class DeliveryOrderInvoicingService
{
    /**
     * Quantity already invoiced (from draft/posted sales invoices linked via the
     * delivery_order_sales_invoice pivot) for each delivery order line, keyed by
     * delivery_order_lines.id.
     *
     * @return array<int, float>
     */
    public function invoicedQtyByDoLine(DeliveryOrder $do): array
    {
        $do->loadMissing('lines');
        $doLineIds = $do->lines->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        if ($doLineIds === []) {
            return [];
        }

        $rows = DB::table('sales_invoice_lines as sil')
            ->join('sales_invoices as si', 'si.id', '=', 'sil.invoice_id')
            ->join('delivery_order_sales_invoice as dosi', function ($join) use ($do) {
                $join->on('dosi.sales_invoice_id', '=', 'si.id')
                    ->where('dosi.delivery_order_id', '=', $do->id);
            })
            ->whereIn('si.status', ['draft', 'posted'])
            ->whereIn('sil.delivery_order_line_id', $doLineIds)
            ->groupBy('sil.delivery_order_line_id')
            ->selectRaw('sil.delivery_order_line_id as delivery_order_line_id, SUM(sil.qty) as qty')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->delivery_order_line_id] = (float) $row->qty;
        }

        return $result;
    }

    /**
     * Remaining invoicable quantity per delivery order line, clamped to zero
     * (tolerance 0.001).
     *
     * @return array<int, float>
     */
    public function remainingQtyByDoLine(DeliveryOrder $do): array
    {
        $invoiced = $this->invoicedQtyByDoLine($do);

        $remaining = [];
        foreach ($do->lines as $line) {
            $delivered = (float) $line->delivered_qty;
            $qty = $delivered - ($invoiced[$line->id] ?? 0.0);
            $remaining[(int) $line->id] = $qty > 0.001 ? $qty : 0.0;
        }

        return $remaining;
    }

    /**
     * Whether the delivery order still has at least one line with remaining qty.
     */
    public function hasRemaining(DeliveryOrder $do): bool
    {
        foreach ($this->remainingQtyByDoLine($do) as $remaining) {
            if ($remaining > 0.001) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether every delivery order line has been fully invoiced (and the DO has
     * at least one line).
     */
    public function isFullyInvoiced(DeliveryOrder $do): bool
    {
        if ($do->lines->isEmpty()) {
            return false;
        }

        foreach ($this->remainingQtyByDoLine($do) as $remaining) {
            if ($remaining > 0.001) {
                return false;
            }
        }

        return true;
    }
}
