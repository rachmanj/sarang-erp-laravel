<?php

namespace App\Http\Controllers\Accounting;

use App\Exports\SalesInvoiceListExport;
use App\Http\Controllers\Concerns\HandlesDocumentDeletion;
use App\Http\Controllers\Controller;
use App\Models\Accounting\SalesInvoice;
use App\Models\Accounting\SalesInvoiceLine;
use App\Models\BusinessPartner;
use App\Models\CompanyEntity;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderLine;
use App\Models\InventoryItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\SalesQuotation;
use App\Models\User;
use App\Services\Accounting\DirectSalesPostingService;
use App\Services\Accounting\JournalBuilders\SalesInvoiceJournalBuilder;
use App\Services\Accounting\PostingService;
use App\Services\Accounting\SalesInvoicePostingMath;
use App\Services\CompanyEntityService;
use App\Services\DocumentClosureService;
use App\Services\DocumentNumberingService;
use App\Services\DocumentRelationshipService;
use App\Services\Documents\DocumentType;
use App\Services\SalesWorkflowAuditService;
use App\Support\DocumentOpenState;
use App\Support\PostingErrorPresenter;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;
use Yajra\DataTables\Facades\DataTables;

class SalesInvoiceController extends Controller
{
    use HandlesDocumentDeletion;

    public function __construct(
        private PostingService $posting,
        private DocumentNumberingService $documentNumberingService,
        private DocumentClosureService $documentClosureService,
        private DocumentRelationshipService $documentRelationshipService,
        private CompanyEntityService $companyEntityService,
        private SalesInvoiceJournalBuilder $salesInvoiceJournalBuilder,
        private DirectSalesPostingService $directSalesPostingService,
    ) {
        $this->middleware(['auth']);
        $this->middleware('permission:ar.invoices.view')->only(['index', 'show']);
        $this->middleware('permission:ar.invoices.create')->only(['create', 'store', 'edit', 'update']);
        $this->middleware('permission:ar.invoices.post')->only(['post']);
        $this->middleware('permission:ar.invoices.delete')->only(['destroy', 'deletePreview']);
    }

    public function index()
    {
        $ptCahaya = \App\Models\CompanyEntity::where('code', '71')->first();
        $cvCahaya = \App\Models\CompanyEntity::where('code', '72')->first();

        return view('sales_invoices.index', compact('ptCahaya', 'cvCahaya'));
    }

