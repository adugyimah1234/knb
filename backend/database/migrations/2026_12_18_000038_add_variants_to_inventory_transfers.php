<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('inventory_transfer_items', 'product_variant_id')) {
            Schema::table('inventory_transfer_items', function (Blueprint $table) {
                $table->unsignedBigInteger('product_variant_id')->nullable()->after('product_id');
                $table->foreign('product_variant_id', 'inventory_transfer_item_variant_fk')
                    ->references('id')
                    ->on('product_variants')
                    ->restrictOnDelete();
            });
        }

        if (
            Schema::hasIndex('inventory_transfer_items', 'inventory_transfer_items_inventory_transfer_id_product_id_unique')
            && ! Schema::hasIndex('inventory_transfer_items', 'inventory_transfer_items_transfer_id_index')
        ) {
            Schema::table('inventory_transfer_items', function (Blueprint $table) {
                $table->index('inventory_transfer_id', 'inventory_transfer_items_transfer_id_index');
            });
        }

        if (Schema::hasIndex('inventory_transfer_items', 'inventory_transfer_items_inventory_transfer_id_product_id_unique')) {
            Schema::table('inventory_transfer_items', function (Blueprint $table) {
                $table->dropUnique('inventory_transfer_items_inventory_transfer_id_product_id_unique');
            });
        }
        if (! Schema::hasIndex('inventory_transfer_items', 'inventory_transfer_item_variant_unique')) {
            Schema::table('inventory_transfer_items', function (Blueprint $table) {
                $table->unique(
                    ['inventory_transfer_id', 'product_id', 'product_variant_id'],
                    'inventory_transfer_item_variant_unique',
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('inventory_transfer_items', 'inventory_transfer_item_variant_unique')) {
            Schema::table('inventory_transfer_items', function (Blueprint $table) {
                $table->dropUnique('inventory_transfer_item_variant_unique');
            });
        }
        if (Schema::hasColumn('inventory_transfer_items', 'product_variant_id')) {
            Schema::table('inventory_transfer_items', function (Blueprint $table) {
                $table->dropForeign('inventory_transfer_item_variant_fk');
                $table->dropColumn('product_variant_id');
                $table->unique(['inventory_transfer_id', 'product_id']);
            });
        }
        if (Schema::hasIndex('inventory_transfer_items', 'inventory_transfer_items_transfer_id_index')) {
            Schema::table('inventory_transfer_items', function (Blueprint $table) {
                $table->dropIndex('inventory_transfer_items_transfer_id_index');
            });
        }
    }
};
