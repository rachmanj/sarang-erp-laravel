<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HandlesDocumentDeletion;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderLine;
use App\Models\Master\Customer;
use App\Models\SalesOrder;
use App\Services\CompanyEntityService;
use App\Services\DeliveryService;
use App\Services\DocumentClosureService;
use App\Services\DocumentNumberingService;
use App\Services\Documents\DocumentType;
use App\Services\SalesWorkflowAuditService;
use App\Support\PostingErrorPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class DeliveryOrderController extends Controller
{
    use HandlesDocumentDeletion;

    protected $deliveryService;

    protected $documentClosureService;

    protected $documentNumberingService;

    protected $companyEntityService;

    public function __construct(
        DeliveryService $deliveryService,
        DocumentClosureService $documentClosureService,
        DocumentNumberingService $documentNumberingService,
        CompanyEntityService $companyEntityService
    ) {
        $this->deliveryService = $deliveryService;
        $this->documentClosureService = $documentClosureService;
        $this->documentNumberingService = $documentNumberingService;
        $this->companyEntityService = $companyEntityService;
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = DeliveryOrder::with(['customer', 'salesOrder', 'createdBy'])
            ->orderBy('created_at', 'desc');

        // Filter by status
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Filter by customer
        if ($request->filled('business_partner_id')) {
            $query->where('business_partner_id', $request->business_partner_id);
        }

        // Filter by date range
        if ($request->filled('date_from')) {
            $query->where('planned_delivery_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('planned_delivery_date', '<=', $request->date_to);
        }

        $deliveryOrders = $query->paginate(20);
        $customers = \App\Models\BusinessPartner::where('partner_type', 'customer')->orderBy('name')->get();
        $ptCahaya = \App\Models\CompanyEntity::where('code', '71')->first();
        $cvCahaya = \App\Models\CompanyEntity::where('code', '72')->first();

        return view('delivery_orders.index', compact('deliveryOrders', 'customers', 'ptCahaya', 'cvCahaya'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        $salesOrderId = $request->get('sales_order_id');
        $salesOrder = null;

        if ($salesOrderId) {
            $salesOrder = SalesOrder::with(['customer', 'lines.inventoryItem'])->findOrFail($salesOrderId);

            if (! $this->deliveryService->canCreateDeliveryOrder($salesOrder)) {
                return redirect()->route('delivery-orders.index')
                    ->with('error', 'Sales Order cannot be converted to Delivery Order');
            }
        }

        $remainingLines = $salesOrder ? $this->deliveryService->getRemainingLinesForSalesOrder($salesOrder->id) : [];

        $salesOrders = SalesOrder::with(['customer', 'businessPartner'])
            ->where('approval_status', 'approved')
            ->whereIn('status', ['confirmed', 'processing'])
            ->where('order_type', 'item')
            ->orderBy('created_at', 'desc')
            ->get();

        $customers = \App\Models\BusinessPartner::with(['addresses', 'contacts'])
            ->where('partner_type', 'customer')
            ->orderBy('name')
            ->get();
        $warehouses = DB::table('warehouses')->where('is_active', 1)->where('name', 'not like', '%Transit%')->orderBy('name')->get();
        $entities = $this->companyEntityService->getActiveEntities();
        $defaultEntity = $salesOrder ? $this->companyEntityService->getEntity($salesOrder->company_entity_id) : $this->companyEntityService->getDefaultEntity();

        return view('delivery_orders.create', compact('salesOrders', 'salesOrder', 'customers', 'warehouses', 'entities', 'defaultEntity', 'remainingLines'));
    }

    public function getDocumentNumber(Request $request)
    {
        $entityId = $request->input('company_entity_id');
        $date = $request->input('date', now()->toDateString());

        try {
            if (! $entityId) {
                return response()->json(['error' => 'Company entity is required'], 400);
            }

            $documentNumber = $this->documentNumberingService->previewNumber('delivery_order', $date, [
                'company_entity_id' => $entityId,
            ]);

            return response()->json(['document_number' => $documentNumber]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Error generating document number: '.$e->getMessage()], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        Log::info('Delivery Order Store - Request Data:', $request->all());

        $data = $request->validate([
            'sales_order_id' => ['required', 'integer', 'exists:sales_orders,id'],
            'business_partner_id' => ['required', 'integer', 'exists:business_partners,id'],
            'business_partner_address_id' => [
                'nullable',
                'integer',
                Rule::exists('business_partner_addresses', 'id')->where(
                    fn ($query) => $query->where('business_partner_id', $request->input('business_partner_id'))
                ),
            ],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'delivery_address' => ['required', 'string', 'max:500'],
            'delivery_contact_person' => ['nullable', 'string', 'max:100'],
            'delivery_phone' => ['nullable', 'string', 'max:20'],
            'planned_delivery_date' => ['required', 'date'],
            'delivery_method' => ['required', 'in:pickup,courier,own_fleet,customer_pickup'],
            'delivery_instructions' => ['nullable', 'string', 'max:1000'],
            'logistics_cost' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['nullable', 'array'],
            'lines.*.sales_order_line_id' => ['required_with:lines', 'integer', 'exists:sales_order_lines,id'],
            'lines.*.qty' => ['required_with:lines', 'numeric', 'min:0.01'],
        ]);

        $lines = $data['lines'] ?? [];
        $validLines = array_values(array_filter($lines, fn ($l) => ((float) ($l['qty'] ?? 0)) > 0));
        $data['lines'] = $validLines;

        try {
            Log::info('Calling DeliveryService::createDeliveryOrderFromSalesOrder', [
                'sales_order_id' => $data['sales_order_id'],
                'data' => $data,
            ]);

            $deliveryOrder = $this->deliveryService->createDeliveryOrderFromSalesOrder(
                $data['sales_order_id'],
                $data
            );

            Log::info('Delivery Order created successfully', ['delivery_order_id' => $deliveryOrder->id]);

            try {
                $so = SalesOrder::find($data['sales_order_id']);
                if ($so) {
                    app(SalesWorkflowAuditService::class)->logDeliveryOrderCreation($so, $deliveryOrder->id);
                }
            } catch (\Exception $auditException) {
                Log::warning('Failed to log Delivery Order creation in Sales Order audit', [
                    'so_id' => $data['sales_order_id'],
                    'do_id' => $deliveryOrder->id,
                    'error' => $auditException->getMessage(),
                ]);
            }

            try {
                $this->documentClosureService->closeSalesOrder($data['sales_order_id'], $deliveryOrder->id, Auth::id());
            } catch (\Exception $closureException) {
                Log::warning('Failed to close Sales Order after Delivery Order creation', [
                    'so_id' => $data['sales_order_id'],
                    'do_id' => $deliveryOrder->id,
                    'error' => $closureException->getMessage(),
                ]);
            }

            return redirect()->route('delivery-orders.show', ['deliveryOrder' => $deliveryOrder->id])
                ->with('success', 'Delivery Order created successfully')
                ->setStatusCode(303);
        } catch (\Exception $e) {
            return redirect()->back()
                ->withInput()
                ->with('error', $e->getMessage());
        }
    }

    /**
     * Create Sales Invoice from Delivery Order
     */
    public function createInvoice(DeliveryOrder $deliveryOrder)
    {
        if (! in_array($deliveryOrder->status, ['delivered', 'completed'])) {
            return redirect()->back()->with('error', 'Only delivered or completed delivery orders can be converted to Sales Invoice');
        }
        if (($deliveryOrder->closure_status ?? 'open') === 'closed'
            || ! app(\App\Services\Accounting\DeliveryOrderInvoicingService::class)->hasRemaining($deliveryOrder)) {
            $existingSi = DB::table('delivery_order_sales_invoice')
                ->where('delivery_order_id', $deliveryOrder->id)
                ->orderByDesc('sales_invoice_id')
                ->first();
            if ($existingSi) {
                return redirect()->route('sales-invoices.show', $existingSi->sales_invoice_id)
                    ->with('info', 'This delivery order has already been fully invoiced.');
            }

            return redirect()->back()->with('error', 'This delivery order has already been fully invoiced.');
        }

        return redirect()->route('sales-invoices.create', ['delivery_order_id' => $deliveryOrder->id]);
    }

    public function show(DeliveryOrder $deliveryOrder)
    {
        $deliveryOrder->load([
            'customer',
            'businessPartnerAddress',
            'businessPartnerProject',
            'salesOrder',
            'warehouse',
            'lines.inventoryItem',
            'lines.account',
            'lines.taxCode',
            'lines.salesOrderLine',
            'tracking',
            'createdBy',
            'approvedBy',
        ]);
        $remainQtyByLine = $this->deliveryService->getRemainQtyByLineForDeliveryOrder($deliveryOrder);

        $hasApprovePermission = Auth::user()->can('sales-orders.approve');
        $stockBlockers = $this->deliveryService->getStockApprovalBlockers($deliveryOrder);
        $approveBlockers = [];

        if (! $hasApprovePermission) {
            $approveBlockers[] = 'You do not have permission to approve delivery orders. Contact your administrator to request the sales-orders.approve permission.';
        }

        $approveBlockers = array_merge($approveBlockers, $stockBlockers);
        $canApproveDeliveryOrder = $hasApprovePermission && empty($stockBlockers);

        return view('delivery_orders.show', compact(
            'deliveryOrder',
            'remainQtyByLine',
            'hasApprovePermission',
            'approveBlockers',
            'canApproveDeliveryOrder',
        ));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(DeliveryOrder $deliveryOrder)
    {
        if ($deliveryOrder->status !== 'draft') {
            return redirect()->route('delivery-orders.show', $deliveryOrder->id)
                ->with('error', 'Only draft delivery orders can be edited');
        }

        $deliveryOrder->load(['customer', 'salesOrder', 'warehouse', 'lines.inventoryItem', 'lines.account', 'lines.taxCode', 'lines.salesOrderLine']);
        $remainQtyByLine = $this->deliveryService->getRemainQtyByLineForDeliveryOrder($deliveryOrder);

        return view('delivery_orders.edit', compact('deliveryOrder', 'remainQtyByLine'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, DeliveryOrder $deliveryOrder)
    {
        if ($deliveryOrder->status !== 'draft') {
            return redirect()->route('delivery-orders.show', $deliveryOrder->id)
                ->with('error', 'Only draft delivery orders can be updated');
        }

        $data = $request->validate([
            'business_partner_address_id' => [
                'nullable',
                'integer',
                Rule::exists('business_partner_addresses', 'id')->where(
                    fn ($query) => $query->where('business_partner_id', $deliveryOrder->business_partner_id)
                ),
            ],
            'delivery_address' => ['required', 'string', 'max:500'],
            'delivery_contact_person' => ['nullable', 'string', 'max:100'],
            'delivery_phone' => ['nullable', 'string', 'max:20'],
            'planned_delivery_date' => ['required', 'date'],
            'delivery_method' => ['required', 'in:pickup,courier,own_fleet,customer_pickup'],
            'delivery_instructions' => ['nullable', 'string', 'max:1000'],
            'logistics_cost' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.id' => ['required', 'integer', 'exists:delivery_order_lines,id'],
            'lines.*.ordered_qty' => ['required', 'numeric', 'min:0'],
            'deleted_lines' => ['nullable', 'array'],
            'deleted_lines.*' => ['integer', 'exists:delivery_order_lines,id'],
        ]);

        $remainQtyByLine = $this->deliveryService->getRemainQtyByLineForDeliveryOrder($deliveryOrder);

        DB::transaction(function () use ($deliveryOrder, $data, $remainQtyByLine) {
            $deletedLineIds = $data['deleted_lines'] ?? [];
            foreach ($deletedLineIds as $lineId) {
                $line = DeliveryOrderLine::find($lineId);
                if ($line && $line->delivery_order_id === $deliveryOrder->id) {
                    $line->delete();
                }
            }
            $deliveryOrder->update([
                'business_partner_address_id' => $data['business_partner_address_id'] ?? null,
                'delivery_address' => $data['delivery_address'],
                'delivery_contact_person' => $data['delivery_contact_person'] ?? null,
                'delivery_phone' => $data['delivery_phone'] ?? null,
                'planned_delivery_date' => $data['planned_delivery_date'],
                'delivery_method' => $data['delivery_method'],
                'delivery_instructions' => $data['delivery_instructions'] ?? null,
                'logistics_cost' => $data['logistics_cost'] ?? 0,
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($data['lines'] as $lineData) {
                $line = DeliveryOrderLine::with('salesOrderLine')->findOrFail($lineData['id']);

                if ($line->delivery_order_id !== $deliveryOrder->id) {
                    throw new \Exception('Invalid line ID');
                }

                $orderedQty = (float) $lineData['ordered_qty'];
                $remainQty = $remainQtyByLine[$line->sales_order_line_id] ?? 0;
                if ($orderedQty > $remainQty) {
                    throw new \Exception("Delivery Qty cannot exceed Remain Qty ({$remainQty}) for item {$line->item_name}");
                }

                $unitPrice = $line->salesOrderLine ? (float) $line->salesOrderLine->unit_price : (float) $line->unit_price;
                $sol = $line->salesOrderLine;
                $amount = $sol
                    ? $sol->computeAmountForQuantity($orderedQty)
                    : $orderedQty * $unitPrice;

                $line->update([
                    'ordered_qty' => $orderedQty,
                    'unit_price' => $unitPrice,
                    'amount' => $amount,
                ]);
            }
        });

        return redirect()->route('delivery-orders.show', $deliveryOrder->id)
            ->with('success', 'Delivery Order updated successfully');
    }

    /**
     * Remove the specified resource from storage.
     */
    protected function documentDeletionType(): string
    {
        return DocumentType::DELIVERY_ORDER;
    }

    public function destroy(DeliveryOrder $deliveryOrder)
    {
        return $this->destroyDocument((int) $deliveryOrder->id);
    }

    /**
     * Approve delivery order
     */
    public function approve(Request $request, DeliveryOrder $deliveryOrder)
    {
        $data = $request->validate([
            'comments' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->deliveryService->approveDeliveryOrder(
                $deliveryOrder->id,
                Auth::id(),
                $data['comments'] ?? null
            );

            return redirect()->route('delivery-orders.show', $deliveryOrder->id)
                ->with('success', 'Delivery Order approved successfully');
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', $e->getMessage());
        }
    }

    /**
     * Reject delivery order
     */
    public function reject(Request $request, DeliveryOrder $deliveryOrder)
    {
        $data = $request->validate([
            'comments' => ['required', 'string', 'max:500'],
        ]);

        try {
            $this->deliveryService->rejectDeliveryOrder(
                $deliveryOrder->id,
                Auth::id(),
                $data['comments']
            );

            return redirect()->route('delivery-orders.show', $deliveryOrder->id)
                ->with('success', 'Delivery Order rejected successfully');
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', $e->getMessage());
        }
    }

    /**
     * Update picking status for a line
     */
    public function updatePicking(Request $request, DeliveryOrder $deliveryOrder)
    {
        $data = $request->validate([
            'line_id' => ['required', 'integer', 'exists:delivery_order_lines,id'],
            'picked_qty' => ['required', 'numeric', 'min:0'],
        ]);

        try {
            $this->deliveryService->updatePickingStatus(
                $data['line_id'],
                $data['picked_qty']
            );

            if ($request->ajax() || $request->wantsJson()) {
                $line = \App\Models\DeliveryOrderLine::find($data['line_id']);

                return response()->json([
                    'success' => true,
                    'message' => 'Picking status updated successfully',
                    'line' => [
                        'picked_qty' => (float) $line->picked_qty,
                        'status' => $line->status,
                    ],
                ]);
            }

            return redirect()->route('delivery-orders.show', $deliveryOrder->id)
                ->with('success', 'Picking status updated successfully');
        } catch (\Exception $e) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }

            return redirect()->back()
                ->withInput()
                ->with('error', $e->getMessage());
        }
    }

    /**
     * Update delivery status for a line
     */
    public function updateDelivery(Request $request, DeliveryOrder $deliveryOrder)
    {
        $data = $request->validate([
            'line_id' => ['required', 'integer', 'exists:delivery_order_lines,id'],
            'delivered_qty' => ['required', 'numeric', 'min:0'],
        ]);

        try {
            $this->deliveryService->updateDeliveryStatus(
                $data['line_id'],
                $data['delivered_qty']
            );

            if ($request->ajax() || $request->wantsJson()) {
                $line = \App\Models\DeliveryOrderLine::find($data['line_id']);

                return response()->json([
                    'success' => true,
                    'message' => 'Delivery status updated successfully',
                    'line' => [
                        'delivered_qty' => (float) $line->delivered_qty,
                        'status' => $line->status,
                    ],
                ]);
            }

            return redirect()->route('delivery-orders.show', $deliveryOrder->id)
                ->with('success', 'Delivery status updated successfully');
        } catch (\Exception $e) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }

            return redirect()->back()
                ->withInput()
                ->with('error', $e->getMessage());
        }
    }

    /**
     * Print delivery order
     */
    public function print(Request $request, DeliveryOrder $deliveryOrder)
    {
        $deliveryOrder->load([
            'customer.primaryContact',
            'businessPartnerProject',
            'salesOrder',
            'warehouse',
            'companyEntity',
            'lines.inventoryItem.baseUnit.unit',
            'lines.partNumber',
            'lines.salesOrderLine.orderUnit',
            'lines.account',
            'createdBy',
        ]);

        $layout = $request->get('layout', 'standard');
        $showItemCode = $request->boolean('show_item_code', true);
        $isCvEntity = $deliveryOrder->companyEntity?->name === 'CV Cahaya Saranghae';
        $forceCv = in_array($layout, ['cv_saranghae', 'cv_saranghae_dotmatrix']);
        $useCvTemplate = $isCvEntity || $forceCv;

        if ($useCvTemplate) {
            $entity = $deliveryOrder->companyEntity
                ?? \App\Models\CompanyEntity::where('name', 'CV Cahaya Saranghae')->first();
            $useDotMatrix = $layout === 'dotmatrix' || $layout === 'cv_saranghae_dotmatrix';
            $view = $useDotMatrix ? 'delivery_orders.print_dotmatrix_cv_saranghae' : 'delivery_orders.print_cv_saranghae';

            return view($view, compact('deliveryOrder', 'entity', 'showItemCode'));
        }

        $view = $layout === 'dotmatrix' ? 'delivery_orders.print_dotmatrix' : 'delivery_orders.print';

        return view($view, compact('deliveryOrder', 'showItemCode'));
    }

    /**
     * Mark delivery order as delivered (modal: date, time, delivered by)
     */
    public function markAsDelivered(Request $request, DeliveryOrder $deliveryOrder)
    {
        $data = $request->validate([
            'delivered_at' => ['required', 'date'],
            'delivered_by' => ['required', 'string', 'max:255'],
        ]);

        try {
            $this->deliveryService->markAsDelivered(
                $deliveryOrder->id,
                $data['delivered_at'],
                $data['delivered_by']
            );

            return redirect()->route('delivery-orders.show', $deliveryOrder->id)
                ->with('success', 'Delivery Order marked as delivered and revenue recognized successfully');
        } catch (\Throwable $e) {
            return redirect()->back()
                ->with('error', PostingErrorPresenter::present($e, $data['delivered_at']));
        }
    }

    public function reverse(Request $request, DeliveryOrder $deliveryOrder)
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->deliveryService->reverseDeliveryOrder(
                $deliveryOrder->id,
                $data['reason'] ?? null,
                Auth::id()
            );

            return redirect()->route('delivery-orders.show', $deliveryOrder->id)
                ->with('success', 'Delivery order reversed. Related journals were reversed and stock was restored where applicable.');
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', $e->getMessage());
        }
    }
}
