<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->string('currency_code', 3);
            $table->decimal('rate_to_base', 20, 8);
            $table->timestamp('effective_at');
            $table->string('source', 32)->default('manual');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->foreign('currency_code', 'exchange_rates_currency_code_fk')
                ->references('code')->on('currencies')->restrictOnDelete();
            $table->unique(['currency_code', 'effective_at']);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->decimal('exchange_rate', 20, 8)->default(1)->after('currency');
        });

        Schema::table('sale_payments', function (Blueprint $table) {
            $table->string('currency_code', 3)->default('GHS')->after('amount');
            $table->decimal('exchange_rate', 20, 8)->default(1)->after('currency_code');
            $table->decimal('amount_base', 14, 2)->default(0)->after('exchange_rate');
        });

        DB::table('currencies')->updateOrInsert(
            ['code' => 'GHS'],
            [
                'name' => 'Ghanaian Cedi',
                'symbol' => 'GH₵',
                'decimal_places' => 2,
                'exchange_rate' => 1,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        if (! DB::table('currencies')->where('is_base', true)->exists()) {
            DB::table('currencies')->where('code', 'GHS')->update(['is_base' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('sale_payments', function (Blueprint $table) {
            $table->dropColumn(['currency_code', 'exchange_rate', 'amount_base']);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn('exchange_rate');
        });

        Schema::dropIfExists('exchange_rates');
    }
};
