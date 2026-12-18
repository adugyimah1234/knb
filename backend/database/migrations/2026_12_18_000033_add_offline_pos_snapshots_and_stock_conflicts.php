<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $missingSaleColumns = array_filter([
            'client_completed_at' => ! Schema::hasColumn('sales', 'client_completed_at'),
            'offline_synced_at' => ! Schema::hasColumn('sales', 'offline_synced_at'),
            'has_inventory_conflict' => ! Schema::hasColumn('sales', 'has_inventory_conflict'),
        ]);
        if ($missingSaleColumns !== []) {
            Schema::table('sales', function (Blueprint $table) use ($missingSaleColumns) {
                if (isset($missingSaleColumns['client_completed_at'])) {
                    $table->timestamp('client_completed_at')->nullable();
                }
                if (isset($missingSaleColumns['offline_synced_at'])) {
                    $table->timestamp('offline_synced_at')->nullable();
                }
                if (isset($missingSaleColumns['has_inventory_conflict'])) {
                    $table->boolean('has_inventory_conflict')->default(false);
                }
            });
        }

        if (! Schema::hasTable('pos_catalog_snapshots')) {
            Schema::create('pos_catalog_snapshots', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignId('store_location_id')->constrained()->restrictOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedInteger('product_count');
                $table->json('catalog');
                $table->timestamps();
                $table->index(['store_location_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('offline_stock_conflicts')) {
            Schema::create('offline_stock_conflicts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
                $table->foreignId('sale_item_id')->constrained()->cascadeOnDelete();
                $table->foreignId('product_id')->constrained()->restrictOnDelete();
                $table->foreignId('store_location_id')->constrained()->restrictOnDelete();
                $table->decimal('quantity_sold', 12, 3);
                $table->decimal('available_before', 12, 3);
                $table->decimal('shortfall', 12, 3);
                $table->string('status', 24)->default('open')->index();
                $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('resolved_at')->nullable();
                $table->text('resolution_note')->nullable();
                $table->timestamps();
                $table->index(
                    ['store_location_id', 'status', 'created_at'],
                    'offline_conflicts_loc_status_created_idx',
                );
            });
        } elseif (! Schema::hasIndex('offline_stock_conflicts', 'offline_conflicts_loc_status_created_idx')) {
            Schema::table('offline_stock_conflicts', function (Blueprint $table) {
                $table->index(
                    ['store_location_id', 'status', 'created_at'],
                    'offline_conflicts_loc_status_created_idx',
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_stock_conflicts');
        Schema::dropIfExists('pos_catalog_snapshots');
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn(['client_completed_at', 'offline_synced_at', 'has_inventory_conflict']);
        });
    }
};
