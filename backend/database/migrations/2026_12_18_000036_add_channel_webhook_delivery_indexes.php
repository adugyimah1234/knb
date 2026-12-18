<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('channel_webhook_deliveries', 'channel_webhook_event_unique')) {
            Schema::table('channel_webhook_deliveries', function (Blueprint $table) {
                $table->unique(
                    ['channel_webhook_subscription_id', 'event_id'],
                    'channel_webhook_event_unique',
                );
            });
        }

        if (! Schema::hasIndex('channel_webhook_deliveries', 'channel_webhook_retry_idx')) {
            Schema::table('channel_webhook_deliveries', function (Blueprint $table) {
                $table->index(['status', 'next_attempt_at'], 'channel_webhook_retry_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('channel_webhook_deliveries', 'channel_webhook_retry_idx')) {
            Schema::table('channel_webhook_deliveries', function (Blueprint $table) {
                $table->dropIndex('channel_webhook_retry_idx');
            });
        }

        if (Schema::hasIndex('channel_webhook_deliveries', 'channel_webhook_event_unique')) {
            Schema::table('channel_webhook_deliveries', function (Blueprint $table) {
                $table->dropUnique('channel_webhook_event_unique');
            });
        }
    }
};
