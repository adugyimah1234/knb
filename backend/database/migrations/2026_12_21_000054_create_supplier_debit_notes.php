<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_debit_notes', function (Blueprint $table) {
            $table->id();
            $table->string('debit_note_number', 64)->unique();
            $table->string('supplier_reference', 128);
            $table->foreignId('supplier_bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('counter_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->string('currency_code', 3);
            $table->decimal('exchange_rate', 20, 8);
            $table->decimal('amount', 14, 2);
            $table->date('issued_on');
            $table->text('reason');
            $table->string('status', 16)->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['supplier_bill_id', 'supplier_reference'], 'supplier_debit_note_ref_unique');
            $table->index(['supplier_bill_id', 'status'], 'supplier_debit_note_bill_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_debit_notes');
    }
};
