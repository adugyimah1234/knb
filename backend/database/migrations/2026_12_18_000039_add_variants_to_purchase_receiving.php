<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'purchase_order_items' => 'purchase_order_item_variant_fk',
            'purchase_receipt_items' => 'purchase_receipt_item_variant_fk',
        ] as $tableName => $foreignKeyName) {
            if (! Schema::hasColumn($tableName, 'product_variant_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->unsignedBigInteger('product_variant_id')->nullable()->after('product_id');
                });
            }

            $variantForeignKey = collect(Schema::getForeignKeys($tableName))
                ->first(fn (array $foreignKey) => in_array('product_variant_id', $foreignKey['columns'], true));
            if ($variantForeignKey && $variantForeignKey['name'] !== $foreignKeyName) {
                Schema::table($tableName, function (Blueprint $table) use ($variantForeignKey) {
                    $table->dropForeign($variantForeignKey['name']);
                });
                $variantForeignKey = null;
            }
            if (! $variantForeignKey) {
                Schema::table($tableName, function (Blueprint $table) use ($foreignKeyName) {
                    $table->foreign('product_variant_id', $foreignKeyName)
                        ->references('id')
                        ->on('product_variants')
                        ->restrictOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['purchase_receipt_items', 'purchase_order_items'] as $tableName) {
            if (Schema::hasColumn($tableName, 'product_variant_id')) {
                $variantForeignKey = collect(Schema::getForeignKeys($tableName))
                    ->first(fn (array $foreignKey) => in_array('product_variant_id', $foreignKey['columns'], true));
                Schema::table($tableName, function (Blueprint $table) use ($variantForeignKey) {
                    if ($variantForeignKey) {
                        $table->dropForeign($variantForeignKey['name']);
                    }
                    $table->dropColumn('product_variant_id');
                });
            }
        }
    }
};