    public function create(Request $request)
    {
        $accounts = DB::table('accounts')->where('is_postable', 1)->orderBy('code')->get();
        $customers = DB::table('business_partners')->where('partner_type', 'customer')->orderBy('name')->get();
        $taxCodes = DB::table('tax_codes')->orderBy('code')->get();
        $projects = DB::table('projects')->orderBy('code')->get(['id', 'code', 'name']);
        $departments = DB::table('departments')->orderBy('code')->get(['id', 'code', 'name']);
        $entities = $this->companyEntityService->getActiveEntities();
        $defaultEntity = $this->companyEntityService->getDefaultEntity();

        $prefill = null;
        $salesQuotation = null;
        $deliveryOrder = null;
        $invoicableDeliveryOrders = DeliveryOrder::whereIn('status', ['delivered', 'completed'])
            ->where(function ($q) {
                $q->whereNull('closure_status')->orWhere('closure_status', '!=', 'closed');
            })
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('delivery_order_sales_invoice')
                    ->whereColumn('delivery_order_sales_invoice.delivery_order_id', 'delivery_orders.id');
            })
            ->orderBy('created_at', 'desc')
            ->limit(50)
            ->with('customer')
            ->get();
        $fromDo = (bool) $request->query('from_do');

        $ids = $request->input('delivery_order_id');
        $ids = is_array($ids) ? $ids : ($ids ? [$ids] : []);
        $idsParam = $request->input('delivery_order_ids');
        if (is_string($idsParam)) {
            $ids = array_merge($ids, array_map('intval', array_map('trim', explode(',', $idsParam))));
        } elseif (is_array($idsParam)) {
            $ids = array_merge($ids, $idsParam);
        }
        $deliveryOrderIds = array_filter(array_unique(array_map('intval', $ids)));
        if (! empty($deliveryOrderIds)) {
            $deliveryOrders = DeliveryOrder::with(['salesOrder', 'lines.inventoryItem.category', 'lines.account', 'lines.salesOrderLine'])
                ->whereIn('id', $deliveryOrderIds)
                ->get();

            if ($deliveryOrders->count() !== count($deliveryOrderIds)) {
                return redirect()->route('sales-invoices.create')
                    ->with('error', 'One or more delivery orders could not be found.');
            }

            foreach ($deliveryOrders as $do) {
                if (! in_array($do->status, ['delivered', 'completed'])) {
                    return redirect()->route('sales-invoices.create')
                        ->with('error', 'Only delivered or completed delivery orders can be converted. DO '.($do->do_number ?? '#'.$do->id).' is not ready.');
                }
                if (($do->closure_status ?? 'open') === 'closed') {
                    return redirect()->route('sales-invoices.create')
                        ->with('error', 'Delivery order '.($do->do_number ?? '#'.$do->id).' has already been invoiced.');
                }
            }

            $firstDo = $deliveryOrders->first();
            $customerId = $firstDo->business_partner_id;
            $companyEntityId = $firstDo->company_entity_id ?? $defaultEntity->id;
            foreach ($deliveryOrders as $do) {
                if ($do->business_partner_id != $customerId || ($do->company_entity_id ?? $defaultEntity->id) != $companyEntityId) {
                    return redirect()->route('sales-invoices.create')
                        ->with('error', 'All selected delivery orders must have the same customer and company entity.');
                }
            }

            $alreadyInvoiced = DB::table('delivery_order_sales_invoice')
                ->whereIn('delivery_order_id', $deliveryOrderIds)
                ->exists();
            if ($alreadyInvoiced) {
                $existing = DB::table('delivery_order_sales_invoice')
                    ->whereIn('delivery_order_id', $deliveryOrderIds)
                    ->first();
                $existingSi = SalesInvoice::find($existing->sales_invoice_id);

                return redirect()->route('sales-invoices.create')
                    ->with('error', 'A Sales Invoice (#'.($existingSi?->invoice_no ?? $existing->sales_invoice_id).') already exists for one or more of these Delivery Orders.');
            }

            $deliveryOrder = $deliveryOrders->count() === 1 ? $deliveryOrders->first() : null;
            $prefill = $this->buildPrefillFromDeliveryOrders($deliveryOrders, $defaultEntity->id);
        } elseif ($request->has('quotation_id')) {
            $salesQuotation = SalesQuotation::with(['lines.inventoryItem.category', 'lines.account', 'businessPartner', 'companyEntity'])->findOrFail($request->quotation_id);

            $prefill = [
                'date' => now()->toDateString(),
                'business_partner_id' => $salesQuotation->business_partner_id,
                'company_entity_id' => $salesQuotation->company_entity_id ?? $defaultEntity->id,
                'description' => 'From Quotation '.($salesQuotation->quotation_no ?: ('#'.$salesQuotation->id)),
                'lines' => $salesQuotation->lines->map(function ($line) {
                    $accountId = (int) $line->account_id;
                    $accountDisplay = null;
                    $hasInventoryItem = ! empty($line->inventory_item_id);
                    if ($hasInventoryItem && $line->inventoryItem) {
                        $salesAccount = $line->inventoryItem->getAccountByType('sales');
                        if ($salesAccount) {
                            $accountId = $salesAccount->id;
                            $accountDisplay = $salesAccount->code.' - '.$salesAccount->name;
                        } else {
                            $acc = $line->account;
                            $accountDisplay = $acc ? ($acc->code.' - '.$acc->name) : null;
                        }
                    }
                    if (! $accountDisplay && $line->account_id) {
                        $acc = \App\Models\Accounting\Account::find($line->account_id);
                        $accountDisplay = $acc ? ($acc->code.' - '.$acc->name) : null;
                    }

                    return [
                        'inventory_item_id' => $line->inventory_item_id,
                        'item_code' => optional($line->inventoryItem)->code ?? $line->item_code,
                        'item_name' => optional($line->inventoryItem)->name ?? $line->item_name ?? $line->description,
                        'account_id' => $accountId,
                        'account_display' => $accountDisplay,
                        'has_inventory_item' => $hasInventoryItem,
                        'description' => $line->description ?? $line->item_name,
                        'qty' => (float) $line->qty,
                        'unit_price' => (float) $line->unit_price,
                        'tax_code_id' => $line->tax_code_id ? (int) $line->tax_code_id : null,
                        'wtax_rate' => (float) ($line->wtax_rate ?? 0),
                        'project_id' => null,
                        'dept_id' => null,
                    ];
                }),
            ];
        }

        $vatTaxCodes = DB::table('tax_codes')->where('type', 'ppn_output')->whereIn('rate', [11, 12])->orderBy('rate')->get(['id', 'code', 'rate']);
        $cashAccounts = DB::table('accounts')
            ->where('code', 'LIKE', '1.1.1%')
            ->where('code', '!=', '1.1.1')
            ->where('is_postable', 1)
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
        $directSale = $request->boolean('direct', false) || old('is_direct_sale', false);

        return view('sales_invoices.create', compact('accounts', 'customers', 'taxCodes', 'vatTaxCodes', 'projects', 'departments', 'entities', 'defaultEntity', 'prefill', 'salesQuotation', 'deliveryOrder', 'invoicableDeliveryOrders', 'fromDo', 'cashAccounts', 'directSale'));
    }

    public function getDocumentNumber(Request $request)
    {
        $entityId = $request->input('company_entity_id');
        $date = $request->input('date', now()->toDateString());

        try {
            if (! $entityId) {
                return response()->json(['error' => 'Company entity is required'], 400);
            }

            $documentNumber = $this->documentNumberingService->previewNumber('sales_invoice', $date, [
                'company_entity_id' => $entityId,
            ]);

            return response()->json(['document_number' => $documentNumber]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Error generating document number: '.$e->getMessage()], 500);
        }
    }

    private function buildPrefillFromDeliveryOrders($deliveryOrders, int $defaultEntityId): array
    {
        $deliveryOrders = collect($deliveryOrders);
        $firstDo = $deliveryOrders->first();
        $refs = $deliveryOrders->map(fn ($d) => $d->salesOrder?->reference_no)->filter()->unique()->values();
        $referenceNo = $refs->isEmpty() ? null : $refs->implode(', ');
        $doNumbers = $deliveryOrders->map(fn ($d) => $d->do_number ?: ('#'.$d->id))->implode(', ');

        $lines = collect();
        foreach ($deliveryOrders as $deliveryOrder) {
            $salesOrder = $deliveryOrder->salesOrder;
            foreach ($deliveryOrder->lines as $l) {
                $accountId = (int) $l->account_id;
                $accountDisplay = null;
                if ($l->inventory_item_id && $l->inventoryItem) {
                    $salesAccount = $l->inventoryItem->getAccountByType('sales');
                    if ($salesAccount) {
                        $accountId = $salesAccount->id;
                        $accountDisplay = $salesAccount->code.' - '.$salesAccount->name;
                    } else {
                        $acc = $l->account;
                        $accountDisplay = $acc ? ($acc->code.' - '.$acc->name) : null;
                    }
                }
                if (! $accountDisplay && $l->account_id) {
                    $acc = \App\Models\Accounting\Account::find($l->account_id);
                    $accountDisplay = $acc ? ($acc->code.' - '.$acc->name) : null;
                }
                $soLine = $l->salesOrderLine;
                $taxCodeId = $l->tax_code_id ?? ($soLine?->tax_code_id);
                $wtaxRate = $soLine ? (float) ($soLine->wtax_rate ?? 0) : 0;
                $dqty = (float) $l->delivered_qty;
                $dprice = (float) $l->unit_price;
                $linePct = $soLine ? (float) ($soLine->discount_percentage ?? 0) : 0.0;
                $lineAmtInput = 0.0;
                if ($soLine && $linePct <= 0.0) {
                    $solAmt = (float) ($soLine->discount_amount ?? 0);
                    $solQty = (float) ($soLine->qty ?: 0);
                    $lineAmtInput = ($solQty > 0 && $solAmt > 0)
                        ? round($solAmt * ($dqty / $solQty), 2)
                        : $solAmt;
                }
                [$lineDiscAmt, $lineDiscPct] = SalesOrderLine::resolveLineDppDiscount(
                    $dqty,
                    $dprice,
                    $linePct > 0 ? $linePct : null,
                    $linePct > 0 ? 0.0 : $lineAmtInput
                );
                $lineTotalAmount = $soLine
                    ? SalesOrderLine::computeAmountFromPricing(
                        $dqty,
                        $dprice,
                        $soLine->vat_rate,
                        $soLine->wtax_rate,
                        $lineDiscAmt
                    )
                    : ($dqty * $dprice);
                $lines->push([
                    'delivery_order_line_id' => $l->id,
                    'delivery_order_id' => $deliveryOrder->id,
                    'inventory_item_id' => $l->inventory_item_id,
                    'part_number_id' => $l->part_number_id,
                    'item_code' => optional($l->inventoryItem)->code ?? $l->item_code,
                    'item_name' => optional($l->inventoryItem)->name ?? $l->item_name ?? $l->description,
                    'account_id' => $accountId,
                    'account_display' => $accountDisplay,
                    'has_inventory_item' => ! empty($l->inventory_item_id),
                    'description' => $l->description ?? optional($l->inventoryItem)->description ?? $l->item_name,
                    'qty' => (float) $l->delivered_qty,
                    'unit_price' => (float) $l->unit_price,
                    'tax_code_id' => $taxCodeId ? (int) $taxCodeId : null,
                    'wtax_rate' => $wtaxRate,
                    'discount_amount' => $lineDiscAmt,
                    'discount_percentage' => $lineDiscPct,
                    'total_amount' => $lineTotalAmount,
                ]);
            }
        }

        $headerSo = $firstDo->salesOrder;

        return [
            'date' => now()->toDateString(),
            'business_partner_id' => $firstDo->business_partner_id,
            'business_partner_project_id' => $firstDo->business_partner_project_id,
            'company_entity_id' => $firstDo->company_entity_id ?? $defaultEntityId,
            'description' => 'From DO '.$doNumbers,
            'reference_no' => $referenceNo,
            'delivery_order_ids' => $deliveryOrders->pluck('id')->values()->all(),
            'discount_amount' => $headerSo ? (float) ($headerSo->discount_amount ?? 0) : 0.0,
            'discount_percentage' => $headerSo ? (float) ($headerSo->discount_percentage ?? 0) : 0.0,
            'lines' => $lines->all(),
        ];
    }

    private function resolveLineDataFromDeliveryOrder(array $lineData, ?int $lineIndex = null, $deliveryOrders = null): array
    {
        $deliveryOrderLineId = $lineData['delivery_order_line_id'] ?? null;
        $doLine = null;
        if ($deliveryOrderLineId) {
            $doLine = DeliveryOrderLine::with('inventoryItem')->find($deliveryOrderLineId);
        } elseif ($lineIndex !== null && $deliveryOrders && $deliveryOrders->isNotEmpty()) {
            $doLines = $deliveryOrders->flatMap(fn ($do) => $do->lines->values())->values();
            $doLine = $doLines->get($lineIndex);
            if ($doLine && ! $doLine->relationLoaded('inventoryItem')) {
                $doLine->load('inventoryItem');
            }
        }
        if (! $doLine) {
            return [
                'delivery_order_line_id' => $lineData['delivery_order_line_id'] ?? null,
                'item_code' => $lineData['item_code'] ?? $lineData['item_code_display'] ?? null,
                'item_name' => $lineData['item_name'] ?? $lineData['item_name_display'] ?? null,
                'inventory_item_id' => $lineData['inventory_item_id'] ?? null,
                'part_number_id' => $lineData['part_number_id'] ?? null,
            ];
        }
        $itemCode = $lineData['item_code'] ?? $lineData['item_code_display'] ?? null;
        $itemName = $lineData['item_name'] ?? $lineData['item_name_display'] ?? null;
        $inventoryItemId = $lineData['inventory_item_id'] ?? null;
        $partNumberId = $lineData['part_number_id'] ?? null;
        if (empty($itemCode)) {
            $itemCode = $doLine->item_code ?? optional($doLine->inventoryItem)->code;
        }
        if (empty($itemName)) {
            $itemName = $doLine->item_name ?? optional($doLine->inventoryItem)->name ?? $lineData['description'] ?? null;
        }
        if (empty($inventoryItemId)) {
            $inventoryItemId = $doLine->inventory_item_id;
        }
        if (empty($partNumberId)) {
            $partNumberId = $doLine->part_number_id;
        }
        $resolvedDeliveryOrderLineId = $deliveryOrderLineId ?? $doLine->id;

        return [
            'delivery_order_line_id' => $resolvedDeliveryOrderLineId,
            'item_code' => $itemCode,
            'item_name' => $itemName,
            'inventory_item_id' => $inventoryItemId,
            'part_number_id' => $partNumberId,
        ];
    }

    /**
     * Line amount aligned with {@see SalesOrderLine} / sales order: base + VAT − WTax on base.
     * When the invoice line is tied to a delivery order line, tax rates come from the sales order line.
     */
    private function resolveSalesInvoiceLineAmount(array $l): float
    {
        [$dppDisc] = SalesOrderLine::resolveLineDppDiscount(
            (float) $l['qty'],
            (float) $l['unit_price'],
            isset($l['discount_percentage']) ? (float) $l['discount_percentage'] : null,
            isset($l['discount_amount']) ? (float) $l['discount_amount'] : null
        );

        $line = new SalesInvoiceLine([
            'qty' => (float) $l['qty'],
            'unit_price' => (float) $l['unit_price'],
            'delivery_order_line_id' => $l['delivery_order_line_id'] ?? null,
            'tax_code_id' => $l['tax_code_id'] ?? null,
            'wtax_rate' => $l['wtax_rate'] ?? 0,
            'discount_amount' => $dppDisc,
        ]);

        return SalesInvoicePostingMath::computedGrossAmountForLine($line);
    }

    public function edit(int $id)
    {
        $invoice = SalesInvoice::with(['lines.account', 'lines.taxCode', 'lines.inventoryItem'])->findOrFail($id);

        if ($invoice->status !== 'draft') {
            return redirect()->route('sales-invoices.show', $id)
                ->with('error', 'Only draft sales invoices can be edited.');
        }

        $accounts = DB::table('accounts')->where('is_postable', 1)->orderBy('code')->get();
        $customers = DB::table('business_partners')->where('partner_type', 'customer')->orderBy('name')->get();
        $vatTaxCodes = DB::table('tax_codes')->where('type', 'ppn_output')->whereIn('rate', [11, 12])->orderBy('rate')->get(['id', 'code', 'rate']);
        $entities = $this->companyEntityService->getActiveEntities();
        $defaultEntity = $this->companyEntityService->getDefaultEntity();

        return view('sales_invoices.edit', compact('invoice', 'accounts', 'customers', 'vatTaxCodes', 'entities', 'defaultEntity'));
    }

    public function update(Request $request, int $id)
    {
        $invoice = SalesInvoice::findOrFail($id);

        if ($invoice->status !== 'draft') {
            return redirect()->route('sales-invoices.show', $id)
                ->with('error', 'Only draft sales invoices can be edited.');
        }

        $data = $request->validate([
            'date' => ['required', 'date'],
            'business_partner_id' => ['required', 'integer', 'exists:business_partners,id'],
            'business_partner_project_id' => ['nullable', 'integer', 'exists:business_partner_projects,id'],
            'company_entity_id' => ['required', 'integer', 'exists:company_entities,id'],
            'description' => ['nullable', 'string', 'max:255'],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.account_id' => ['required', 'integer', 'exists:accounts,id'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.qty' => ['required', 'numeric', 'min:0.01'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.tax_code_id' => ['nullable', 'integer', 'exists:tax_codes,id'],
            'lines.*.wtax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'lines.*.discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.project_id' => ['nullable', 'integer'],
            'lines.*.dept_id' => ['nullable', 'integer'],
            'lines.*.delivery_order_line_id' => ['nullable', 'integer', 'exists:delivery_order_lines,id'],
        ]);

        $invoice->load('deliveryOrders');
        $entity = $this->companyEntityService->resolveFromModel(
            $request->input('company_entity_id'),
            $invoice->deliveryOrders->first() ?? $invoice->salesOrder ?? null
        );

        return DB::transaction(function () use ($data, $request, $invoice, $entity) {
            $invoice->update([
                'date' => $data['date'],
                'business_partner_id' => $data['business_partner_id'],
                'business_partner_project_id' => $data['business_partner_project_id'] ?? null,
                'company_entity_id' => $entity->id,
                'description' => $data['description'] ?? null,
                'reference_no' => $data['reference_no'] ?? null,
                'is_opening_balance' => $request->boolean('is_opening_balance', false),
            ]);

            $invoice->lines()->delete();

            $total = 0;
            foreach ($data['lines'] as $l) {
                [$dppDisc, $lineDiscPct] = SalesOrderLine::resolveLineDppDiscount(
                    (float) $l['qty'],
                    (float) $l['unit_price'],
                    isset($l['discount_percentage']) ? (float) $l['discount_percentage'] : null,
                    isset($l['discount_amount']) ? (float) $l['discount_amount'] : null
                );
                $amount = $this->resolveSalesInvoiceLineAmount($l);
                $total += $amount;
                $resolved = $this->resolveLineDataFromDeliveryOrder($l);
                SalesInvoiceLine::create([
                    'invoice_id' => $invoice->id,
                    'delivery_order_line_id' => $l['delivery_order_line_id'] ?? null,
                    'inventory_item_id' => $resolved['inventory_item_id'],
                    'part_number_id' => $resolved['part_number_id'],
                    'item_code' => $resolved['item_code'],
                    'item_name' => $resolved['item_name'],
                    'account_id' => $l['account_id'],
                    'description' => $l['description'] ?? null,
                    'qty' => (float) $l['qty'],
                    'unit_price' => (float) $l['unit_price'],
                    'amount' => $amount,
                    'discount_amount' => $dppDisc,
                    'discount_percentage' => $lineDiscPct,
                    'net_amount' => $amount,
                    'tax_code_id' => $l['tax_code_id'] ?? null,
                    'wtax_rate' => $l['wtax_rate'] ?? 0,
                    'project_id' => $l['project_id'] ?? null,
                    'dept_id' => $l['dept_id'] ?? null,
                ]);
            }

            [$headerDisc, $headerPct] = SalesOrder::resolveHeaderDiscountAgainstLineTotal(
                $total,
                isset($data['discount_percentage']) ? (float) $data['discount_percentage'] : null,
                isset($data['discount_amount']) ? (float) $data['discount_amount'] : null
            );
            $netTotal = round($total - $headerDisc, 2);

            $termsDays = (int) ($request->input('terms_days') ?? 0);
            $dueDate = $termsDays > 0 ? date('Y-m-d', strtotime($data['date'].' +'.$termsDays.' days')) : null;
            $invoice->update([
                'total_amount' => $netTotal,
                'discount_amount' => $headerDisc,
                'discount_percentage' => $headerPct,
                'terms_days' => $termsDays ?: null,
                'due_date' => $dueDate,
            ]);

            return redirect()->route('sales-invoices.show', $invoice->id)
                ->with('success', 'Sales invoice updated.');
        });
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'date' => ['required', 'date'],
            'business_partner_id' => ['required', 'integer', 'exists:business_partners,id'],
            'business_partner_project_id' => ['nullable', 'integer', 'exists:business_partner_projects,id'],
            'company_entity_id' => ['required', 'integer', 'exists:company_entities,id'],
            'delivery_order_id' => ['nullable', 'integer', 'exists:delivery_orders,id'],
            'delivery_order_ids' => ['nullable', 'array'],
            'delivery_order_ids.*' => ['integer', 'exists:delivery_orders,id'],
            'is_opening_balance' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string', 'max:255'],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.account_id' => ['required', 'integer', 'exists:accounts,id'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.qty' => ['required', 'numeric', 'min:0.01'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.tax_code_id' => ['nullable', 'integer', 'exists:tax_codes,id'],
            'lines.*.wtax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'lines.*.discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'lines.*.project_id' => ['nullable', 'integer'],
            'lines.*.dept_id' => ['nullable', 'integer'],
            'lines.*.delivery_order_line_id' => ['nullable', 'integer', 'exists:delivery_order_lines,id'],
            'lines.*.inventory_item_id' => ['nullable', 'integer', 'exists:inventory_items,id'],
            'is_direct_sale' => ['nullable', 'boolean'],
            'payment_method' => ['nullable', 'string', 'in:credit,cash'],
            'cash_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
        ]);

        $isDirectSale = $request->boolean('is_direct_sale', false);
        if ($isDirectSale) {
            $directSaleError = $this->validateDirectSaleRequest($request, $data);
            if ($directSaleError !== null) {
                return redirect()->route('sales-invoices.create', $request->boolean('direct') ? ['direct' => 1] : [])
                    ->withInput()
                    ->with('error', $directSaleError);
            }
        }

        $deliveryOrderIds = array_filter(array_map('intval', $data['delivery_order_ids'] ?? []));
        if (empty($deliveryOrderIds) && $request->filled('delivery_order_id')) {
            $deliveryOrderIds = [(int) $request->input('delivery_order_id')];
        }
        $salesOrder = $request->input('sales_order_id')
            ? SalesOrder::select('id', 'company_entity_id')->find($request->input('sales_order_id'))
            : null;
        $deliveryOrders = ! empty($deliveryOrderIds)
            ? DeliveryOrder::with(['lines.inventoryItem'])->whereIn('id', $deliveryOrderIds)->get()
            : collect();

        $doCustomerId = null;
        if ($deliveryOrders->isNotEmpty()) {
            $uniqueCustomerIds = $deliveryOrders->pluck('business_partner_id')->unique()->filter();
            if ($uniqueCustomerIds->count() > 1) {
                return redirect()->route('sales-invoices.create')
                    ->withInput()
                    ->with('error', 'All selected delivery orders must have the same customer.');
            }
            $doCustomerId = $deliveryOrders->first()->business_partner_id;
        }

        if ($deliveryOrders->isNotEmpty()) {
            $alreadyInvoiced = DB::table('delivery_order_sales_invoice')
                ->whereIn('delivery_order_id', $deliveryOrderIds)
                ->exists();
            if ($alreadyInvoiced) {
                $existing = DB::table('delivery_order_sales_invoice')
                    ->whereIn('delivery_order_id', $deliveryOrderIds)
                    ->first();
                $existingSi = SalesInvoice::find($existing->sales_invoice_id);

                return redirect()->route('sales-invoices.create')
                    ->withInput()
                    ->with('error', 'A Sales Invoice (#'.($existingSi?->invoice_no ?? $existing->sales_invoice_id).') already exists for one or more of these Delivery Orders.');
            }
        }

        $salesQuotation = $request->input('sales_quotation_id')
            ? SalesQuotation::select('id', 'company_entity_id')->find($request->input('sales_quotation_id'))
            : null;
        $entity = $this->companyEntityService->resolveFromModel(
            $request->input('company_entity_id'),
            $deliveryOrders->first() ?? $salesOrder ?? $salesQuotation
        );

        return DB::transaction(function () use ($data, $request, $salesOrder, $deliveryOrders, $salesQuotation, $entity, $isDirectSale, $doCustomerId) {
            $baseCurrencyId = (int) (DB::table('currencies')->where('code', 'IDR')->value('id')
                ?: DB::table('currencies')->where('is_base_currency', 1)->value('id'));
            if ($baseCurrencyId < 1) {
                throw new \RuntimeException('No base currency (IDR) found. Run CurrencySeeder.');
            }

            $invoice = SalesInvoice::create([
                'invoice_no' => null,
                'date' => $data['date'],
                'business_partner_id' => $doCustomerId ?? $data['business_partner_id'],
                'business_partner_project_id' => $data['business_partner_project_id'] ?? $deliveryOrders->first()?->business_partner_project_id,
                'sales_order_id' => $request->input('sales_order_id'),
                'is_opening_balance' => $request->boolean('is_opening_balance', false),
                'is_direct_sale' => $isDirectSale,
                'payment_method' => $isDirectSale ? ($request->input('payment_method', 'credit')) : null,
                'cash_account_id' => $isDirectSale && $request->input('payment_method') === 'cash'
                    ? (int) $request->input('cash_account_id')
                    : null,
                'description' => $data['description'] ?? null,
                'reference_no' => $data['reference_no'] ?? null,
                'status' => 'draft',
                'total_amount' => 0,
                'discount_amount' => 0,
                'discount_percentage' => 0,
                'company_entity_id' => $entity->id,
                'currency_id' => $baseCurrencyId,
                'exchange_rate' => 1.0,
                'created_by' => Auth::id(),
            ]);

            if ($deliveryOrders->isNotEmpty()) {
                $invoice->deliveryOrders()->attach($deliveryOrders->pluck('id')->all());
                foreach ($deliveryOrders as $do) {
                    $this->documentRelationshipService->createBaseRelationship(
                        $do,
                        $invoice,
                        'Sales Invoice created from Delivery Order'
                    );
                    $this->documentRelationshipService->createTargetRelationship(
                        $do,
                        $invoice,
                        'Sales Invoice created from Delivery Order'
                    );
                }
            }

            if ($salesQuotation && $salesQuotation->quotation_no) {
                $quotationRef = 'From Quotation: '.$salesQuotation->quotation_no;
                $currentDesc = $data['description'] ?? '';
                if ($currentDesc && strpos($currentDesc, $quotationRef) === false) {
                    $invoice->update(['description' => $currentDesc.' ('.$quotationRef.')']);
                } elseif (! $currentDesc) {
                    $invoice->update(['description' => $quotationRef]);
                }
            }

            $invoiceNo = $this->documentNumberingService->generateNumber('sales_invoice', $data['date'], [
                'company_entity_id' => $entity->id,
            ]);
            $invoice->update(['invoice_no' => $invoiceNo]);

            $total = 0;
            foreach ($data['lines'] as $idx => $l) {
                if ($isDirectSale) {
                    $l = $this->resolveDirectSaleLineData($l);
                }

                [$dppDisc, $lineDiscPct] = SalesOrderLine::resolveLineDppDiscount(
                    (float) $l['qty'],
                    (float) $l['unit_price'],
                    isset($l['discount_percentage']) ? (float) $l['discount_percentage'] : null,
                    isset($l['discount_amount']) ? (float) $l['discount_amount'] : null
                );
                $amount = $this->resolveSalesInvoiceLineAmount($l);
                $total += $amount;
                $resolved = $this->resolveLineDataFromDeliveryOrder($l, $idx, $deliveryOrders);
                SalesInvoiceLine::create([
                    'invoice_id' => $invoice->id,
                    'delivery_order_line_id' => $resolved['delivery_order_line_id'] ?? $l['delivery_order_line_id'] ?? null,
                    'inventory_item_id' => $resolved['inventory_item_id'],
                    'part_number_id' => $resolved['part_number_id'],
                    'item_code' => $resolved['item_code'],
                    'item_name' => $resolved['item_name'],
                    'account_id' => $l['account_id'],
                    'description' => $l['description'] ?? null,
                    'qty' => (float) $l['qty'],
                    'unit_price' => (float) $l['unit_price'],
                    'amount' => $amount,
                    'discount_amount' => $dppDisc,
                    'discount_percentage' => $lineDiscPct,
                    'net_amount' => $amount,
                    'tax_code_id' => $l['tax_code_id'] ?? null,
                    'wtax_rate' => $l['wtax_rate'] ?? 0,
                    'project_id' => $l['project_id'] ?? null,
                    'dept_id' => $l['dept_id'] ?? null,
                ]);
            }

            [$headerDisc, $headerPct] = SalesOrder::resolveHeaderDiscountAgainstLineTotal(
                $total,
                isset($data['discount_percentage']) ? (float) $data['discount_percentage'] : null,
                isset($data['discount_amount']) ? (float) $data['discount_amount'] : null
            );
            $netTotal = round($total - $headerDisc, 2);

            $manualTerms = $request->input('terms_source') === 'manual' || $request->boolean('terms_override');
            $termsDays = (int) ($request->input('terms_days') ?? 0);
            if ($deliveryOrders->isNotEmpty() && ! $manualTerms) {
                $customer = BusinessPartner::find($doCustomerId);
                $termsDays = $customer ? $customer->getPaymentTermsDays() : $termsDays;
            }
            if ($manualTerms && $request->filled('due_date')) {
                $dueDate = $request->input('due_date');
            } else {
                $dueDate = $termsDays > 0 ? date('Y-m-d', strtotime($data['date'].' +'.$termsDays.' days')) : null;
            }
            $invoice->update([
                'total_amount' => $netTotal,
                'discount_amount' => $headerDisc,
                'discount_percentage' => $headerPct,
                'terms_days' => $termsDays ?: null,
                'due_date' => $dueDate,
            ]);

            if ($salesOrder) {
                app(SalesWorkflowAuditService::class)->logSalesInvoiceCreation($salesOrder, $invoice->id);
            }

            foreach ($deliveryOrders as $do) {
                try {
                    $this->documentClosureService->closeDeliveryOrder($do->id, $invoice->id, Auth::id());
                } catch (\Exception $closureException) {
                    Log::warning('Failed to close Delivery Order after SI creation', [
                        'do_id' => $do->id,
                        'si_id' => $invoice->id,
                        'error' => $closureException->getMessage(),
                    ]);
                }
            }

            return redirect()->route('sales-invoices.show', $invoice->id)->with('success', 'Invoice created');
        });
    }

    protected function documentDeletionType(): string
    {
        return DocumentType::SALES_INVOICE;
    }

    public function destroy(int $id)
    {
        return $this->destroyDocument($id);
    }

    public function show(int $id)
    {
        $invoice = SalesInvoice::with([
            'businessPartner.primaryAddress',
            'businessPartner.addresses',
            'businessPartnerProject',
            'companyEntity',
            'salesOrder',
            'deliveryOrders',
            'creditMemo',
            'lines.account',
            'lines.taxCode',
            'lines.inventoryItem',
            'lines.partNumber',
            'lines.deliveryOrderLine.inventoryItem',
            'lines.deliveryOrderLine.partNumber',
        ])->findOrFail($id);

        $hasCreditMemo = (bool) optional($invoice->creditMemo)->id;
        /** @var User|null $user */
        $user = Auth::user();
        $canCreateCreditMemo = $user instanceof User
            && $user->can('ar.credit-memos.create')
            && $invoice->status === 'posted'
            && ! $invoice->is_opening_balance
            && ! DB::table('sales_receipt_allocations')->where('invoice_id', $invoice->id)->exists()
            && ! $hasCreditMemo;

        $invoiceFooter = SalesInvoicePostingMath::invoiceFooterTotals($invoice);
        $totalAllocated = (float) DB::table('sales_receipt_allocations')
            ->where('invoice_id', $invoice->id)
            ->sum('amount');
        $remainingBalance = max(0, (float) $invoiceFooter['amount_due'] - $totalAllocated);
        $canCreateReceipt = $user instanceof User
            && $user->can('ar.receipts.create')
            && $invoice->status === 'posted'
            && ! $invoice->is_opening_balance
            && ! ($invoice->is_direct_sale && $invoice->payment_method === 'cash')
            && $remainingBalance > 0.01;

        return view('sales_invoices.show', compact(
            'invoice',
            'canCreateCreditMemo',
            'hasCreditMemo',
            'invoiceFooter',
            'totalAllocated',
            'remainingBalance',
            'canCreateReceipt'
        ));
    }

    public function print(Request $request, int $id)
    {
        $invoice = SalesInvoice::with([
            'lines.account',
            'lines.taxCode',
            'lines.inventoryItem',
            'lines.partNumber',
            'lines.deliveryOrderLine.partNumber',
            'businessPartner.primaryAddress',
            'businessPartner.addresses',
            'businessPartnerProject',
            'companyEntity',
            'deliveryOrders',
        ])->findOrFail($id);

        $layout = $request->get('layout', 'standard');

        $viewMap = [
            'standard' => 'sales_invoices.print',
            'dotmatrix' => 'sales_invoices.print_dotmatrix',
            'pt_csj' => 'sales_invoices.print_pt_csj',
            'pt_csj_dotmatrix' => 'sales_invoices.print_dotmatrix_pt_csj',
            'cv_saranghae' => 'sales_invoices.print_cv_saranghae',
            'cv_saranghae_dotmatrix' => 'sales_invoices.print_dotmatrix_cv_saranghae',
        ];
        $view = $viewMap[$layout] ?? $viewMap['standard'];

        $entity = null;
        if (in_array($layout, ['pt_csj', 'pt_csj_dotmatrix'])) {
            $entity = CompanyEntity::where('name', 'PT Cahaya Sarange Jaya')->first();
        } elseif (in_array($layout, ['cv_saranghae', 'cv_saranghae_dotmatrix'])) {
            $entity = CompanyEntity::where('name', 'CV Cahaya Saranghae')->first();
        }

        $invoiceFooter = SalesInvoicePostingMath::invoiceFooterTotals($invoice);
        $showItemCode = $request->boolean('show_item_code', true);

        return view($view, compact('invoice', 'entity', 'invoiceFooter', 'showItemCode'));
    }

    public function pdf(int $id)
    {
        $invoice = SalesInvoice::with(['lines', 'lines.account', 'lines.taxCode', 'lines.inventoryItem', 'businessPartner', 'businessPartner.primaryAddress', 'businessPartner.addresses', 'businessPartnerProject', 'companyEntity', 'deliveryOrders'])->findOrFail($id);
        $invoiceFooter = SalesInvoicePostingMath::invoiceFooterTotals($invoice);
        $pdf = app(\App\Services\PdfService::class)->renderViewToString('sales_invoices.print', [
            'invoice' => $invoice,
            'invoiceFooter' => $invoiceFooter,
            'showItemCode' => true,
        ]);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="invoice-'.$id.'.pdf"',
        ]);
    }

    public function queuePdf(int $id)
    {
        $invoice = SalesInvoice::with(['lines', 'lines.account', 'lines.taxCode', 'lines.inventoryItem', 'businessPartner', 'businessPartner.primaryAddress', 'businessPartner.addresses', 'businessPartnerProject', 'companyEntity', 'deliveryOrders'])->findOrFail($id);
        $invoiceFooter = SalesInvoicePostingMath::invoiceFooterTotals($invoice);
        $path = 'public/pdfs/invoice-'.$invoice->id.'.pdf';
        \App\Jobs\GeneratePdfJob::dispatch('sales_invoices.print', [
            'invoice' => $invoice,
            'invoiceFooter' => $invoiceFooter,
            'showItemCode' => true,
        ], $path);
        $url = \Illuminate\Support\Facades\Storage::url($path);

        return back()->with('success', 'PDF generation started')->with('pdf_url', $url);
    }

    public function post(int $id)
    {
        $invoiceForDate = SalesInvoice::findOrFail($id);
        $docDate = $invoiceForDate->date->toDateString();

        try {
            $outcome = DB::transaction(function () use ($id) {
                $invoice = SalesInvoice::with('lines.inventoryItem')
                    ->whereKey($id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($invoice->status === 'posted') {
                    return 'already_posted';
                }

                $effectiveTotal = round((float) $invoice->total_amount, 2);
                if ($effectiveTotal <= 0) {
                    return 'zero_total';
                }

                if ($invoice->is_direct_sale) {
                    $this->directSalesPostingService->post($invoice);
                } else {
                    $draft = $this->salesInvoiceJournalBuilder->build($invoice);
                    $this->posting->postJournal([
                        'date' => $draft->date ?? $invoice->date->toDateString(),
                        'description' => $draft->description,
                        'source_type' => 'sales_invoice',
                        'source_id' => $invoice->id,
                        'lines' => $draft->lines,
                    ]);
                }

                $invoice->update(['status' => 'posted', 'posted_at' => now()]);

                app(\App\Services\TaxService::class)->syncPostedSalesInvoice($invoice->fresh(['lines', 'businessPartner']));

                return 'posted';
            });

            if ($outcome === 'already_posted') {
                return back()->with('success', 'Already posted');
            }

            if ($outcome === 'zero_total') {
                return back()->with('error', PostingErrorPresenter::zeroTotalInvoiceMessage());
            }

            return back()->with('success', 'Invoice posted');
        } catch (\Throwable $e) {
            Log::error('Failed to post Sales Invoice', [
                'invoice_id' => $id,
                'error' => $e->getMessage(),
            ]);

            return back()->with('error', PostingErrorPresenter::present($e, $docDate));
        }
    }

    private function validateDirectSaleRequest(Request $request, array $data): ?string
    {
        if ($request->filled('sales_order_id')) {
            return 'Direct sales cannot be linked to a sales order.';
        }

        $deliveryOrderIds = array_filter(array_map('intval', $data['delivery_order_ids'] ?? []));
        if (empty($deliveryOrderIds) && $request->filled('delivery_order_id')) {
            $deliveryOrderIds = [(int) $request->input('delivery_order_id')];
        }
        if ($deliveryOrderIds !== []) {
            return 'Direct sales cannot be linked to delivery orders.';
        }

        $paymentMethod = $request->input('payment_method', 'credit');
        if (! in_array($paymentMethod, ['credit', 'cash'], true)) {
            return 'Direct sale payment method must be credit or cash.';
        }

        if ($paymentMethod === 'cash' && ! $request->filled('cash_account_id')) {
            return 'Cash/Bank account is required for direct cash sales.';
        }

        foreach ($data['lines'] as $index => $line) {
            if (empty($line['inventory_item_id'])) {
                return 'Each direct sale line must have an inventory item (line '.($index + 1).').';
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $lineData
     * @return array<string, mixed>
     */
    private function resolveDirectSaleLineData(array $lineData): array
    {
        $item = InventoryItem::query()->find($lineData['inventory_item_id'] ?? null);
        if (! $item) {
            return $lineData;
        }

        $lineData['item_code'] = $lineData['item_code'] ?? $item->code;
        $lineData['item_name'] = $lineData['item_name'] ?? $item->name;
        $lineData['description'] = $lineData['description'] ?? $item->name;

        $salesAccount = $item->getAccountByType('sales');
        if ($salesAccount) {
            $lineData['account_id'] = $salesAccount->id;
        }

        return $lineData;
    }

    public function data(Request $request)
    {
        $q = $this->buildSalesInvoiceListQuery();
        $this->applySalesInvoiceListFilters($q, $request);

        $totalsRow = DB::query()->fromSub($q->clone(), 'inv')
            ->selectRaw('COALESCE(SUM(inv.total_amount), 0) as sum_total_amount')
            ->first();

        return DataTables::of($q)
            ->with('sum_total_amount', (float) $totalsRow->sum_total_amount)
            ->editColumn('total_amount', function ($row) {
                return number_format((float) $row->total_amount, 2);
            })
            ->editColumn('status', function ($row) {
                return strtoupper($row->status);
            })
            ->addColumn('customer', function ($row) {
                return $row->customer_name ?: ('#'.$row->business_partner_id);
            })
            ->addColumn('reference_no', function ($row) {
                return $row->reference_no ?? '—';
            })
            ->addColumn('actions', function ($row) {
                $url = route('sales-invoices.show', $row->id);

                return '<a href="'.$url.'" class="btn btn-xs btn-info">View</a>';
            })
            ->rawColumns(['actions'])
            ->toJson();
    }

    public function export(Request $request)
    {
        $openState = $request->filled('open_state')
            ? DocumentOpenState::stateFromInput($request->input('open_state'))
            : 'all';

        $q = $this->buildSalesInvoiceListQuery();
        $this->applySalesInvoiceListFilters($q, $request, $openState);

        $totalsRow = DB::query()->fromSub($q->clone(), 'inv')
            ->selectRaw('COALESCE(SUM(inv.total_amount), 0) as sum_total_amount')
            ->first();

        $rows = $q->clone()->orderByDesc('si.date')->orderByDesc('si.id')->get();

        $sheet = [
            ['Date', 'SI No', 'Customer', 'Customer Ref No', 'Total', 'Status'],
        ];

        foreach ($rows as $row) {
            $sheet[] = [
                $this->formatSalesInvoiceListDate($row->date),
                $row->invoice_no,
                $row->customer_name ?: ('#'.$row->business_partner_id),
                $row->reference_no ?? '',
                round((float) $row->total_amount, 2),
                strtoupper((string) $row->status),
            ];
        }

        $sheet[] = [];
        $sheet[] = [
            '',
            '',
            '',
            'Totals (filtered)',
            round((float) $totalsRow->sum_total_amount, 2),
            '',
        ];

        $filename = 'sales-invoices-'.now()->format('Y-m-d_His').'.xlsx';

        return Excel::download(new SalesInvoiceListExport($sheet), $filename);
    }

    private function buildSalesInvoiceListQuery(): Builder
    {
        return DB::table('sales_invoices as si')
            ->leftJoin('business_partners as c', 'c.id', '=', 'si.business_partner_id')
            ->select(
                'si.id',
                'si.date',
                'si.invoice_no',
                'si.reference_no',
                'si.business_partner_id',
                'c.name as customer_name',
                'si.total_amount',
                'si.status'
            );
    }

    private function formatSalesInvoiceListDate(mixed $date): string
    {
        if ($date === null || $date === '') {
            return '';
        }

        return Carbon::parse($date)->format('d-M-Y');
    }

    private function applySalesInvoiceListFilters(Builder $query, Request $request, ?string $stateOverride = null): void
    {
        if ($request->filled('status')) {
            $query->where('si.status', $request->input('status'));
        }
        if ($request->filled('from')) {
            $query->whereDate('si.date', '>=', $request->input('from'));
        }
        if ($request->filled('to')) {
            $query->whereDate('si.date', '<=', $request->input('to'));
        }
        if ($request->filled('q')) {
            $kw = $request->input('q');
            $query->where(function ($w) use ($kw) {
                $w->where('si.invoice_no', 'like', '%'.$kw.'%')
                    ->orWhere('si.reference_no', 'like', '%'.$kw.'%')
                    ->orWhere('si.description', 'like', '%'.$kw.'%')
                    ->orWhere('c.name', 'like', '%'.$kw.'%');
            });
        }
        if ($request->filled('company_entity_id')) {
            $query->where('si.company_entity_id', (int) $request->company_entity_id);
        }

        $state = $stateOverride ?? DocumentOpenState::stateFromInput($request->input('open_state'));

        DocumentOpenState::applyToQuery(
            $query,
            'sales_invoice',
            'si',
            $state
        );
    }
}
