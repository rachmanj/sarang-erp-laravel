<?php

namespace Tests\Feature;

use App\Models\Accounting\SalesInvoice;
use App\Models\BusinessPartner;
use App\Models\BusinessPartnerDetail;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\ProductCategory;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class BusinessPartnerPaymentTermsNet7Net14Test extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->user = User::query()->firstOrFail();
    }

    private function createCustomerWithPaymentTerms(string $termValue, string $codeSuffix): BusinessPartner
    {
        $partner = BusinessPartner::query()->create([
            'code' => 'CUST-PT-'.$codeSuffix,
            'name' => 'Payment Terms '.$codeSuffix,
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

    public function test_net_7_payment_terms_returns_seven_days_on_model_and_endpoint(): void
    {
        $partner = $this->createCustomerWithPaymentTerms('net_7', 'NET7');

        $this->assertSame(7, $partner->getPaymentTermsDays());

        $this->actingAs($this->user)
            ->getJson(route('business_partners.payment_terms', $partner))
            ->assertOk()
            ->assertJson([
                'success' => true,
                'payment_terms_days' => 7,
            ]);
    }

    public function test_net_14_payment_terms_returns_fourteen_days_on_model_and_endpoint(): void
    {
        $partner = $this->createCustomerWithPaymentTerms('net_14', 'NET14');

        $this->assertSame(14, $partner->getPaymentTermsDays());

        $this->actingAs($this->user)
            ->getJson(route('business_partners.payment_terms', $partner))
            ->assertOk()
            ->assertJson([
                'success' => true,
                'payment_terms_days' => 14,
            ]);
    }

    public function test_net_30_and_missing_detail_still_default_to_thirty_days(): void
    {
        $withNet30 = $this->createCustomerWithPaymentTerms('net_30', 'NET30');
        $this->assertSame(30, $withNet30->getPaymentTermsDays());

        $this->actingAs($this->user)
            ->getJson(route('business_partners.payment_terms', $withNet30))
            ->assertJson(['payment_terms_days' => 30]);

        $withoutDetail = BusinessPartner::query()->create([
            'code' => 'CUST-PT-NONE',
            'name' => 'No Payment Terms Detail',
            'partner_type' => 'customer',
            'status' => 'active',
        ]);

        $this->assertSame(30, $withoutDetail->getPaymentTermsDays());

        $this->actingAs($this->user)
            ->getJson(route('business_partners.payment_terms', $withoutDetail))
            ->assertJson(['payment_terms_days' => 30]);
    }

    public function test_sales_invoice_due_date_uses_seven_day_terms_for_net_7_customer(): void
    {
        $this->assertSalesInvoiceDueDateMatchesPartnerTerms('net_7', 7);
    }

    public function test_sales_invoice_due_date_uses_fourteen_day_terms_for_net_14_customer(): void
    {
        $this->assertSalesInvoiceDueDateMatchesPartnerTerms('net_14', 14);
    }

    private function assertSalesInvoiceDueDateMatchesPartnerTerms(string $termValue, int $expectedDays): void
    {
        Permission::findOrCreate('ar.invoices.create');

        $invoiceUser = User::factory()->create();
        $invoiceUser->givePermissionTo('ar.invoices.create');

        $partner = $this->createCustomerWithPaymentTerms($termValue, strtoupper($termValue));

        $ctx = $this->createStockedItemContext();

        $invoiceDate = now()->toDateString();
        $expectedDueDate = date('Y-m-d', strtotime($invoiceDate.' +'.$expectedDays.' days'));

        $response = $this->actingAs($invoiceUser)->post('/sales-invoices', [
            'date' => $invoiceDate,
            'business_partner_id' => $partner->id,
            'company_entity_id' => $ctx['entityId'],
            'is_direct_sale' => 1,
            'payment_method' => 'credit',
            'terms_days' => $partner->getPaymentTermsDays(),
            'description' => 'Payment terms '.$termValue,
            'lines' => [
                [
                    'account_id' => $ctx['revenueAccountId'],
                    'inventory_item_id' => $ctx['item']->id,
                    'item_code' => $ctx['item']->code,
                    'item_name' => $ctx['item']->name,
                    'description' => $ctx['item']->name,
                    'qty' => 1,
                    'unit_price' => 10000,
                ],
            ],
        ]);

        $response->assertRedirect();

        $invoiceId = (int) preg_replace('/[^0-9]/', '', (string) last(explode('/', (string) $response->headers->get('Location'))));
        $invoice = SalesInvoice::query()->findOrFail($invoiceId);

        $this->assertSame($expectedDays, (int) $invoice->terms_days);
        $this->assertSame($expectedDueDate, $invoice->due_date->toDateString());
    }

    /**
     * @return array{item: InventoryItem, revenueAccountId: int, entityId: int}
     */
    private function createStockedItemContext(): array
    {
        $warehouse = Warehouse::query()->firstOrFail();
        $category = ProductCategory::query()->firstOrFail();
        $currencyId = (int) DB::table('currencies')->value('id');
        $userId = (int) DB::table('users')->value('id');

        $item = InventoryItem::query()->create([
            'code' => 'PT-'.uniqid(),
            'name' => 'Payment Terms Test Item',
            'category_id' => $category->id,
            'default_warehouse_id' => $warehouse->id,
            'unit_of_measure' => 'pcs',
            'purchase_currency_id' => $currencyId,
            'selling_currency_id' => $currencyId,
            'purchase_price' => 5000,
            'selling_price' => 10000,
            'valuation_method' => 'fifo',
            'item_type' => 'item',
            'is_active' => true,
        ]);

        InventoryTransaction::query()->create([
            'item_id' => $item->id,
            'warehouse_id' => $warehouse->id,
            'transaction_type' => 'purchase',
            'quantity' => 10,
            'unit_cost' => 5000,
            'total_cost' => 50000,
            'transaction_date' => now()->toDateString(),
            'created_by' => $userId,
        ]);

        return [
            'item' => $item,
            'revenueAccountId' => (int) DB::table('accounts')->where('code', '4.1.1.01')->value('id'),
            'entityId' => (int) DB::table('company_entities')->where('code', '71')->value('id'),
        ];
    }
}
