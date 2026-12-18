<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_channels', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name');
            $table->string('channel_type', 24);
            $table->foreignId('store_location_id')->constrained()->restrictOnDelete();
            $table->foreignId('price_list_id')->nullable()->constrained()->nullOnDelete();
            $table->string('currency', 3)->default('GHS');
            $table->string('stock_allocation_rule', 32)->default('single_location');
            $table->decimal('safety_stock', 12, 3)->default(0);
            $table->longText('configuration')->nullable();
            $table->boolean('is_sandbox')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['channel_type', 'is_active'], 'sales_channels_type_active_idx');
        });

        Schema::create('channel_product', function (Blueprint $table) {
            $table->foreignId('sales_channel_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_published')->default(false);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['sales_channel_id', 'product_id'], 'channel_product_unique');
        });

        Schema::create('channel_customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_channel_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('external_customer_id', 128);
            $table->string('external_email')->nullable();
            $table->string('external_phone', 32)->nullable();
            $table->timestamps();
            $table->unique(['sales_channel_id', 'external_customer_id'], 'channel_external_customer_unique');
        });

        Schema::table('api_clients', function (Blueprint $table) {
            $table->foreignId('sales_channel_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('rate_limit_per_minute')->default(60);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('sales_channel_id')->nullable()->after('store_location_id')->constrained()->nullOnDelete();
            $table->string('external_order_id', 128)->nullable();
            $table->char('external_payload_hash', 64)->nullable();
            $table->string('carrier_name')->nullable();
            $table->string('carrier_tracking_number')->nullable();
            $table->unique(['sales_channel_id', 'external_order_id'], 'sales_channel_external_order_unique');
        });

        Schema::create('api_client_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('api_client_id')->nullable()->constrained()->nullOnDelete();
            $table->string('client_key_id')->nullable();
            $table->string('method', 8);
            $table->string('path', 255);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->ipAddress('ip_address')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['client_key_id', 'created_at'], 'api_client_requests_key_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_client_requests');
        Schema::table('sales', function (Blueprint $table) {
            $table->dropUnique('sales_channel_external_order_unique');
            $table->dropConstrainedForeignId('sales_channel_id');
            $table->dropColumn([
                'external_order_id',
                'external_payload_hash',
                'carrier_name',
                'carrier_tracking_number',
            ]);
        });
        Schema::table('api_clients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_channel_id');
            $table->dropColumn('rate_limit_per_minute');
        });
        Schema::dropIfExists('channel_customers');
        Schema::dropIfExists('channel_product');
        Schema::dropIfExists('sales_channels');
    }
};
