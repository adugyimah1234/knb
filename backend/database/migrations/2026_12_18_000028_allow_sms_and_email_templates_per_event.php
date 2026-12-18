<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_templates', function (Blueprint $table) {
            $table->dropUnique('notification_templates_code_unique');
            $table->unique(['code', 'channel'], 'notification_template_code_channel_unique');
        });
    }

    public function down(): void
    {
        Schema::table('notification_templates', function (Blueprint $table) {
            $table->dropUnique('notification_template_code_channel_unique');
            $table->unique('code', 'notification_templates_code_unique');
        });
    }
};
