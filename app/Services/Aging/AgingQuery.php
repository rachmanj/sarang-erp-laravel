<?php

namespace App\Services\Aging;

use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AgingQuery
{
    public function remainingDocuments(
        string $invoiceTable,
        string $allocationTable,
        ?int $companyEntityId = null,
        ?string $asOf = null,
    ): Builder {
        $asOf = $asOf ?? Carbon::today()->toDateString();

        $allocationSub = DB::table($allocationTable)
            ->select('invoice_id', DB::raw('COALESCE(SUM(amount), 0) as allocated_amount'))
            ->groupBy('invoice_id');

        $asOfQuoted = DB::getPdo()->quote($asOf);

        $query = DB::table("{$invoiceTable} as inv")
            ->leftJoinSub($allocationSub, 'alloc', 'alloc.invoice_id', '=', 'inv.id')
            ->where('inv.closure_status', 'open')
            ->where('inv.status', 'posted')
            ->whereRaw('inv.total_amount - COALESCE(alloc.allocated_amount, 0) > 0.005')
            ->select(
                'inv.id',
                'inv.invoice_no',
                'inv.date',
                'inv.due_date',
                'inv.company_entity_id',
                'inv.business_partner_id',
                'inv.total_amount',
                DB::raw('COALESCE(alloc.allocated_amount, 0) as paid_amount'),
                DB::raw('inv.total_amount - COALESCE(alloc.allocated_amount, 0) as remaining'),
                DB::raw("DATEDIFF({$asOfQuoted}, COALESCE(inv.due_date, inv.date)) as age_days"),
                DB::raw($this->bucketCaseSql('inv', $asOf).' as aging_bucket'),
            );

        if ($companyEntityId !== null) {
            $query->where('inv.company_entity_id', $companyEntityId);
        }

        return $query;
    }

    public function bucketCaseSql(string $alias = 'inv', ?string $asOf = null): string
    {
        $asOf = $asOf ?? Carbon::today()->toDateString();
        $asOfQuoted = DB::getPdo()->quote($asOf);

        $effectiveDue = "COALESCE({$alias}.due_date, {$alias}.date)";

        return "CASE
            WHEN DATEDIFF({$asOfQuoted}, {$effectiveDue}) <= 0 THEN 'not_due'
            WHEN DATEDIFF({$asOfQuoted}, {$effectiveDue}) <= 30 THEN '0_30'
            WHEN DATEDIFF({$asOfQuoted}, {$effectiveDue}) <= 60 THEN '31_60'
            WHEN DATEDIFF({$asOfQuoted}, {$effectiveDue}) <= 90 THEN '61_90'
            ELSE '90_plus'
        END";
    }

    public function bucketForDate(?string $dueDate, string $docDate, CarbonInterface $asOf): string
    {
        $due = $dueDate
            ? Carbon::parse($dueDate)->startOfDay()
            : Carbon::parse($docDate)->startOfDay();

        $asOfDay = Carbon::parse($asOf)->startOfDay();
        $daysPastDue = $due->diffInDays($asOfDay, false);

        if ($daysPastDue <= 0) {
            return 'not_due';
        }

        if ($daysPastDue <= 30) {
            return '0_30';
        }

        if ($daysPastDue <= 60) {
            return '31_60';
        }

        if ($daysPastDue <= 90) {
            return '61_90';
        }

        return '90_plus';
    }
}
