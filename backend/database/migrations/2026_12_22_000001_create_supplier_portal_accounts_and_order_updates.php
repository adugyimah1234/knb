<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_portal_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->string('invitation_token_hash')->nullable();
            $table->timestamp('invitation_expires_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });

        $existingSupplies = DB::table('purchase_orders')
            ->join('purchase_order_items', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')
            ->selectRaw('purchase_orders.supplier_id, purchase_order_items.product_id, purchase_order_items.product_variant_id, MIN(purchase_order_items.unit_cost) AS unit_cost')
            ->groupBy('purchase_orders.supplier_id', 'purchase_order_items.product_id', 'purchase_order_items.product_variant_id')
            ->get();
        foreach ($existingSupplies as $supply) {
            DB::table('supplier_products')->insertOrIgnore([
                'supplier_id' => $supply->supplier_id,
                'product_id' => $supply->product_id,
                'product_variant_id' => $supply->product_variant_id,
                'supplier_sku' => null,
                'unit_cost' => $supply->unit_cost,
                'minimum_order_quantity' => 1,
                'is_preferred' => false,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->string('supplier_response_status', 24)->default('pending');
            $table->text('supplier_response_note')->nullable();
            $table->date('supplier_expected_at')->nullable();
            $table->string('supplier_tracking_reference', 128)->nullable();
            $table->timestamp('supplier_shipped_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropColumn([
                'supplier_response_status',
                'supplier_response_note',
                'supplier_expected_at',
                'supplier_tracking_reference',
                'supplier_shipped_at',
            ]);
        });

        Schema::dropIfExists('supplier_portal_accounts');
    }
};
