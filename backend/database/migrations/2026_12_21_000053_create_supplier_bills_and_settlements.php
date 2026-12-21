<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_bills', function (Blueprint $table) {
            $table->id();
            $table->string('bill_number', 64)->unique();
            $table->string('supplier_invoice_number', 128);
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->date('bill_date');
            $table->date('due_date');
            $table->string('currency_code', 3);
            $table->decimal('exchange_rate', 20, 8);
            $table->decimal('subtotal', 14, 2);
            $table->decimal('tax_total', 14, 2)->default(0);
            $table->decimal('total', 14, 2);
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['supplier_id', 'supplier_invoice_number'], 'supplier_invoice_unique');
            $table->index(['status', 'due_date'], 'supplier_bill_status_due_idx');
        });

        Schema::create('supplier_bill_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_receipt_item_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_cost', 14, 2);
            $table->decimal('subtotal', 14, 2);
            $table->timestamps();
            $table->unique(['supplier_bill_id', 'purchase_receipt_item_id'], 'supplier_bill_receipt_line_unique');
            $table->index('purchase_receipt_item_id', 'supplier_bill_receipt_lookup_idx');
        });

        Schema::create('supplier_bill_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('ledger_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('settled_on');
            $table->string('method', 24);
            $table->string('reference', 128)->nullable();
            $table->decimal('amount', 14, 2);
            $table->decimal('amount_base', 14, 2);
            $table->string('status', 16)->default('completed');
            $table->timestamps();
            $table->unique('reference', 'supplier_settlement_reference_unique');
            $table->index(['supplier_bill_id', 'settled_on'], 'supplier_settlement_bill_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_bill_settlements');
        Schema::dropIfExists('supplier_bill_lines');
        Schema::dropIfExists('supplier_bills');
    }
};
