<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ledger_accounts', 'is_cash_equivalent')) {
            Schema::table('ledger_accounts', function (Blueprint $table) {
                $table->boolean('is_cash_equivalent')->default(false);
            });
        }

        if (! Schema::hasColumn('ledger_accounts', 'cash_flow_category')) {
            Schema::table('ledger_accounts', function (Blueprint $table) {
                $table->string('cash_flow_category', 16)->nullable();
            });
        }

        if (! Schema::hasColumn('bank_accounts', 'ledger_account_id')) {
            Schema::table('bank_accounts', function (Blueprint $table) {
                $table->foreignId('ledger_account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('bank_statement_imports')) {
            Schema::create('bank_statement_imports', function (Blueprint $table) {
                $table->id();
                $table->foreignId('bank_account_id')->constrained()->restrictOnDelete();
                $table->string('statement_reference', 255);
                $table->date('period_start');
                $table->date('period_end');
                $table->decimal('opening_balance', 14, 2);
                $table->decimal('closing_balance', 14, 2);
                $table->string('source_file_name')->nullable();
                $table->string('status', 16)->default('imported');
                $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('reconciled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reconciled_at')->nullable();
                $table->timestamps();
                $table->unique(['bank_account_id', 'statement_reference'], 'bank_statement_reference_unique');
            });
        }

        if (! Schema::hasIndex('bank_statement_imports', ['bank_account_id', 'period_start', 'period_end'])) {
            Schema::table('bank_statement_imports', function (Blueprint $table) {
                $table->index(
                    ['bank_account_id', 'period_start', 'period_end'],
                    'bank_stmt_import_account_period_idx',
                );
            });
        }

        if (! Schema::hasTable('bank_statement_lines')) {
            Schema::create('bank_statement_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('bank_statement_import_id')->constrained()->cascadeOnDelete();
                $table->date('transaction_date');
                $table->decimal('amount', 14, 2);
                $table->string('reference')->nullable();
                $table->text('description')->nullable();
                $table->foreignId('journal_entry_line_id')->nullable()->unique()->constrained()->restrictOnDelete();
                $table->timestamp('matched_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasIndex('bank_statement_lines', ['bank_statement_import_id', 'transaction_date'])) {
            Schema::table('bank_statement_lines', function (Blueprint $table) {
                $table->index(
                    ['bank_statement_import_id', 'transaction_date'],
                    'bank_stmt_line_import_date_idx',
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_lines');
        Schema::dropIfExists('bank_statement_imports');
        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ledger_account_id');
        });
        Schema::table('ledger_accounts', function (Blueprint $table) {
            $table->dropColumn(['is_cash_equivalent', 'cash_flow_category']);
        });
    }
};
