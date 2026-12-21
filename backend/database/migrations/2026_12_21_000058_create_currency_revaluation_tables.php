<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('currency_revaluation_runs', function (Blueprint $table) {
            $table->id();
            $table->date('as_of')->unique('currency_reval_as_of_unique');
            $table->foreignId('fx_gain_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('fx_loss_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('currency_revaluation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('currency_revaluation_run_id')
                ->constrained('currency_revaluation_runs', 'id', 'currency_reval_items_run_fk')
                ->cascadeOnDelete();
            $table->foreignId('ledger_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->string('currency_code', 3);
            $table->decimal('exchange_rate', 20, 8);
            $table->decimal('foreign_balance', 14, 2);
            $table->decimal('previous_base_balance', 14, 2);
            $table->decimal('revalued_base_balance', 14, 2);
            $table->decimal('difference_base', 14, 2);
            $table->timestamps();
            $table->unique(
                ['currency_revaluation_run_id', 'ledger_account_id'],
                'currency_reval_items_run_account_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('currency_revaluation_items');
        Schema::dropIfExists('currency_revaluation_runs');
    }
};
