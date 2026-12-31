<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_partner_addresses', function (Blueprint $table) {
            $table->string('label', 100)->nullable()->after('address_type');
        });

        Schema::table('sales_orders', function (Blueprint $table) {
            $table->foreignId('business_partner_address_id')
                ->nullable()
                ->after('business_partner_id')
                ->constrained('business_partner_addresses')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('business_partner_address_id');
        });

        Schema::table('business_partner_addresses', function (Blueprint $table) {
            $table->dropColumn('label');
        });
    }
};
