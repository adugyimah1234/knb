<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_program_settings', function (Blueprint $table) {
            $table->decimal('redemption_points_per_base_currency', 12, 3)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('loyalty_program_settings', function (Blueprint $table) {
            $table->dropColumn('redemption_points_per_base_currency');
        });
    }
};
