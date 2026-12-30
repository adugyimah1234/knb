<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_methods', function (Blueprint $table) {
            $table->string('fulfillment_type', 16)->default('delivery')->after('provider');
            $table->json('pickup_address')->nullable()->after('fulfillment_type');
        });
        Schema::table('carts', function (Blueprint $table) {
            $table->string('fulfillment_type', 16)->default('delivery')->after('currency');
            $table->date('requested_delivery_date')->nullable()->after('fulfillment_type');
        });
    }

    public function down(): void
    {
        Schema::table('delivery_methods', function (Blueprint $table) {
            $table->dropColumn(['fulfillment_type', 'pickup_address']);
        });
        Schema::table('carts', function (Blueprint $table) {
            $table->dropColumn(['fulfillment_type', 'requested_delivery_date']);
        });
    }
};
