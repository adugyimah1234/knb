<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cashier_shifts', function (Blueprint $table) {
            $table->foreignId('closed_by')->nullable()->after('cashier_id')->constrained('users')->nullOnDelete();
        });

        Schema::table('sale_payments', function (Blueprint $table) {
            $table->foreignId('cashier_shift_id')->nullable()->constrained('cashier_shifts')->nullOnDelete();
            $table->index(['cashier_shift_id', 'method'], 'sale_payment_shift_method_idx');
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->foreignId('cashier_shift_id')->nullable()->constrained('cashier_shifts')->nullOnDelete();
            $table->index(['cashier_shift_id', 'method', 'status'], 'refund_shift_method_status_idx');
        });

        Schema::table('cash_movements', function (Blueprint $table) {
            $table->foreignId('cash_account_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('cash_movements', function (Blueprint $table) {
            $table->foreignId('cash_account_id')->nullable(false)->change();
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->dropIndex('refund_shift_method_status_idx');
            $table->dropConstrainedForeignId('cashier_shift_id');
        });

        Schema::table('sale_payments', function (Blueprint $table) {
            $table->dropIndex('sale_payment_shift_method_idx');
            $table->dropConstrainedForeignId('cashier_shift_id');
        });

        Schema::table('cashier_shifts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('closed_by');
        });
    }
};
