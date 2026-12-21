<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixed_assets', function (Blueprint $table) {
            $table->id();
            $table->string('asset_number', 64)->unique();
            $table->string('name');
            $table->string('category')->nullable();
            $table->date('acquisition_date');
            $table->decimal('cost', 14, 2);
            $table->decimal('residual_value', 14, 2)->default(0);
            $table->unsignedSmallInteger('useful_life_months');
            $table->string('depreciation_method', 24);
            $table->decimal('reducing_balance_rate', 10, 8)->nullable();
            $table->string('currency_code', 3);
            $table->decimal('exchange_rate', 20, 8);
            $table->foreignId('fixed_asset_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('accumulated_depreciation_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('depreciation_expense_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('funding_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('disposal_proceeds_account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('disposal_gain_account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('disposal_loss_account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('accumulated_depreciation', 14, 2)->default(0);
            $table->date('last_depreciated_on')->nullable();
            $table->string('status', 16)->default('draft');
            $table->foreignId('acquisition_journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('disposal_journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->date('disposed_on')->nullable();
            $table->decimal('disposal_proceeds', 14, 2)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'acquisition_date'], 'fixed_asset_status_acq_idx');
        });

        Schema::create('fixed_asset_depreciation_runs', function (Blueprint $table) {
            $table->id();
            $table->date('period_end')->unique();
            $table->string('status', 16)->default('posted');
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('fixed_asset_depreciation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fixed_asset_depreciation_run_id')
                ->constrained('fixed_asset_depreciation_runs', 'id', 'fa_depr_item_run_fk')
                ->restrictOnDelete();
            $table->foreignId('fixed_asset_id')->constrained()->restrictOnDelete();
            $table->date('period_end');
            $table->decimal('depreciation_amount', 14, 2);
            $table->decimal('accumulated_before', 14, 2);
            $table->decimal('accumulated_after', 14, 2);
            $table->timestamps();
            $table->unique(['fixed_asset_id', 'period_end'], 'fixed_asset_period_depreciation_unique');
            $table->index('fixed_asset_depreciation_run_id', 'fixed_asset_depr_run_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixed_asset_depreciation_items');
        Schema::dropIfExists('fixed_asset_depreciation_runs');
        Schema::dropIfExists('fixed_assets');
    }
};
