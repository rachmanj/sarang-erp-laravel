<?php

namespace Tests\Feature;

use App\Models\BusinessPartner;
use App\Models\BusinessPartnerAddress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessPartnerAddressLabelTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = User::query()->firstOrFail();
    }

    public function test_store_persists_address_labels(): void
    {
        $this->actingAs($this->admin)->post(route('business_partners.store'), [
            'code' => 'CUST-ADDR-LBL-1',
            'name' => 'Address Label Customer',
            'partner_type' => 'customer',
            'status' => 'active',
            'addresses' => [
                [
                    'address_type' => 'shipping',
                    'address_line_1' => 'Jl. Narogong Raya 1',
                    'city' => 'Bogor',
                    'country' => 'Indonesia',
                    'label' => 'Narogong – Plant',
                    'is_primary' => '1',
                ],
                [
                    'address_type' => 'billing',
                    'address_line_1' => 'Jl. Sudirman 2',
                    'city' => 'Jakarta',
                    'country' => 'Indonesia',
                ],
            ],
        ]);

        $partner = BusinessPartner::query()->where('code', 'CUST-ADDR-LBL-1')->firstOrFail();

        $this->assertSame(2, $partner->addresses()->count());
        $this->assertSame(
            'Narogong – Plant',
            $partner->addresses()->where('address_type', 'shipping')->first()->label,
        );
        $this->assertNull($partner->addresses()->where('address_type', 'billing')->first()->label);
    }

    public function test_update_persists_changed_address_label(): void
    {
        $partner = BusinessPartner::create([
            'code' => 'CUST-ADDR-LBL-2',
            'name' => 'Update Label Customer',
            'partner_type' => 'customer',
        ]);

        BusinessPartnerAddress::create([
            'business_partner_id' => $partner->id,
            'address_type' => 'shipping',
            'address_line_1' => 'Jl. Lama 1',
            'city' => 'Bogor',
            'label' => 'Old Label',
            'is_primary' => true,
        ]);

        $this->actingAs($this->admin)->put(route('business_partners.update', $partner), [
            'code' => $partner->code,
            'name' => $partner->name,
            'partner_type' => 'customer',
            'status' => 'active',
            'addresses' => [
                [
                    'address_type' => 'shipping',
                    'address_line_1' => 'Jl. Baru 2',
                    'city' => 'Bogor',
                    'country' => 'Indonesia',
                    'label' => 'New Label',
                    'is_primary' => '1',
                ],
            ],
        ]);

        $partner->refresh();

        $this->assertSame('New Label', $partner->addresses()->first()->label);
    }

    public function test_addresses_endpoint_returns_label_and_fallback(): void
    {
        $partner = BusinessPartner::create([
            'code' => 'CUST-ADDR-LBL-3',
            'name' => 'Addresses API Customer',
            'partner_type' => 'customer',
        ]);

        BusinessPartnerAddress::create([
            'business_partner_id' => $partner->id,
            'address_type' => 'shipping',
            'address_line_1' => 'Jl. Label 1',
            'city' => 'Bogor',
            'country' => 'Indonesia',
            'label' => 'Narogong – Plant',
            'is_primary' => true,
        ]);

        BusinessPartnerAddress::create([
            'business_partner_id' => $partner->id,
            'address_type' => 'billing',
            'address_line_1' => 'Jl. No Label 2',
            'city' => 'Jakarta',
            'country' => 'Indonesia',
            'is_primary' => false,
        ]);

        $response = $this->actingAs($this->admin)->getJson(route('business_partners.addresses', $partner));

        $response->assertOk()
            ->assertJsonCount(2)
            ->assertJsonFragment([
                'label' => 'Narogong – Plant',
                'address_type' => 'shipping',
            ])
            ->assertJsonFragment([
                'label' => 'Billing — Jl. No Label 2, Jakarta, Indonesia',
                'address_type' => 'billing',
            ]);
    }

    public function test_store_rejects_label_longer_than_100_characters(): void
    {
        $response = $this->actingAs($this->admin)->post(route('business_partners.store'), [
            'code' => 'CUST-ADDR-LBL-4',
            'name' => 'Long Label Customer',
            'partner_type' => 'customer',
            'status' => 'active',
            'addresses' => [
                [
                    'address_type' => 'shipping',
                    'address_line_1' => 'Jl. Long 1',
                    'city' => 'Bogor',
                    'country' => 'Indonesia',
                    'label' => str_repeat('a', 101),
                ],
            ],
        ]);

        $response->assertSessionHasErrors('addresses.0.label');
    }

    public function test_addresses_endpoint_keeps_existing_keys(): void
    {
        $partner = BusinessPartner::create([
            'code' => 'CUST-ADDR-LBL-5',
            'name' => 'Regression Keys Customer',
            'partner_type' => 'customer',
        ]);

        $address = BusinessPartnerAddress::create([
            'business_partner_id' => $partner->id,
            'address_type' => 'warehouse',
            'address_line_1' => 'Jl. Keys 1',
            'city' => 'Surabaya',
            'country' => 'Indonesia',
            'phone' => '031-1234567',
            'is_primary' => true,
        ]);

        $response = $this->actingAs($this->admin)->getJson(route('business_partners.addresses', $partner));

        $response->assertOk()
            ->assertJsonFragment([
                'id' => $address->id,
                'address_type' => 'warehouse',
                'full_address' => $address->full_address,
                'phone' => '031-1234567',
                'is_primary' => true,
            ]);
    }
}
