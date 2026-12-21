<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sale_returns', 'completed_at')) {
            Schema::table('sale_returns', function (Blueprint $table) {
                $table->timestamp('completed_at')->nullable();
                $table->index(['status', 'completed_at'], 'sale_returns_status_completed_idx');
            });
        }

        DB::table('sale_returns')
            ->where('status', 'completed')
            ->whereNull('completed_at')
            ->update(['completed_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('sale_returns', 'completed_at')) {
            Schema::table('sale_returns', function (Blueprint $table) {
                $table->dropIndex('sale_returns_status_completed_idx');
                $table->dropColumn('completed_at');
            });
        }
    }
};
