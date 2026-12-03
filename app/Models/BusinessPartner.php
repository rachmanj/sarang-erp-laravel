<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BusinessPartner extends Model
{
    protected $fillable = [
        'code',
        'name',
        'partner_type',
        'status',
        'account_id',
        'default_currency_id',
        'default_sales_price_level',
        'registration_number',
        'tax_id',
        'website',
        'notes',
    ];

    protected $casts = [
        'partner_type' => 'string',
        'status' => 'string',
    ];

    protected $auditLogIgnore = ['updated_at', 'created_at'];

    protected $auditEntityType = 'business_partner';

    // Relationships
    public function account(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Accounting\Account::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(BusinessPartnerContact::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(BusinessPartnerAddress::class);
    }

    public function details(): HasMany
    {
        return $this->hasMany(BusinessPartnerDetail::class);
    }

    public function projects(): HasMany
    {
        return $this->hasMany(BusinessPartnerProject::class);
    }

    public function primaryContact(): HasOne
    {
        return $this->hasOne(BusinessPartnerContact::class)->where('is_primary', true);
    }

    public function primaryAddress(): HasOne
    {
        return $this->hasOne(BusinessPartnerAddress::class)->where('is_primary', true);
    }

    // Business relationships
    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    public function salesOrders(): HasMany
    {
        return $this->hasMany(SalesOrder::class);
    }

    public function deliveryOrders(): HasMany
    {
        return $this->hasMany(DeliveryOrder::class);
    }

    public function purchaseInvoices(): HasMany
    {
        return $this->hasMany(\App\Models\Accounting\PurchaseInvoice::class);
    }

    public function salesInvoices(): HasMany
    {
        return $this->hasMany(\App\Models\Accounting\SalesInvoice::class);
    }

    public function purchasePayments(): HasMany
    {
        return $this->hasMany(\App\Models\Accounting\PurchasePayment::class);
    }

    public function salesReceipts(): HasMany
    {
        return $this->hasMany(\App\Models\Accounting\SalesReceipt::class);
    }

    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceiptPO::class, 'business_partner_id');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    public function accountStatements(): HasMany
    {
        return $this->hasMany(\App\Models\Accounting\AccountStatement::class);
    }

    public function itemPriceLevels(): HasMany
    {
        return $this->hasMany(CustomerItemPriceLevel::class, 'business_partner_id');
    }

    public function apiKeys(): HasMany
    {
        return $this->hasMany(CustomerApiKey::class, 'business_partner_id');
    }

    // Scopes
    public function scopeCustomers($query)
    {
        return $query->where('partner_type', 'customer');
    }

    public function scopeSuppliers($query)
    {
        return $query->where('partner_type', 'supplier');
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeByType($query, $type)
    {
        return $query->where('partner_type', $type);
    }

    // Accessors
    public function getIsCustomerAttribute()
    {
        return $this->partner_type === 'customer';
    }

    public function getIsSupplierAttribute()
    {
        return $this->partner_type === 'supplier';
    }

    public function getDisplayNameAttribute()
    {
        return "{$this->code} - {$this->name}";
    }

    public function getDefaultShippingAddressAttribute()
    {
        $addr = $this->getAddressByType('shipping') ?? $this->getAddressByType('billing') ?? $this->primaryAddress;

        return $addr ? $addr->full_address : null;
    }

    public function getOfficeAddressAttribute()
    {
        return $this->getAddressByType('office') ?? $this->getAddressByType('registered') ?? $this->getAddressByType('billing') ?? $this->primaryAddress;
    }

    public function getDefaultOfficeAddressAttribute()
    {
        $addr = $this->officeAddress;

        return $addr ? $addr->full_address : null;
    }

    public function getBillingAddressAttribute()
    {
        // Invoices Bill To must use billing marked primary (is_primary=1), not the lowest-id billing row.
        $primaryBilling = $this->addresses()->where('address_type', 'billing')->where('is_primary', true)->first();
        if ($primaryBilling) {
            return $primaryBilling;
        }

        $firstBilling = $this->addresses()->where('address_type', 'billing')->orderBy('id')->first();
        if ($firstBilling) {
            return $firstBilling;
        }

        return $this->primaryAddress;
    }

    public function getDefaultBillingAddressAttribute()
    {
        $addr = $this->billingAddress;

        return $addr ? $addr->full_address : null;
    }

    public function getWarehouseAddressAttribute()
    {
        return $this->getAddressByType('warehouse') ?? $this->getAddressByType('shipping') ?? $this->primaryAddress;
    }

    public function getDefaultWarehouseAddressAttribute()
    {
        $addr = $this->warehouseAddress;

        return $addr ? $addr->full_address : null;
    }

    public function getPrimaryContactNameAttribute()
    {
        $contact = $this->primaryContact ?? $this->contacts()->first();
        $name = $contact?->name;

        return $name ? trim($name, " \t\n\r\0\x0B\"") : null;
    }

    public function getPrimaryContactPhoneAttribute()
    {
        $contact = $this->primaryContact ?? $this->contacts()->first();

        return $contact ? ($contact->mobile ?: $contact->phone) : null;
    }

    // Helper methods
    public function getContactByType($type)
    {
        return $this->contacts()->where('contact_type', $type)->first();
    }

    public function getAddressByType($type)
    {
        return $this->addresses()->where('address_type', $type)->first();
    }

    public function getDetailBySection($section, $field = null)
    {
        $query = $this->details()->where('section_type', $section);

        if ($field) {
            return $query->where('field_name', $field)->first();
        }

        return $query->get();
    }

    public function setDetail($section, $field, $value, $type = 'text')
    {
        return $this->details()->updateOrCreate(
            [
                'business_partner_id' => $this->id,
                'section_type' => $section,
                'field_name' => $field,
            ],
            [
                'field_value' => $value,
                'field_type' => $type,
            ]
        );
    }

    // Account management methods
    public function getDefaultAccount()
    {
        if ($this->partner_type === 'customer') {
            // Find Accounts Receivable account
            return \App\Models\Accounting\Account::where('code', 'like', '1100%')
                ->where('name', 'like', '%receivable%')
                ->first();
        } elseif ($this->partner_type === 'supplier') {
            // Find Accounts Payable account
            return \App\Models\Accounting\Account::where('code', 'like', '2100%')
                ->where('name', 'like', '%payable%')
                ->first();
        }

        return null;
    }

    public function getAccountOrDefault()
    {
        return $this->account ?? $this->getDefaultAccount();
    }

    public function getPaymentTermsDays()
    {
        $paymentTerms = $this->getDetailBySection('terms', 'payment_terms');

        if (! $paymentTerms) {
            return 30;
        }

        $termsMapping = [
            'immediate' => 0,
            'net_7' => 7,
            'net_14' => 14,
            'net_15' => 15,
            'net_30' => 30,
            'net_45' => 45,
            'net_60' => 60,
        ];

        $termValue = $paymentTerms->field_value;

        return $termsMapping[$termValue] ?? 30;
    }
}
