<?php

namespace Tests\Feature;

use App\Models\Accounting\SalesInvoice;
use App\Models\BusinessPartner;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderLine;
use App\Models\InventoryItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DocumentClosureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class StagedSalesInvoiceTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected int $revenueAccountId;

    protected int $entityId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        Permission::findOrCreate('ar.invoices.create');
        Permission::findOrCreate('sales-orders.create');
        $this->user = User::factory()->create();
        $this->user->givePermissionTo(['ar.invoices.create', 'sales-orders.create']);

        $this->revenueAccountId = (int) DB::table('accounts')->where('code', '4.1.1.01')->value('id');
        $this->entityId = (int) DB::table('company_entities')->where('code', '71')->value('id');
    }

    public function test_staged_sales_invoice_second_invoice_closes_delivery_order(): void
    {
        $partner = $this->createCustomer('STAGED-1');
        $do = $this->createDeliveredDeliveryOrderWithLines($partner->id, 10, 3.0);
        $lines = $do->lines->sortBy('id')->values();

        $firstEight = $lines->take(8);
        $lastTwo = $lines->slice(8);

        $si1 = $this->storeInvoice($partner->id, $do, $firstEight);
        $this->assertNotNull($si1);

        $this->assertSame('open', (string) $do->fresh()->closure_status);

        $si2 = $this->storeInvoice($partner->id, $do, $lastTwo);
        $this->assertNotNull($si2);

        $this->assertSame('closed', (string) $do->fresh()->closure_status);

        $this->assertSame(2, $si2->lines()->count());
        foreach ($si2->lines as $line) {
            $doLine = DeliveryOrderLine::query()->findOrFail($line->delivery_order_line_id);
            $this->assertEquals((float) $doLine->delivered_qty, (float) $line->qty);
        }

        $pivotCount = DB::table('delivery_order_sales_invoice')
            ->where('delivery_order_id', $do->id)
            ->count();
        $this->assertSame(2, $pivotCount);
    }

    public function test_can_close_delivery_order_only_after_all_lines_invoiced(): void
    {
        $partner = $this->createCustomer('STAGED-2');
        $do = $this->createDeliveredDeliveryOrderWithLines($partner->id, 10, 3.0);
        $lines = $do->lines->sortBy('id')->values();

        $si1 = $this->storeInvoice($partner->id, $do, $lines->take(8));

        $closure = app(DocumentClosureService::class);
        $this->assertFalse($closure->canCloseDeliveryOrder($do->id, $si1->id));

        $si2 = $this->storeInvoice($partner->id, $do, $lines->slice(8));

        $this->assertTrue($closure->canCloseDeliveryOrder($do->id, $si2->id));
    }

    public function test_fully_invoiced_delivery_order_is_rejected(): void
    {
        $partner = $this->createCustomer('STAGED-3');
        $do = $this->createDeliveredDeliveryOrderWithLines($partner->id, 10, 3.0);
        $lines = $do->lines->sortBy('id')->values();

        $si1 = $this->storeInvoice($partner->id, $do, $lines->take(8));
        $this->storeInvoice($partner->id, $do, $lines->slice(8));

        $countBefore = SalesInvoice::query()->count();

        $createResponse = $this->actingAs($this->user)
            ->get(route('sales-invoices.create', ['delivery_order_id' => $do->id]));
        $createResponse->assertRedirect(route('sales-invoices.create'));
        $createResponse->assertSessionHas('error');

        $payload = $this->storePayload($partner->id, $do, $lines->slice(8));
        $storeResponse = $this->actingAs($this->user)
            ->post(route('sales-invoices.store'), $payload);
        $storeResponse->assertRedirect(route('sales-invoices.create'));
        $storeResponse->assertSessionHas('error');

        $this->assertSame($countBefore, SalesInvoice::query()->count());
    }

    public function test_prefill_only_contains_remaining_lines_with_remaining_qty(): void
    {
        $partner = $this->createCustomer('STAGED-4');
        $do = $this->createDeliveredDeliveryOrderWithLines($partner->id, 10, 3.0);
        $lines = $do->lines->sortBy('id')->values();

        $this->storeInvoice($partner->id, $do, $lines->take(8));

        $remainingIds = $lines->slice(8)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $response = $this->actingAs($this->user)
            ->get(route('sales-invoices.create', ['delivery_order_id' => $do->id]));

        $response->assertOk();
        $prefill = $response->viewData('prefill');
        $this->assertIsArray($prefill);
        $this->assertArrayHasKey('lines', $prefill);

        $prefillLines = $prefill['lines'];
        $this->assertCount(2, $prefillLines);

        foreach ($prefillLines as $line) {
            $this->assertContains((int) $line['delivery_order_line_id'], $remainingIds);
            $doLine = DeliveryOrderLine::query()->findOrFail($line['delivery_order_line_id']);
            $this->assertEquals((float) $doLine->delivered_qty, (float) $line['qty']);
        }
    }

    public function test_dropdown_includes_partially_invoiced_and_excludes_fully_invoiced(): void
    {
        $partner = $this->createCustomer('STAGED-5');

        $partialDo = $this->createDeliveredDeliveryOrderWithLines($partner->id, 10, 3.0);
        $partialLines = $partialDo->lines->sortBy('id')->values();
        $this->storeInvoice($partner->id, $partialDo, $partialLines->take(8));

        $fullDo = $this->createDeliveredDeliveryOrderWithLines($partner->id, 10, 3.0);
        $fullLines = $fullDo->lines->sortBy('id')->values();
        $this->storeInvoice($partner->id, $fullDo, $fullLines);

        $response = $this->actingAs($this->user)->get(route('sales-invoices.create'));

        $response->assertViewHas('invoicableDeliveryOrders', function ($collection) use ($partialDo, $fullDo) {
            $ids = $collection->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

            return in_array($partialDo->id, $ids, true) && ! in_array($fullDo->id, $ids, true);
        });
    }

    public function test_regression_one_do_one_si_still_closes_and_hides_from_dropdown(): void
    {
        $partner = $this->createCustomer('STAGED-6');
        $do = $this->createDeliveredDeliveryOrderWithLines($partner->id, 2, 3.0);
        $lines = $do->lines->sortBy('id')->values();

        $response = $this->actingAs($this->user)
            ->get(route('sales-invoices.create', ['delivery_order_id' => $do->id]));
        $prefill = $response->viewData('prefill');
        $this->assertCount(2, $prefill['lines']);

        $si = $this->storeInvoice($partner->id, $do, $lines);
        $this->assertSame('closed', (string) $do->fresh()->closure_status);

        $response = $this->actingAs($this->user)->get(route('sales-invoices.create'));
        $response->assertViewHas('invoicableDeliveryOrders', function ($collection) use ($do) {
            $ids = $collection->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

            return ! in_array($do->id, $ids, true);
        });

        $createInvoice = $this->actingAs($this->user)
            ->get(route('delivery-orders.create-invoice', $do->id));
        $createInvoice->assertRedirect(route('sales-invoices.show', $si->id));
    }

    public function test_can_close_delivery_order_is_per_line(): void
    {
        $partner = $this->createCustomer('STAGED-7');
        $do = $this->createDeliveredDeliveryOrderWithLines($partner->id, 10, 3.0);
        $lines = $do->lines->sortBy('id')->values();

        $closure = app(DocumentClosureService::class);

        $si1 = $this->storeInvoice($partner->id, $do, $lines->take(8));
        $this->assertFalse($closure->canCloseDeliveryOrder($do->id, $si1->id));

        $si2 = $this->storeInvoice($partner->id, $do, $lines->slice(8));
        $this->assertTrue($closure->canCloseDeliveryOrder($do->id, $si2->id));
    }

    private function storeInvoice(int $partnerId, DeliveryOrder $do, $doLines): SalesInvoice
    {
        $payload = $this->storePayload($partnerId, $do, $doLines);
        $response = $this->actingAs($this->user)->post(route('sales-invoices.store'), $payload);

        $response->assertRedirect();

        $invoiceId = (int) preg_replace('/[^0-9]/', '', (string) last(explode('/', (string) $response->headers->get('Location'))));

        return SalesInvoice::query()->with('lines')->findOrFail($invoiceId);
    }

    private function storePayload(int $partnerId, DeliveryOrder $do, $doLines): array
    {
        return [
            'date' => now()->toDateString(),
            'business_partner_id' => $partnerId,
            'company_entity_id' => $this->entityId,
            'delivery_order_ids' => [$do->id],
            'lines' => $doLines->map(fn ($line) => [
                'account_id' => $this->revenueAccountId,
                'delivery_order_line_id' => $line->id,
                'inventory_item_id' => $line->inventory_item_id,
                'item_code' => $line->item_code,
                'item_name' => $line->item_name,
                'qty' => (float) $line->delivered_qty,
                'unit_price' => (float) $line->unit_price,
            ])->values()->all(),
        ];
    }

    private function createCustomer(string $suffix): BusinessPartner
    {
        return BusinessPartner::query()->create([
            'code' => 'CUST-STAGED-'.$suffix,
            'name' => 'Staged '.$suffix,
            'partner_type' => 'customer',
            'status' => 'active',
        ]);
    }

    private function createDeliveredDeliveryOrderWithLines(int $businessPartnerId, int $lineCount, float $deliveredQty): DeliveryOrder
    {
        $userId = (int) DB::table('users')->value('id');
        $currencyId = (int) DB::table('currencies')->value('id');
        $warehouse = Warehouse::query()->firstOrFail();
        $categoryId = (int) DB::table('product_categories')->value('id');

        $item = InventoryItem::query()->create([
            'code' => 'STAGED-'.uniqid(),
            'name' => 'Staged invoice item',
            'category_id' => $categoryId,
            'default_warehouse_id' => $warehouse->id,
            'unit_of_measure' => 'pcs',
            'purchase_currency_id' => $currencyId,
            'selling_currency_id' => $currencyId,
            'purchase_price' => 10000,
            'selling_price' => 50000,
            'valuation_method' => 'fifo',
            'item_type' => 'item',
            'is_active' => true,
        ]);

        $so = SalesOrder::query()->create([
            'order_no' => 'STAGED-SO-'.uniqid(),
            'date' => now()->toDateString(),
            'business_partner_id' => $businessPartnerId,
            'company_entity_id' => $this->entityId,
            'currency_id' => $currencyId,
            'exchange_rate' => 1,
            'warehouse_id' => $warehouse->id,
            'status' => 'approved',
            'total_amount' => 50000 * $lineCount,
            'created_by' => $userId,
        ]);

        $do = DeliveryOrder::query()->create([
            'do_number' => 'STAGED-DO-'.uniqid(),
            'sales_order_id' => $so->id,
            'business_partner_id' => $businessPartnerId,
            'company_entity_id' => $this->entityId,
            'warehouse_id' => $warehouse->id,
            'delivery_address' => 'Test address',
            'planned_delivery_date' => now()->toDateString(),
            'actual_delivery_date' => now()->toDateString(),
            'status' => 'delivered',
            'approval_status' => 'approved',
            'created_by' => $userId,
        ]);

        for ($i = 0; $i < $lineCount; $i++) {
            $soLine = SalesOrderLine::query()->create([
                'order_id' => $so->id,
                'account_id' => $this->revenueAccountId,
                'inventory_item_id' => $item->id,
                'item_code' => $item->code,
                'item_name' => $item->name,
                'qty' => $deliveredQty,
                'delivered_qty' => 0,
                'pending_qty' => $deliveredQty,
                'unit_price' => 50000,
                'amount' => 50000 * $deliveredQty,
            ]);

            DeliveryOrderLine::query()->create([
                'delivery_order_id' => $do->id,
                'sales_order_line_id' => $soLine->id,
                'inventory_item_id' => $item->id,
                'item_code' => $item->code,
                'item_name' => $item->name,
                'ordered_qty' => $deliveredQty,
                'delivered_qty' => $deliveredQty,
                'unit_price' => 50000,
                'amount' => 50000 * $deliveredQty,
                'status' => 'delivered',
            ]);
        }

        return $do->fresh(['lines']);
    }
}
