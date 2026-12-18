<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_rules', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name');
            $table->string('category', 32);
            $table->string('calculation_type', 16);
            $table->decimal('amount', 14, 4);
            $table->string('basis', 24)->default('gross');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['is_active', 'effective_from', 'effective_to']);
        });

        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->date('period_start');
            $table->date('period_end');
            $table->date('pay_date');
            $table->string('frequency', 24);
            $table->string('currency_code', 3);
            $table->string('status', 16)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->foreign('currency_code', 'payroll_runs_currency_code_fk')
                ->references('code')->on('currencies')->restrictOnDelete();
            $table->index(['status', 'pay_date']);
        });

        Schema::create('payroll_run_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_profile_id')->constrained()->restrictOnDelete();
            $table->string('salary_currency', 3);
            $table->decimal('exchange_rate', 20, 8);
            $table->decimal('base_salary', 14, 2);
            $table->json('earnings');
            $table->decimal('gross_pay', 14, 2);
            $table->json('deductions');
            $table->decimal('total_deductions', 14, 2);
            $table->json('employer_contributions');
            $table->decimal('total_employer_contributions', 14, 2);
            $table->decimal('net_pay', 14, 2);
            $table->timestamps();
            $table->unique(['payroll_run_id', 'employee_profile_id']);
        });

        Schema::create('payroll_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_run_item_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('method', 24);
            $table->string('reference')->nullable();
            $table->string('currency_code', 3);
            $table->decimal('exchange_rate', 20, 8);
            $table->decimal('amount', 14, 2);
            $table->decimal('amount_base', 14, 2);
            $table->foreignId('paid_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('paid_at');
            $table->timestamps();
            $table->foreign('currency_code', 'payroll_payouts_currency_code_fk')
                ->references('code')->on('currencies')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_payouts');
        Schema::dropIfExists('payroll_run_items');
        Schema::dropIfExists('payroll_runs');
        Schema::dropIfExists('payroll_rules');
    }
};
