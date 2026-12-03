<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\CompanyEntity;
use App\Services\Aging\AgingQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AgingDocumentsController extends Controller
{
    private const BUCKETS = ['not_due', '0_30', '31_60', '61_90', '90_plus'];

    private const BUCKET_LABELS = [
        'not_due' => 'Belum jatuh tempo',
        '0_30' => '1–30 hari',
        '31_60' => '31–60 hari',
        '61_90' => '61–90 hari',
        '90_plus' => '> 90 hari',
        'all' => 'Semua bucket',
    ];

    public function __construct(
        private readonly AgingQuery $agingQuery,
    ) {}

    public function index(Request $request): View|StreamedResponse
    {
        $type = $request->input('type', 'ar') === 'ap' ? 'ap' : 'ar';
        $bucket = $request->input('bucket', 'all');
        if (! in_array($bucket, array_merge(['all'], self::BUCKETS), true)) {
            $bucket = 'all';
        }

        $asOf = $request->filled('as_of')
            ? Carbon::parse($request->input('as_of'))->toDateString()
            : Carbon::today()->toDateString();

        $selectedEntityId = null;
        if ($request->filled('entity_id')) {
            $entityId = (int) $request->input('entity_id');
            if (CompanyEntity::query()->whereKey($entityId)->where('is_active', true)->exists()) {
                $selectedEntityId = $entityId;
            }
        }

        $search = trim((string) $request->input('q', ''));

        [$invoiceTable, $allocationTable] = $type === 'ar'
            ? ['sales_invoices', 'sales_receipt_allocations']
            : ['purchase_invoices', 'purchase_payment_allocations'];

        $query = $this->agingQuery->remainingDocuments(
            $invoiceTable,
            $allocationTable,
            $selectedEntityId,
            $asOf,
        );

        $query->join('business_partners as bp', 'bp.id', '=', 'inv.business_partner_id')
            ->leftJoin('company_entities as ce', 'ce.id', '=', 'inv.company_entity_id');

        if ($bucket !== 'all') {
            $query->whereRaw($this->agingQuery->bucketCaseSql('inv', $asOf).' = ?', [$bucket]);
        }

        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(function ($inner) use ($like) {
                $inner->where('inv.invoice_no', 'like', $like)
                    ->orWhere('bp.name', 'like', $like);
            });
        }

        $summary = (clone $query)
            ->cloneWithout(['columns', 'orders'])
            ->selectRaw('COUNT(*) as doc_count, COALESCE(SUM(inv.total_amount - COALESCE(alloc.allocated_amount, 0)), 0) as total_remaining')
            ->first();

        $query->addSelect('bp.name as partner_name', 'ce.name as entity_name')
            ->orderByDesc(DB::raw('inv.total_amount - COALESCE(alloc.allocated_amount, 0)'));

        if ($request->input('export') === 'csv') {
            return $this->exportCsv($query, $type, $asOf);
        }

        $documents = $query->paginate(50)->withQueryString();

        $companyEntities = CompanyEntity::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name']);

        $titleSuffix = $type === 'ar' ? 'Piutang' : 'Utang';
        $partnerColumn = $type === 'ar' ? 'Pelanggan' : 'Vendor';

        return view('reports.aging-documents', [
            'type' => $type,
            'bucket' => $bucket,
            'asOf' => $asOf,
            'search' => $search,
            'selectedEntityId' => $selectedEntityId,
            'companyEntities' => $companyEntities,
            'documents' => $documents,
            'docCount' => (int) ($summary->doc_count ?? 0),
            'totalRemaining' => (float) ($summary->total_remaining ?? 0),
            'titleSuffix' => $titleSuffix,
            'partnerColumn' => $partnerColumn,
            'bucketLabels' => self::BUCKET_LABELS,
            'buckets' => self::BUCKETS,
        ]);
    }

    private function exportCsv(\Illuminate\Database\Query\Builder $query, string $type, string $asOf): StreamedResponse
    {
        $partnerHeader = $type === 'ar' ? 'Pelanggan' : 'Vendor';
        $filename = 'aging-documents-'.$type.'-'.$asOf.'.csv';

        return response()->streamDownload(function () use ($query, $partnerHeader) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, [
                'No. Dokumen',
                'Tanggal',
                'Jatuh Tempo',
                'Umur (hari)',
                'Bucket',
                $partnerHeader,
                'Entitas',
                'Total',
                'Sudah Dibayar',
                'Sisa',
            ]);

            (clone $query)->orderBy('inv.id')->chunk(200, function ($rows) use ($handle) {
                foreach ($rows as $row) {
                    fputcsv($handle, [
                        $row->invoice_no,
                        $row->date ? Carbon::parse($row->date)->format('d/m/Y') : '',
                        $row->due_date ? Carbon::parse($row->due_date)->format('d/m/Y') : '',
                        (int) $row->age_days,
                        self::BUCKET_LABELS[$row->aging_bucket] ?? $row->aging_bucket,
                        $row->partner_name,
                        $row->entity_name,
                        number_format((float) $row->total_amount, 2, ',', '.'),
                        number_format((float) $row->paid_amount, 2, ',', '.'),
                        number_format((float) $row->remaining, 2, ',', '.'),
                    ]);
                }
            });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
