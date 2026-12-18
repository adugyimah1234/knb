<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->decimal('base_subtotal', 14, 2)->default(0);
            $table->decimal('base_tax_total', 14, 2)->default(0);
            $table->decimal('base_total', 14, 2)->default(0);
        });

        DB::table('sales')->update([
            'base_subtotal' => DB::raw('ROUND(subtotal * exchange_rate, 2)'),
            'base_tax_total' => DB::raw('ROUND(tax_total * exchange_rate, 2)'),
            'base_total' => DB::raw('ROUND(total * exchange_rate, 2)'),
        ]);
        DB::table('sale_payments')
            ->whereIn('sale_id', DB::table('sales')->select('id'))
            ->update([
                'currency_code' => DB::raw('(SELECT currency FROM sales WHERE sales.id = sale_payments.sale_id)'),
                'exchange_rate' => DB::raw('(SELECT exchange_rate FROM sales WHERE sales.id = sale_payments.sale_id)'),
                'amount_base' => DB::raw('ROUND(amount * (SELECT exchange_rate FROM sales WHERE sales.id = sale_payments.sale_id), 2)'),
            ]);
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn(['base_subtotal', 'base_tax_total', 'base_total']);
        });
    }
};
