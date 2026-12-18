<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $missingVariantColumns = array_filter([
            'stock' => ! Schema::hasColumn('product_variants', 'stock'),
            'reorder_level' => ! Schema::hasColumn('product_variants', 'reorder_level'),
        ]);
        if ($missingVariantColumns !== []) {
            Schema::table('product_variants', function (Blueprint $table) use ($missingVariantColumns) {
                if (isset($missingVariantColumns['stock'])) {
                    $table->decimal('stock', 12, 3)->default(0);
                }
                if (isset($missingVariantColumns['reorder_level'])) {
                    $table->decimal('reorder_level', 12, 3)->default(0);
                }
            });
        }

        if (! Schema::hasColumn('sale_items', 'product_variant_id')) {
            Schema::table('sale_items', function (Blueprint $table) {
                $table->unsignedBigInteger('product_variant_id')->nullable()->after('product_id');
                $table->foreign('product_variant_id', 'sale_items_variant_fk')
                    ->references('id')
                    ->on('product_variants')
                    ->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('offline_stock_conflicts', 'product_variant_id')) {
            Schema::table('offline_stock_conflicts', function (Blueprint $table) {
                $table->unsignedBigInteger('product_variant_id')->nullable()->after('product_id');
                $table->foreign('product_variant_id', 'offline_conflict_variant_fk')
                    ->references('id')
                    ->on('product_variants')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('offline_stock_conflicts', 'product_variant_id')) {
            Schema::table('offline_stock_conflicts', function (Blueprint $table) {
                $table->dropForeign('offline_conflict_variant_fk');
                $table->dropColumn('product_variant_id');
            });
        }
        if (Schema::hasColumn('sale_items', 'product_variant_id')) {
            Schema::table('sale_items', function (Blueprint $table) {
                $table->dropForeign('sale_items_variant_fk');
                $table->dropColumn('product_variant_id');
            });
        }
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn(['stock', 'reorder_level']);
        });
    }
};
