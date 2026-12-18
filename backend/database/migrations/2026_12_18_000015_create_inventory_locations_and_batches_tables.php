<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('location_stock', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->decimal('stock', 12, 3)->default(0);
            $table->decimal('reserved_stock', 12, 3)->default(0);
            $table->decimal('reorder_level', 12, 3)->default(0);
            $table->timestamps();
            $table->unique(['store_location_id', 'product_id', 'product_variant_id'], 'location_stock_unique');
        });

        Schema::create('product_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('purchase_order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('batch_number');
            $table->string('serial_number')->nullable();
            $table->date('manufactured_at')->nullable();
            $table->date('expires_at')->nullable()->index();
            $table->decimal('quantity', 12, 3)->default(0);
            $table->decimal('cost_price', 12, 2)->default(0);
            $table->timestamps();
            $table->unique(['product_id', 'batch_number']);
        });

        Schema::create('stock_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_location_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('reference_type');
            $table->unsignedBigInteger('reference_id');
            $table->decimal('quantity', 12, 3);
            $table->timestamp('expires_at')->nullable();
            $table->string('status', 24)->default('reserved');
            $table->timestamps();
            $table->index(['reference_type', 'reference_id']);
            $table->index(['product_id', 'status']);
        });

        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_location_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('count_number')->unique();
            $table->string('status', 24)->default('draft');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_count_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_count_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('system_quantity', 12, 3);
            $table->decimal('counted_quantity', 12, 3);
            $table->decimal('difference', 12, 3);
            $table->text('note')->nullable();
            $table->timestamps();
        });

        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->foreignId('store_location_id')->nullable()->after('product_id')->constrained()->nullOnDelete();
            $table->foreignId('product_variant_id')->nullable()->after('store_location_id')->constrained()->nullOnDelete();
            $table->foreignId('product_batch_id')->nullable()->after('product_variant_id')->constrained('product_batches')->nullOnDelete();
            $table->decimal('running_balance', 12, 3)->nullable();
            $table->string('correlation_id', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->dropIndex(['correlation_id']);
            $table->dropConstrainedForeignId('store_location_id');
            $table->dropConstrainedForeignId('product_variant_id');
            $table->dropConstrainedForeignId('product_batch_id');
            $table->dropColumn(['running_balance', 'correlation_id']);
        });
        Schema::dropIfExists('stock_count_items');
        Schema::dropIfExists('stock_counts');
        Schema::dropIfExists('stock_reservations');
        Schema::dropIfExists('product_batches');
        Schema::dropIfExists('location_stock');
    }
};
