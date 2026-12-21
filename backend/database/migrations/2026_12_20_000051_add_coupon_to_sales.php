<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('coupon_id')->nullable()->after('customer_id')->constrained()->nullOnDelete();
        });

        Schema::table('carts', function (Blueprint $table) {
            $table->foreignId('shipping_zone_rate_id')->nullable()->after('shipping_method_code')->constrained('delivery_zone_rates')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('coupon_id');
        });

        Schema::table('carts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shipping_zone_rate_id');
        });
    }
};
