<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->decimal('unit_cost_snapshot', 14, 4)->nullable();
        });

        Schema::table('inventory_transfer_items', function (Blueprint $table) {
            $table->decimal('unit_cost_snapshot', 14, 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('inventory_transfer_items', function (Blueprint $table) {
            $table->dropColumn('unit_cost_snapshot');
        });

        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->dropColumn('unit_cost_snapshot');
        });
    }
};
