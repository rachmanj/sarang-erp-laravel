<?php

namespace Tests\Feature;

use App\Models\Accounting\PurchaseInvoice;
use App\Models\InventoryItem;
use App\Models\ProductCategory;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\PurchaseInvoiceUnpostService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PurchaseInvoiceCashClosureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate');
        $this->seed();
        $user = User::factory()->create();
        $user->givePermissionTo(['ap.invoices.view', 'ap.invoices.create', 'ap.invoices.post', 'accounts.view']);
        $this->actingAs($user);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function createTestInventoryItem(): array
    {
        $warehouse = Warehouse::query()->firstOrFail();
        $category = ProductCategory::query()->where('is_active', true)->firstOrFail();
        $currencyId = (int) DB::table('currencies')->value('id');

        $item = InventoryItem::query()->create([
            'code' => 'TEST-CASH-CLO-'.uniqid(),
            'name' => 'Cash closure test item',
            'category_id' => $category->id,
            'default_warehouse_id' => $warehouse->id,
            'unit_of_measure' => 'EA',
            'purchase_currency_id' => $currencyId,
            'selling_currency_id' => $currencyId,
            'purchase_price' => 10000,
            'selling_price' => 12000,
            'valuation_method' => 'fifo',
            'item_type' => 'item',
            'is_active' => true,
        ]);

        return [(int) $item->id, (int) $warehouse->id];
    }

    private function storeCashDirectPurchaseInvoice(float $unitPrice = 50000): PurchaseInvoice
    {
        $entityId = (int) DB::table('company_entities')->where('code', '71')->value('id');
        $businessPartnerId = (int) DB::table('business_partners')->where('partner_type', 'supplier')->value('id');
        [$itemId, $warehouseId] = $this->createTestInventoryItem();
        $cashAccountId = (int) DB::table('accounts')->where('code', '1.1.1.01')->value('id');

        $resp = $this->post('/purchase-invoices', [
            'date' => now()->toDateString(),
            'business_partner_id' => $businessPartnerId,
            'company_entity_id' => $entityId,
            'payment_method' => 'cash',
            'cash_account_id' => $cashAccountId,
            'description' => 'Direct cash purchase closure test',
            'lines' => [
                [
                    'inventory_item_id' => $itemId,
                    'qty' => 1,
                    'unit_price' => $unitPrice,
                    'warehouse_id' => $warehouseId,
                ],
            ],
        ]);
        $resp->assertRedirect();

        return PurchaseInvoice::query()->latest('id')->firstOrFail();
    }

    private function storeCreditPurchaseInvoice(float $unitPrice = 50000): PurchaseInvoice
    {
        $entityId = (int) DB::table('company_entities')->where('code', '71')->value('id');
        $businessPartnerId = (int) DB::table('business_partners')->where('partner_type', 'supplier')->value('id');
        $expenseId = (int) DB::table('accounts')->where('code', '6.2.1')->value('id');

        $resp = $this->post('/purchase-invoices', [
            'date' => now()->toDateString(),
            'business_partner_id' => $businessPartnerId,
            'company_entity_id' => $entityId,
            'payment_method' => 'credit',
            'description' => 'Credit purchase closure test',
            'lines' => [
                [
                    'account_id' => $expenseId,
                    'description' => 'Expense line',
                    'qty' => 1,
                    'unit_price' => $unitPrice,
                ],
            ],
        ]);
        $resp->assertRedirect();

        return PurchaseInvoice::query()->latest('id')->firstOrFail();
    }

    public function test_direct_cash_purchase_post_closes_invoice_without_ap_journal(): void
    {
        $invoice = $this->storeCashDirectPurchaseInvoice();

        $this->post('/purchase-invoices/'.$invoice->id.'/post')->assertRedirect();

        $invoice->refresh();
        $this->assertSame('posted', $invoice->status);
        $this->assertSame('closed', $invoice->closure_status);
        $this->assertSame('direct_cash_purchase', $invoice->closed_by_document_type);
        $this->assertNotNull($invoice->closed_at);

        $journalId = (int) DB::table('journals')
            ->where('source_type', 'purchase_invoice')
            ->where('source_id', $invoice->id)
            ->value('id');
        $this->assertGreaterThan(0, $journalId);

        $apLineCount = DB::table('journal_lines as jl')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->where('jl.journal_id', $journalId)
            ->where('a.code', 'like', '2.1.1.%')
            ->count();

        $this->assertSame(0, $apLineCount);
    }

    public function test_credit_purchase_post_keeps_invoice_open(): void
    {
        $invoice = $this->storeCreditPurchaseInvoice();

        $this->post('/purchase-invoices/'.$invoice->id.'/post')->assertRedirect();

        $invoice->refresh();
        $this->assertSame('posted', $invoice->status);
        $this->assertSame('open', $invoice->closure_status ?? 'open');
    }

    public function test_unpost_direct_cash_closed_invoice_succeeds_and_reopens(): void
    {
        $invoice = $this->storeCashDirectPurchaseInvoice();
        $this->post('/purchase-invoices/'.$invoice->id.'/post')->assertRedirect();
        $invoice->refresh();
        $this->assertSame('closed', $invoice->closure_status);

        $response = $this->post('/purchase-invoices/'.$invoice->id.'/unpost');
        $response->assertRedirect();
        $response->assertSessionHas('success');

        $invoice->refresh();
        $this->assertSame('draft', $invoice->status);
        $this->assertSame('open', $invoice->closure_status);
        $this->assertNull($invoice->closed_at);
        $this->assertNull($invoice->closed_by_document_type);
    }

    public function test_unpost_invoice_closed_by_payment_is_blocked(): void
    {
        $invoice = $this->storeCreditPurchaseInvoice();
        $this->post('/purchase-invoices/'.$invoice->id.'/post')->assertRedirect();

        $invoice->refresh();
        $invoice->forceFill([
            'closure_status' => 'closed',
            'closed_by_document_type' => 'purchase_payment',
            'closed_by_document_id' => 999,
            'closed_at' => now(),
            'closed_by_user_id' => auth()->id(),
        ])->save();

        $blockers = app(PurchaseInvoiceUnpostService::class)->getUnpostBlockers($invoice->fresh());
        $this->assertContains('Invoice has been closed', $blockers);

        $response = $this->post('/purchase-invoices/'.$invoice->id.'/unpost');
        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertStringContainsString('Invoice has been closed', (string) session('error'));
    }
}
