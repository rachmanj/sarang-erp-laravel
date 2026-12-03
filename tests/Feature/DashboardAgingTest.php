<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DashboardDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

class DashboardAgingTest extends TestCase
{
    use RefreshDatabase;

    private const PREFIX = 'CLK-DA-';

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

    public function test_ar_aging_uses_remaining_balance_after_allocation(): void
    {
        Carbon::setTestNow('2026-06-15');
        $dueDate = '2026-06-05';

        $invoiceId = $this->createSalesInvoice(totalAmount: 1_000_000, dueDate: $dueDate, status: 'posted');
        $this->allocateSalesReceipt($invoiceId, 400_000);

        $ar = $this->freshFinanceAr();

        $this->assertEqualsWithDelta(600_000, (float) $ar['0_30'], 0.01);
        $this->assertEqualsWithDelta(600_000, (float) $ar['total'], 0.01);
        $this->assertSame(1, $ar['count']);
    }

    public function test_not_due_invoices_do_not_enter_past_due_buckets(): void
    {
        Carbon::setTestNow('2026-06-15');
        $dueDate = '2026-06-25';

        $this->createSalesInvoice(totalAmount: 500_000, dueDate: $dueDate, status: 'posted');

        $ar = $this->freshFinanceAr();

        $this->assertEqualsWithDelta(500_000, (float) $ar['not_due'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $ar['0_30'], 0.01);
    }

    public function test_invoice_due_today_counts_as_not_due(): void
    {
        Carbon::setTestNow('2026-06-15');
        $dueDate = '2026-06-15';

        $this->createSalesInvoice(totalAmount: 505_352.14, dueDate: $dueDate, status: 'posted');

        $ar = $this->freshFinanceAr();

        $this->assertEqualsWithDelta(505_352.14, (float) $ar['not_due'], 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $ar['0_30'], 0.01);
    }

    public function test_entity_filter_limits_aging_totals(): void
    {
        Carbon::setTestNow('2026-06-15');
        $entity1 = (int) DB::table('company_entities')->where('code', '71')->value('id');
        $entity2 = (int) DB::table('company_entities')->where('code', '72')->value('id');
        $this->assertGreaterThan(0, $entity1);
        $this->assertGreaterThan(0, $entity2);

        $this->createSalesInvoice(totalAmount: 100_000, dueDate: '2026-06-01', status: 'posted', companyEntityId: $entity1);
        $this->createSalesInvoice(totalAmount: 200_000, dueDate: '2026-06-01', status: 'posted', companyEntityId: $entity2);

        $service = app(DashboardDataService::class);
        $all = $service->getDashboardData(true, null)['finance']['ar_aging'];
        $entityOneOnly = $service->getDashboardData(true, $entity1)['finance']['ar_aging'];

        $this->assertEqualsWithDelta(300_000, (float) $all['total'], 0.01);
        $this->assertEqualsWithDelta(100_000, (float) $entityOneOnly['total'], 0.01);

        $response = $this->get('/dashboard?entity_id='.$entity1);
        $response->assertOk();
        $response->assertViewHas('selectedEntityId', $entity1);
    }

    public function test_draft_sales_invoices_are_excluded_from_aging(): void
    {
        Carbon::setTestNow('2026-06-15');

        $this->createSalesInvoice(totalAmount: 750_000, dueDate: '2026-06-01', status: 'posted');
        $this->createSalesInvoice(totalAmount: 999_000, dueDate: '2026-06-01', status: 'draft');

        $ar = $this->freshFinanceAr();

        $this->assertEqualsWithDelta(750_000, (float) $ar['total'], 0.01);
        $this->assertSame(1, $ar['count']);
    }

    public function test_aging_bucket_boundaries(): void
    {
        Carbon::setTestNow('2026-12-31');
        $base = Carbon::parse('2026-12-31')->startOfDay();

        $documents = collect([
            (object) ['due_date' => $base->copy()->subDays(30)->toDateString(), 'date' => null, 'remaining' => 30.0],
            (object) ['due_date' => $base->copy()->subDays(31)->toDateString(), 'date' => null, 'remaining' => 31.0],
            (object) ['due_date' => $base->copy()->subDays(60)->toDateString(), 'date' => null, 'remaining' => 60.0],
            (object) ['due_date' => $base->copy()->subDays(61)->toDateString(), 'date' => null, 'remaining' => 61.0],
            (object) ['due_date' => $base->copy()->subDays(90)->toDateString(), 'date' => null, 'remaining' => 90.0],
            (object) ['due_date' => $base->copy()->subDays(91)->toDateString(), 'date' => null, 'remaining' => 91.0],
        ]);

        $buckets = $this->invokeCalculateAgingBuckets($documents);

        $this->assertEqualsWithDelta(30.0, (float) $buckets['0_30'], 0.01);
        $this->assertEqualsWithDelta(91.0, (float) $buckets['31_60'], 0.01);
        $this->assertEqualsWithDelta(151.0, (float) $buckets['61_90'], 0.01);
        $this->assertEqualsWithDelta(91.0, (float) $buckets['90_plus'], 0.01);
    }

    /**
     * @return array<string, mixed>
     */
    private function freshFinanceAr(): array
    {
        Cache::flush();
        $data = app(DashboardDataService::class)->getDashboardData(true, null);

        return $data['finance']['ar_aging'];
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
        $invoiceNo = self::PREFIX.uniqid();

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
            'item_code' => 'CLK-DA',
            'item_name' => 'Dashboard aging test',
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
            'receipt_no' => 'SR-CLK-DA-'.uniqid(),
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

    /**
     * @param  Collection<int, object>  $documents
     * @return array<string, mixed>
     */
    private function invokeCalculateAgingBuckets(Collection $documents): array
    {
        $method = new ReflectionMethod(DashboardDataService::class, 'calculateAgingBuckets');
        $method->setAccessible(true);

        return $method->invoke(app(DashboardDataService::class), $documents);
    }
}
