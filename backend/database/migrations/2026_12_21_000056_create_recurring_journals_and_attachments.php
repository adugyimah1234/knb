<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_journals', function (Blueprint $table) {
            $table->id();
            $table->string('name', 255);
            $table->text('description');
            $table->string('frequency', 16);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->date('next_run_on');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['is_active', 'next_run_on'], 'recurring_journals_due_idx');
        });

        Schema::create('recurring_journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recurring_journal_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ledger_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained()->nullOnDelete();
            $table->string('currency_code', 3)->default('GHS');
            $table->decimal('exchange_rate', 20, 8)->default(1);
            $table->decimal('debit', 14, 2)->default(0);
            $table->decimal('credit', 14, 2)->default(0);
            $table->string('description')->nullable();
            $table->timestamps();
            $table->index(['recurring_journal_id', 'id'], 'recurring_journal_lines_order_idx');
        });

        Schema::create('journal_entry_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained()->cascadeOnDelete();
            $table->string('original_name', 255);
            $table->string('storage_path', 512)->unique();
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['journal_entry_id', 'created_at'], 'journal_entry_attachments_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_entry_attachments');
        Schema::dropIfExists('recurring_journal_lines');
        Schema::dropIfExists('recurring_journals');
    }
};
