<?php

namespace Tests\Feature;

use App\Models\ApprovalThreshold;
use App\Models\BusinessPartner;
use App\Models\BusinessPartnerAddress;
use App\Models\InventoryItem;
use App\Models\ProductCategory;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesOrderAddressSelectionTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->user = User::query()->firstOrFail();

        ApprovalThreshold::query()->create([
            'document_type' => 'sales_order',
            'min_amount' => 0,
            'max_amount' => 999999999,
            'required_approvals' => ['officer'],
        ]);
    }

    private function customerIds(): array
    {
        $customers = BusinessPartner::query()->customers()->orderBy('id')->get();

        $this->assertGreaterThanOrEqual(2, $customers->count());

        return [$customers[0]->id, $customers[1]->id];
    }

    private function createInventoryItem(): InventoryItem
    {
        $warehouse = Warehouse::query()->firstOrFail();
        $category = ProductCategory::query()->firstOrFail();
        $currencyId = (int) DB::table('currencies')->value('id');

        return InventoryItem::query()->create([
            'code' => 'T-SO-ADDR-'.uniqid(),
            'name' => 'SO Address Test Item',
            'category_id' => $category->id,
            'default_warehouse_id' => $warehouse->id,
            'unit_of_measure' => 'pcs',
            'purchase_currency_id' => $currencyId,
            'selling_currency_id' => $currencyId,
            'purchase_price' => 1000,
            'selling_price' => 1200,
            'valuation_method' => 'fifo',
            'item_type' => 'item',
            'is_active' => true,
        ]);
    }

    private function createAddress(int $partnerId, array $attributes = []): BusinessPartnerAddress
    {
        return BusinessPartnerAddress::create(array_merge([
            'business_partner_id' => $partnerId,
            'address_type' => 'shipping',
            'address_line_1' => 'Jl. Address '.uniqid(),
            'city' => 'Jakarta',
            'phone' => '021-5551234',
            'is_primary' => false,
        ], $attributes));
    }

    private function basePayload(int $customerId, int $itemId): array
    {
        $entityId = (int) DB::table('company_entities')->where('code', '71')->value('id');
        $currencyId = (int) DB::table('currencies')->value('id');
        $warehouseId = (int) DB::table('warehouses')->value('id');

        return [
            'date' => now()->toDateString(),
            'business_partner_id' => $customerId,
            'warehouse_id' => $warehouseId,
            'currency_id' => $currencyId,
            'exchange_rate' => 1,
            'company_entity_id' => $entityId,
            'order_type' => 'item',
            'lines' => [
                [
                    'item_id' => $itemId,
                    'qty' => 1,
                    'unit_price' => 1000,
                    'vat_rate' => 11,
                    'wtax_rate' => 0,
                ],
            ],
        ];
    }

    private function createDraftSalesOrder(int $customerId, ?int $addressId = null, string $deliveryAddress = 'Old delivery address'): SalesOrder
    {
        $entityId = (int) DB::table('company_entities')->where('code', '71')->value('id');
        $currencyId = (int) DB::table('currencies')->value('id');
        $warehouseId = (int) DB::table('warehouses')->value('id');

        return SalesOrder::query()->create([
            'order_no' => 'T-SO-ADDR-'.uniqid(),
            'date' => now()->toDateString(),
            'business_partner_id' => $customerId,
            'business_partner_address_id' => $addressId,
            'company_entity_id' => $entityId,
            'currency_id' => $currencyId,
            'exchange_rate' => 1,
            'warehouse_id' => $warehouseId,
            'delivery_address' => $deliveryAddress,
            'order_type' => 'item',
            'status' => 'draft',
            'approval_status' => 'pending',
            'total_amount' => 10000,
            'created_by' => $this->user->id,
        ]);
    }

    public function test_store_saves_selected_business_partner_address(): void
    {
        [$customerA] = $this->customerIds();
        $item = $this->createInventoryItem();
        $address = $this->createAddress($customerA, [
            'label' => 'Site Utama',
            'address_line_1' => 'Jl. Utama 12',
            'is_primary' => true,
        ]);

        $payload = $this->basePayload($customerA, $item->id);
        $payload['business_partner_address_id'] = $address->id;
        $payload['delivery_address'] = 'Jl. Utama 12, Jakarta';

        $response = $this->actingAs($this->user)->post(route('sales-orders.store'), $payload);

        $response->assertRedirect();

        $this->assertDatabaseHas('sales_orders', [
            'business_partner_address_id' => $address->id,
            'delivery_address' => 'Jl. Utama 12, Jakarta',
        ]);
    }

    public function test_update_changes_business_partner_address(): void
    {
        [$customerA] = $this->customerIds();
        $item = $this->createInventoryItem();

        $addressA = $this->createAddress($customerA, ['label' => 'Site A', 'is_primary' => true]);
        $addressB = $this->createAddress($customerA, ['label' => 'Site B']);

        $order = $this->createDraftSalesOrder($customerA, $addressA->id);

        $payload = $this->basePayload($customerA, $item->id);
        $payload['order_no'] = $order->order_no;
        $payload['business_partner_address_id'] = $addressB->id;
        $payload['delivery_address'] = $addressB->full_address;

        $response = $this->actingAs($this->user)->patch(route('sales-orders.update', $order), $payload);

        $response->assertRedirect(route('sales-orders.show', $order));

        $this->assertDatabaseHas('sales_orders', [
            'id' => $order->id,
            'business_partner_address_id' => $addressB->id,
        ]);
    }

    public function test_store_rejects_address_of_other_partner(): void
    {
        [$customerA, $customerB] = $this->customerIds();
        $item = $this->createInventoryItem();
        $addressB = $this->createAddress($customerB);

        $before = DB::table('sales_orders')->count();

        $payload = $this->basePayload($customerA, $item->id);
        $payload['business_partner_address_id'] = $addressB->id;

        $response = $this->actingAs($this->user)->post(route('sales-orders.store'), $payload);

        $response->assertSessionHasErrors('business_partner_address_id');

        $this->assertSame($before, DB::table('sales_orders')->count());
    }

    public function test_update_rejects_address_of_other_partner(): void
    {
        [$customerA, $customerB] = $this->customerIds();
        $item = $this->createInventoryItem();
        $addressA = $this->createAddress($customerA, ['label' => 'Site A', 'is_primary' => true]);
        $addressB = $this->createAddress($customerB);

        $order = $this->createDraftSalesOrder($customerA, $addressA->id);

        $payload = $this->basePayload($customerA, $item->id);
        $payload['order_no'] = $order->order_no;
        $payload['business_partner_address_id'] = $addressB->id;
        $payload['delivery_address'] = 'Hijacked address';

        $response = $this->actingAs($this->user)->patch(route('sales-orders.update', $order), $payload);

        $response->assertSessionHasErrors('business_partner_address_id');

        $this->assertDatabaseHas('sales_orders', [
            'id' => $order->id,
            'business_partner_address_id' => $addressA->id,
        ]);
    }

    public function test_store_custom_address_without_selected_address(): void
    {
        [$customerA] = $this->customerIds();
        $item = $this->createInventoryItem();

        $payload = $this->basePayload($customerA, $item->id);
        $payload['business_partner_address_id'] = null;
        $payload['delivery_address'] = 'Alamat bebas manual';

        $response = $this->actingAs($this->user)->post(route('sales-orders.store'), $payload);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $this->assertDatabaseHas('sales_orders', [
            'business_partner_address_id' => null,
            'delivery_address' => 'Alamat bebas manual',
        ]);
    }

    public function test_create_and_edit_pages_render_address_dropdown(): void
    {
        [$customerA] = $this->customerIds();
        $order = $this->createDraftSalesOrder($customerA);

        $createResponse = $this->actingAs($this->user)->get(route('sales-orders.create'));

        $createResponse->assertOk()
            ->assertSee('name="business_partner_address_id"', false)
            ->assertSee('— Custom address —', false);

        $editResponse = $this->actingAs($this->user)->get(route('sales-orders.edit', $order));

        $editResponse->assertOk()
            ->assertSee('name="business_partner_address_id"', false)
            ->assertSee('— Custom address —', false);
    }

    public function test_store_rejects_invalid_address_id(): void
    {
        [$customerA] = $this->customerIds();
        $item = $this->createInventoryItem();

        $payload = $this->basePayload($customerA, $item->id);
        $payload['business_partner_address_id'] = 999999999;

        $response = $this->actingAs($this->user)->post(route('sales-orders.store'), $payload);

        $response->assertSessionHasErrors('business_partner_address_id');
    }
}
