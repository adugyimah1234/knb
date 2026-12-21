<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_valuation_configs', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->json('ledger_account_ids');
            $table->foreignId('configured_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('inventory_valuation_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->date('reconciliation_date')->unique('inventory_recon_date_unique');
            $table->json('ledger_account_ids');
            $table->decimal('inventory_value', 16, 2);
            $table->decimal('ledger_balance', 16, 2);
            $table->decimal('variance', 16, 2);
            $table->decimal('unpriced_stock_quantity', 16, 3);
            $table->string('status', 16);
            $table->timestamp('computed_at');
            $table->timestamps();
            $table->index(['status', 'reconciliation_date'], 'inventory_recon_status_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_valuation_reconciliations');
        Schema::dropIfExists('inventory_valuation_configs');
    }
};
