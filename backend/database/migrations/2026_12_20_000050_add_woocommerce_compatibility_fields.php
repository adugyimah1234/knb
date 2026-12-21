<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('status', 24)->default('publish')->after('slug');
            $table->string('product_type', 24)->default('simple')->after('status');
            $table->decimal('regular_price', 12, 2)->nullable()->after('price');
            $table->decimal('sale_price', 12, 2)->nullable()->after('regular_price');
            $table->timestamp('sale_starts_at')->nullable();
            $table->timestamp('sale_ends_at')->nullable();
            $table->boolean('manage_stock')->default(true);
            $table->string('stock_status', 24)->default('instock');
            $table->decimal('low_stock_amount', 12, 3)->nullable();
            $table->boolean('backorders')->default(false);
            $table->boolean('sold_individually')->default(false);
            $table->string('tax_status', 24)->default('taxable');
            $table->string('tax_class', 64)->nullable();
            $table->string('catalog_visibility', 24)->default('visible');
            $table->boolean('virtual')->default(false);
            $table->boolean('downloadable')->default(false);
            $table->unsignedInteger('download_limit')->nullable();
            $table->unsignedInteger('download_expiry')->nullable();
            $table->decimal('length', 12, 3)->nullable();
            $table->decimal('width', 12, 3)->nullable();
            $table->decimal('height', 12, 3)->nullable();
            $table->string('shipping_class', 64)->nullable();
            $table->text('purchase_note')->nullable();
            $table->string('external_url')->nullable();
            $table->string('button_text')->nullable();
            $table->json('meta_data')->nullable();
        });

        Schema::table('carts', function (Blueprint $table) {
            $table->uuid('cart_token')->nullable()->unique()->after('session_token');
            $table->json('billing_address')->nullable();
            $table->json('shipping_address')->nullable();
            $table->foreignId('coupon_id')->nullable()->constrained()->nullOnDelete();
            $table->string('shipping_method_code')->nullable();
            $table->decimal('shipping_total', 12, 2)->default(0);
            $table->decimal('discount_total', 12, 2)->default(0);
        });

        Schema::create('sale_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->string('address_type', 24);
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('company')->nullable();
            $table->string('address_line_1')->nullable();
            $table->string('address_line_2')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('postcode')->nullable();
            $table->string('country', 2)->nullable();
            $table->string('email', 320)->nullable();
            $table->string('phone', 100)->nullable();
            $table->timestamps();
            $table->unique(['sale_id', 'address_type']);
        });

        Schema::create('sale_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_customer_note')->default(false);
            $table->text('note');
            $table->timestamps();
        });

        Schema::table('channel_webhook_deliveries', function (Blueprint $table) {
            $table->string('topic', 64)->nullable()->after('event');
        });
    }

    public function down(): void
    {
        Schema::table('channel_webhook_deliveries', fn (Blueprint $table) => $table->dropColumn('topic'));
        Schema::dropIfExists('sale_notes');
        Schema::dropIfExists('sale_addresses');
        Schema::table('carts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('coupon_id');
            $table->dropColumn([
                'cart_token', 'billing_address', 'shipping_address',
                'shipping_method_code', 'shipping_total', 'discount_total',
            ]);
        });
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn([
                'status', 'product_type', 'regular_price', 'sale_price',
                'sale_starts_at', 'sale_ends_at', 'manage_stock', 'stock_status',
                'low_stock_amount', 'backorders', 'sold_individually', 'tax_status',
                'tax_class', 'catalog_visibility', 'virtual', 'downloadable',
                'download_limit', 'download_expiry', 'length', 'width', 'height',
                'shipping_class', 'purchase_note', 'external_url', 'button_text', 'meta_data',
            ]);
        });
    }
};
