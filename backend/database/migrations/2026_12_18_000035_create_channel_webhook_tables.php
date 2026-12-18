<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('channel_webhook_subscriptions')) {
            Schema::create('channel_webhook_subscriptions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sales_channel_id');
                $table->foreign('sales_channel_id', 'channel_webhook_subscription_channel_fk')
                    ->references('id')
                    ->on('sales_channels')
                    ->cascadeOnDelete();
                $table->text('url');
                $table->text('secret');
                $table->json('event_types');
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_delivered_at')->nullable();
                $table->timestamps();
                $table->index(['sales_channel_id', 'is_active'], 'channel_webhook_active_idx');
            });
        }

        if (! Schema::hasTable('channel_webhook_deliveries')) {
            Schema::create('channel_webhook_deliveries', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('channel_webhook_subscription_id');
                $table->foreign('channel_webhook_subscription_id', 'channel_webhook_sub_delivery_fk')
                    ->references('id')
                    ->on('channel_webhook_subscriptions')
                    ->cascadeOnDelete();
                $table->uuid('event_id');
                $table->string('event', 64);
                $table->json('payload');
                $table->unsignedSmallInteger('attempt_count')->default(0);
                $table->unsignedSmallInteger('response_status')->nullable();
                $table->text('response_body')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->timestamp('next_attempt_at')->nullable();
                $table->string('status', 24)->default('pending');
                $table->timestamps();
                $table->unique(['channel_webhook_subscription_id', 'event_id'], 'channel_webhook_event_unique');
                $table->index(['status', 'next_attempt_at'], 'channel_webhook_retry_idx');
            });
        }

        if (DB::getDriverName() === 'mysql') {
            $foreignKey = DB::selectOne(
                'SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
                ['channel_webhook_deliveries', 'channel_webhook_sub_delivery_fk'],
            );
            if (! $foreignKey) {
                Schema::table('channel_webhook_deliveries', function (Blueprint $table) {
                    $table->foreign('channel_webhook_subscription_id', 'channel_webhook_sub_delivery_fk')
                        ->references('id')
                        ->on('channel_webhook_subscriptions')
                        ->cascadeOnDelete();
                });
            }
        }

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
        Schema::dropIfExists('channel_webhook_deliveries');
        Schema::dropIfExists('channel_webhook_subscriptions');
    }
};
