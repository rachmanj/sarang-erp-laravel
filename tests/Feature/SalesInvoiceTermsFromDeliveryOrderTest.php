<?php

namespace Tests\Feature;

use App\Models\Accounting\SalesInvoice;
use App\Models\BusinessPartner;
use App\Models\BusinessPartnerDetail;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderLine;
use App\Models\InventoryItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SalesInvoiceTermsFromDeliveryOrderTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        Permission::findOrCreate('ar.invoices.create');
        $this->user = User::factory()->create();
        $this->user->givePermissionTo('ar.invoices.create');
    }

    public function test_delivery_order_invoice_uses_net_45_customer_terms_without_terms_source(): void
    {
        $partner = $this->createCustomerWithPaymentTerms('net_45', 'DO45');
        $do = $this->createDeliveredDeliveryOrder($partner->id);
        $doLine = $do->lines->first();

        $invoiceDate = now()->toDateString();
        $expectedDueDate = date('Y-m-d', strtotime($invoiceDate.' +45 days'));

        $response = $this->actingAs($this->user)->post(route('sales-invoices.store'), $this->baseStorePayload(
            $partner->id,
            $do,
            $doLine,
            $invoiceDate,
            ['terms_days' => 30]
        ));

        $response->assertRedirect();

        $invoice = $this->invoiceFromRedirect($response);
        $this->assertSame(45, (int) $invoice->terms_days);
        $this->assertSame($expectedDueDate, $invoice->due_date->toDateString());
    }

    public function test_delivery_order_invoice_keeps_net_30_customer_terms(): void
    {
        $partner = $this->createCustomerWithPaymentTerms('net_30', 'DO30');
        $do = $this->createDeliveredDeliveryOrder($partner->id);
        $doLine = $do->lines->first();

        $invoiceDate = now()->toDateString();
        $expectedDueDate = date('Y-m-d', strtotime($invoiceDate.' +30 days'));

        $response = $this->actingAs($this->user)->post(route('sales-invoices.store'), $this->baseStorePayload(
            $partner->id,
            $do,
            $doLine,
            $invoiceDate,
            ['terms_days' => 30]
        ));

        $response->assertRedirect();

        $invoice = $this->invoiceFromRedirect($response);
        $this->assertSame(30, (int) $invoice->terms_days);
        $this->assertSame($expectedDueDate, $invoice->due_date->toDateString());
    }

    public function test_manual_terms_source_overrides_customer_payment_terms_for_delivery_order(): void
    {
        $partner = $this->createCustomerWithPaymentTerms('net_45', 'DOMAN');
        $do = $this->createDeliveredDeliveryOrder($partner->id);
        $doLine = $do->lines->first();

        $invoiceDate = now()->toDateString();
        $expectedDueDate = date('Y-m-d', strtotime($invoiceDate.' +10 days'));

        $response = $this->actingAs($this->user)->post(route('sales-invoices.store'), $this->baseStorePayload(
            $partner->id,
            $do,
            $doLine,
            $invoiceDate,
            [
                'terms_source' => 'manual',
                'terms_days' => 10,
                'due_date' => $expectedDueDate,
            ]
        ));

        $response->assertRedirect();

        $invoice = $this->invoiceFromRedirect($response);
        $this->assertSame(10, (int) $invoice->terms_days);
        $this->assertSame($expectedDueDate, $invoice->due_date->toDateString());
    }

    public function test_multiple_delivery_orders_with_different_customers_are_rejected(): void
    {
        $partnerA = $this->createCustomerWithPaymentTerms('net_30', 'DOA');
        $partnerB = $this->createCustomerWithPaymentTerms('net_45', 'DOB');
        $doA = $this->createDeliveredDeliveryOrder($partnerA->id);
        $doB = $this->createDeliveredDeliveryOrder($partnerB->id);

        $countBefore = SalesInvoice::query()->count();

        $revenueAccountId = (int) DB::table('accounts')->where('code', '4.1.1.01')->value('id');
        $entityId = (int) DB::table('company_entities')->where('code', '71')->value('id');
        $invoiceDate = now()->toDateString();

        $response = $this->actingAs($this->user)->post(route('sales-invoices.store'), [
            'date' => $invoiceDate,
            'business_partner_id' => $partnerA->id,
            'company_entity_id' => $entityId,
            'delivery_order_ids' => [$doA->id, $doB->id],
            'terms_days' => 30,
            'lines' => [
                [
                    'account_id' => $revenueAccountId,
                    'delivery_order_line_id' => $doA->lines->first()->id,
                    'qty' => 1,
                    'unit_price' => 50000,
                ],
                [
                    'account_id' => $revenueAccountId,
                    'delivery_order_line_id' => $doB->lines->first()->id,
                    'qty' => 1,
                    'unit_price' => 50000,
                ],
            ],
        ]);

        $response->assertRedirect(route('sales-invoices.create'));
        $response->assertSessionHas('error', 'All selected delivery orders must have the same customer.');
        $this->assertSame($countBefore, SalesInvoice::query()->count());
    }

    public function test_invoice_customer_follows_delivery_order_even_if_form_sends_other_customer(): void
    {
        $partnerA = $this->createCustomerWithPaymentTerms('net_45', 'DOINV-A');
        $partnerB = $this->createCustomerWithPaymentTerms('net_30', 'DOINV-B');
        $do = $this->createDeliveredDeliveryOrder($partnerA->id);
        $doLine = $do->lines->first();

        $invoiceDate = now()->toDateString();
        $expectedDueDate = date('Y-m-d', strtotime($invoiceDate.' +45 days'));

        $response = $this->actingAs($this->user)->post(route('sales-invoices.store'), $this->baseStorePayload(
            $partnerB->id,
            $do,
            $doLine,
            $invoiceDate,
            ['terms_days' => 30]
        ));

        $response->assertRedirect();

        $invoice = $this->invoiceFromRedirect($response);
        $this->assertSame($partnerA->id, (int) $invoice->business_partner_id);
        $this->assertSame(45, (int) $invoice->terms_days);
        $this->assertSame($expectedDueDate, $invoice->due_date->toDateString());
    }

    public function test_two_delivery_orders_same_customer_use_customer_payment_terms(): void
    {
        $partner = $this->createCustomerWithPaymentTerms('net_45', 'DOSAME');
        $doA = $this->createDeliveredDeliveryOrder($partner->id);
        $doB = $this->createDeliveredDeliveryOrder($partner->id);

        $invoiceDate = now()->toDateString();
        $expectedDueDate = date('Y-m-d', strtotime($invoiceDate.' +45 days'));
        $revenueAccountId = (int) DB::table('accounts')->where('code', '4.1.1.01')->value('id');
        $entityId = (int) DB::table('company_entities')->where('code', '71')->value('id');

        $response = $this->actingAs($this->user)->post(route('sales-invoices.store'), [
            'date' => $invoiceDate,
            'business_partner_id' => $partner->id,
            'company_entity_id' => $entityId,
            'delivery_order_ids' => [$doA->id, $doB->id],
            'terms_days' => 30,
            'lines' => [
                [
                    'account_id' => $revenueAccountId,
                    'delivery_order_line_id' => $doA->lines->first()->id,
                    'qty' => 1,
                    'unit_price' => 50000,
                ],
                [
                    'account_id' => $revenueAccountId,
                    'delivery_order_line_id' => $doB->lines->first()->id,
                    'qty' => 1,
                    'unit_price' => 50000,
                ],
            ],
        ]);

        $response->assertRedirect();

        $invoice = $this->invoiceFromRedirect($response);
        $this->assertSame(45, (int) $invoice->terms_days);
        $this->assertSame($expectedDueDate, $invoice->due_date->toDateString());
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function baseStorePayload(
        int $partnerId,
        DeliveryOrder $do,
        DeliveryOrderLine $doLine,
        string $invoiceDate,
        array $extra = []
    ): array {
        $revenueAccountId = (int) DB::table('accounts')->where('code', '4.1.1.01')->value('id');
        $entityId = (int) DB::table('company_entities')->where('code', '71')->value('id');

        return array_merge([
            'date' => $invoiceDate,
            'business_partner_id' => $partnerId,
            'company_entity_id' => $entityId,
            'delivery_order_ids' => [$do->id],
            'lines' => [
                [
                    'account_id' => $revenueAccountId,
                    'delivery_order_line_id' => $doLine->id,
                    'inventory_item_id' => $doLine->inventory_item_id,
                    'item_code' => $doLine->item_code,
                    'item_name' => $doLine->item_name,
                    'qty' => (float) $doLine->delivered_qty,
                    'unit_price' => (float) $doLine->unit_price,
                ],
            ],
        ], $extra);
    }

    private function createCustomerWithPaymentTerms(string $termValue, string $codeSuffix): BusinessPartner
    {
        $partner = BusinessPartner::query()->create([
            'code' => 'CUST-DO-PT-'.$codeSuffix,
            'name' => 'DO Terms '.$codeSuffix,
            'partner_type' => 'customer',
            'status' => 'active',
        ]);

        BusinessPartnerDetail::query()->create([
            'business_partner_id' => $partner->id,
            'section_type' => 'terms',
            'field_name' => 'payment_terms',
            'field_value' => $termValue,
            'field_type' => 'text',
        ]);

        return $partner->fresh(['details']);
    }

    private function createDeliveredDeliveryOrder(int $businessPartnerId): DeliveryOrder
    {
        $entityId = (int) DB::table('company_entities')->where('code', '71')->value('id');
        $userId = (int) DB::table('users')->value('id');
        $currencyId = (int) DB::table('currencies')->value('id');
        $warehouse = Warehouse::query()->firstOrFail();
        $revenueAccountId = (int) DB::table('accounts')->where('code', '4.1.1.01')->value('id');

        $item = InventoryItem::query()->create([
            'code' => 'DO-PT-'.uniqid(),
            'name' => 'DO payment terms item',
            'category_id' => (int) DB::table('product_categories')->value('id'),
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
            'order_no' => 'T-DO-PT-SO-'.uniqid(),
            'date' => now()->toDateString(),
            'business_partner_id' => $businessPartnerId,
            'company_entity_id' => $entityId,
            'currency_id' => $currencyId,
            'exchange_rate' => 1,
            'warehouse_id' => $warehouse->id,
            'status' => 'approved',
            'total_amount' => 50000,
            'created_by' => $userId,
        ]);

        $soLine = SalesOrderLine::query()->create([
            'order_id' => $so->id,
            'account_id' => $revenueAccountId,
            'inventory_item_id' => $item->id,
            'item_code' => $item->code,
            'item_name' => $item->name,
            'qty' => 1,
            'delivered_qty' => 0,
            'pending_qty' => 1,
            'unit_price' => 50000,
            'amount' => 50000,
        ]);

        $do = DeliveryOrder::query()->create([
            'do_number' => 'T-DO-PT-'.uniqid(),
            'sales_order_id' => $so->id,
            'business_partner_id' => $businessPartnerId,
            'company_entity_id' => $entityId,
            'warehouse_id' => $warehouse->id,
            'delivery_address' => 'Test address',
            'planned_delivery_date' => now()->toDateString(),
            'actual_delivery_date' => now()->toDateString(),
            'status' => 'delivered',
            'approval_status' => 'approved',
            'created_by' => $userId,
        ]);

        DeliveryOrderLine::query()->create([
            'delivery_order_id' => $do->id,
            'sales_order_line_id' => $soLine->id,
            'inventory_item_id' => $item->id,
            'item_code' => $item->code,
            'item_name' => $item->name,
            'ordered_qty' => 1,
            'delivered_qty' => 1,
            'unit_price' => 50000,
            'amount' => 50000,
            'status' => 'delivered',
        ]);

        return $do->fresh(['lines']);
    }

    private function invoiceFromRedirect(\Illuminate\Testing\TestResponse $response): SalesInvoice
    {
        $invoiceId = (int) preg_replace('/[^0-9]/', '', (string) last(explode('/', (string) $response->headers->get('Location'))));

        return SalesInvoice::query()->findOrFail($invoiceId);
    }
}
