<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DashboardDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AgingDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private const PREFIX = 'CLK-209-';

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate');
        $this->seed();
        $user = User::factory()->create();
        $this->actingAs($user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_bucket_filter_matches_aging_rules(): void
    {
        Carbon::setTestNow('2026-06-15');
        $asOf = '2026-06-15';

        $inBucket030 = $this->createSalesInvoice(totalAmount: 100_000, dueDate: '2026-06-05', status: 'posted');
        $notDue = $this->createSalesInvoice(totalAmount: 200_000, dueDate: '2026-06-25', status: 'posted');
        $in90Plus = $this->createSalesInvoice(totalAmount: 300_000, dueDate: '2026-02-10', status: 'posted');

        $response030 = $this->get('/reports/aging-documents?type=ar&bucket=0_30&as_of='.$asOf);
        $response030->assertOk();
        $response030->assertSee((string) DB::table('sales_invoices')->where('id', $inBucket030)->value('invoice_no'));
        $response030->assertDontSee((string) DB::table('sales_invoices')->where('id', $notDue)->value('invoice_no'));
        $response030->assertDontSee((string) DB::table('sales_invoices')->where('id', $in90Plus)->value('invoice_no'));

        $responseNotDue = $this->get('/reports/aging-documents?type=ar&bucket=not_due&as_of='.$asOf);
        $responseNotDue->assertOk();
        $responseNotDue->assertSee((string) DB::table('sales_invoices')->where('id', $notDue)->value('invoice_no'));

        $response90 = $this->get('/reports/aging-documents?type=ar&bucket=90_plus&as_of='.$asOf);
        $response90->assertOk();
        $response90->assertSee((string) DB::table('sales_invoices')->where('id', $in90Plus)->value('invoice_no'));
    }

    public function test_type_ap_uses_purchase_invoices_only(): void
    {
        Carbon::setTestNow('2026-06-15');

        $arId = $this->createSalesInvoice(totalAmount: 50_000, dueDate: '2026-06-01', status: 'posted');
        $apId = $this->createPurchaseInvoice(totalAmount: 80_000, dueDate: '2026-06-01', status: 'posted');

        $arNo = (string) DB::table('sales_invoices')->where('id', $arId)->value('invoice_no');
        $apNo = (string) DB::table('purchase_invoices')->where('id', $apId)->value('invoice_no');

        $apResponse = $this->get('/reports/aging-documents?type=ap&bucket=all');
        $apResponse->assertOk();
        $apResponse->assertSee($apNo);
        $apResponse->assertDontSee($arNo);

        $arResponse = $this->get('/reports/aging-documents?type=ar&bucket=all');
        $arResponse->assertOk();
        $arResponse->assertSee($arNo);
        $arResponse->assertDontSee($apNo);
    }

    public function test_entity_id_filter_limits_documents(): void
    {
        Carbon::setTestNow('2026-06-15');
        $entity1 = (int) DB::table('company_entities')->where('code', '71')->value('id');
        $entity2 = (int) DB::table('company_entities')->where('code', '72')->value('id');

        $id1 = $this->createSalesInvoice(totalAmount: 10_000, dueDate: '2026-06-01', status: 'posted', companyEntityId: $entity1);
        $id2 = $this->createSalesInvoice(totalAmount: 20_000, dueDate: '2026-06-01', status: 'posted', companyEntityId: $entity2);

        $no1 = (string) DB::table('sales_invoices')->where('id', $id1)->value('invoice_no');
        $no2 = (string) DB::table('sales_invoices')->where('id', $id2)->value('invoice_no');

        $all = $this->get('/reports/aging-documents?type=ar&bucket=all');
        $all->assertOk();
        $all->assertSee($no1);
        $all->assertSee($no2);

        $entityOnly = $this->get('/reports/aging-documents?type=ar&bucket=all&entity_id='.$entity1);
        $entityOnly->assertOk();
        $entityOnly->assertSee($no1);
        $entityOnly->assertDontSee($no2);
    }

    public function test_export_csv_returns_header_and_filtered_rows(): void
    {
        Carbon::setTestNow('2026-06-15');

        $invoiceId = $this->createSalesInvoice(totalAmount: 125_000, dueDate: '2026-06-05', status: 'posted');
        $invoiceNo = (string) DB::table('sales_invoices')->where('id', $invoiceId)->value('invoice_no');

        $response = $this->get('/reports/aging-documents?type=ar&bucket=0_30&export=csv');
        $response->assertOk();
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $body = $response->streamedContent();
        $this->assertStringContainsString('No. Dokumen', $body);
        $this->assertStringContainsString($invoiceNo, $body);
    }

    public function test_dashboard_aging_amounts_link_to_aging_documents_with_bucket_and_entity(): void
    {
        Carbon::setTestNow('2026-06-15');
        $entity1 = (int) DB::table('company_entities')->where('code', '71')->value('id');

        $response = $this->get('/dashboard?entity_id='.$entity1);
        $response->assertOk();
        $content = $response->getContent();
        $this->assertStringContainsString('/reports/aging-documents?type=ar&amp;bucket=0_30&amp;entity_id='.$entity1, $content);
        $this->assertStringContainsString('/reports/aging-documents?type=ar&amp;bucket=all&amp;entity_id='.$entity1, $content);
        $this->assertStringContainsString('/reports/aging-documents?type=ap&amp;bucket=all&amp;entity_id='.$entity1, $content);
        $response->assertSee('title="Lihat daftar dokumen"', false);
    }

    public function test_list_total_remaining_matches_dashboard_ar_total(): void
    {
        Carbon::setTestNow('2026-06-15');

        $this->createSalesInvoice(totalAmount: 1_000_000, dueDate: '2026-06-05', status: 'posted');
        $partialId = $this->createSalesInvoice(totalAmount: 800_000, dueDate: '2026-06-01', status: 'posted');
        $this->allocateSalesReceipt($partialId, 300_000);

        Cache::flush();
        $dashboardTotal = (float) app(DashboardDataService::class)->getDashboardData(true, null)['finance']['ar_aging']['total'];

        $response = $this->get('/reports/aging-documents?type=ar&bucket=all');
        $response->assertOk();

        preg_match('/sisa Rp ([0-9.\-]+)/', $response->getContent(), $matches);
        $this->assertNotEmpty($matches);
        $pageTotal = (float) str_replace('.', '', $matches[1]);

        $this->assertEqualsWithDelta($dashboardTotal, $pageTotal, 0.01);
    }

    private function createSalesInvoice(
        float $totalAmount,
        string $dueDate,
        string $status,
        ?int $companyEntityId = null,
    ): int {
        $customerId = (int) DB::table('business_partners')->where('partner_type', 'customer')->value('id');
        $entityId = $companyEntityId ?? (int) DB::table('company_entities')->where('code', '71')->value('id');
        $currencyId = (int) DB::table('currencies')->orderBy('id')->value('id');
        $accountId = (int) DB::table('accounts')->where('is_postable', 1)->value('id');
        $invoiceNo = self::PREFIX.'AR-'.uniqid();

        $invoiceId = (int) DB::table('sales_invoices')->insertGetId([
            'invoice_no' => $invoiceNo,
            'date' => '2026-06-01',
            'due_date' => $dueDate,
            'business_partner_id' => $customerId,
            'company_entity_id' => $entityId,
            'currency_id' => $currencyId,
            'exchange_rate' => 1,
            'total_amount' => $totalAmount,
            'total_amount_foreign' => $totalAmount,
            'status' => $status,
            'closure_status' => 'open',
            'posted_at' => $status === 'posted' ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('sales_invoice_lines')->insert([
            'invoice_id' => $invoiceId,
            'account_id' => $accountId,
            'item_code' => 'CLK-209',
            'item_name' => 'Aging documents test',
            'qty' => 1,
            'unit_price' => $totalAmount,
            'amount' => $totalAmount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $invoiceId;
    }

    private function createPurchaseInvoice(
        float $totalAmount,
        string $dueDate,
        string $status,
        ?int $companyEntityId = null,
    ): int {
        $vendorId = (int) DB::table('business_partners')->where('partner_type', 'supplier')->value('id');
        $entityId = $companyEntityId ?? (int) DB::table('company_entities')->where('code', '71')->value('id');
        $currencyId = (int) DB::table('currencies')->orderBy('id')->value('id');
        $accountId = (int) DB::table('accounts')->where('is_postable', 1)->value('id');
        $invoiceNo = self::PREFIX.'AP-'.uniqid();

        $invoiceId = (int) DB::table('purchase_invoices')->insertGetId([
            'invoice_no' => $invoiceNo,
            'date' => '2026-06-01',
            'due_date' => $dueDate,
            'business_partner_id' => $vendorId,
            'company_entity_id' => $entityId,
            'currency_id' => $currencyId,
            'exchange_rate' => 1,
            'total_amount' => $totalAmount,
            'status' => $status,
            'closure_status' => 'open',
            'posted_at' => $status === 'posted' ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('purchase_invoice_lines')->insert([
            'invoice_id' => $invoiceId,
            'account_id' => $accountId,
            'description' => 'Aging AP test',
            'qty' => 1,
            'unit_price' => $totalAmount,
            'amount' => $totalAmount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $invoiceId;
    }

    private function allocateSalesReceipt(int $invoiceId, float $amount): void
    {
        $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->first();
        $currencyId = (int) DB::table('currencies')->orderBy('id')->value('id');

        $receiptId = (int) DB::table('sales_receipts')->insertGetId([
            'receipt_no' => 'SR-CLK-209-'.uniqid(),
            'date' => '2026-06-10',
            'business_partner_id' => $invoice->business_partner_id,
            'company_entity_id' => $invoice->company_entity_id,
            'currency_id' => $currencyId,
            'exchange_rate' => 1,
            'total_amount' => $amount,
            'status' => 'posted',
            'posted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('sales_receipt_allocations')->insert([
            'receipt_id' => $receiptId,
            'invoice_id' => $invoiceId,
            'amount' => $amount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
