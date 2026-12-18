<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounting_posting_rules', function (Blueprint $table) {
            $table->id();
            $table->string('event_key', 64);
            $table->string('amount_key', 64);
            $table->string('side', 8);
            $table->foreignId('ledger_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['event_key', 'amount_key', 'side'], 'posting_rule_event_amount_side_unique');
            $table->index(['event_key', 'is_active']);
        });

        Schema::create('accounting_posting_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_key', 64);
            $table->string('source_type');
            $table->unsignedBigInteger('source_id');
            $table->date('occurred_on');
            $table->string('currency_code', 3)->default('GHS');
            $table->decimal('exchange_rate', 20, 8)->nullable();
            $table->json('amounts');
            $table->string('status', 16)->default('pending');
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->text('last_error')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->unique(['event_key', 'source_type', 'source_id'], 'accounting_event_source_unique');
            $table->index(['status', 'event_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_posting_events');
        Schema::dropIfExists('accounting_posting_rules');
    }
};
