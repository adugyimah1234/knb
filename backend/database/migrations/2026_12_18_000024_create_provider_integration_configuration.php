<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_integrations', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->string('category', 24);
            $table->string('driver', 48);
            $table->longText('credentials')->nullable();
            $table->json('configuration')->nullable();
            $table->boolean('is_test_mode')->default(true);
            $table->boolean('is_enabled')->default(false);
            $table->boolean('is_default')->default(false);
            $table->string('connection_status', 24)->default('not_tested');
            $table->timestamp('last_tested_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->index(['category', 'is_enabled', 'is_default']);
        });

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->foreignId('provider_integration_id')->nullable()->after('provider_account')->constrained()->nullOnDelete();
        });

        Schema::table('payment_transactions', function (Blueprint $table) {
            $table->foreignId('provider_integration_id')->nullable()->after('payment_method_id')->constrained()->nullOnDelete();
            $table->string('checkout_url')->nullable();
            $table->string('provider_transaction_id')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unique(['provider_integration_id', 'provider_reference'], 'payment_provider_reference_unique');
        });

        Schema::table('payment_webhooks', function (Blueprint $table) {
            $table->foreignId('provider_integration_id')->nullable()->after('provider')->constrained()->nullOnDelete();
            $table->string('event_key', 191)->nullable();
            $table->unique(['provider_integration_id', 'event_key'], 'payment_webhook_event_unique');
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->foreignId('provider_integration_id')->nullable()->after('channel')->constrained()->nullOnDelete();
            $table->string('provider_message_id')->nullable()->index();
            $table->unsignedSmallInteger('attempt_count')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('provider_integration_id');
            $table->dropIndex(['provider_message_id']);
            $table->dropColumn(['provider_message_id', 'attempt_count']);
        });

        Schema::table('payment_webhooks', function (Blueprint $table) {
            $table->dropUnique('payment_webhook_event_unique');
            $table->dropConstrainedForeignId('provider_integration_id');
            $table->dropColumn('event_key');
        });

        Schema::table('payment_transactions', function (Blueprint $table) {
            $table->dropUnique('payment_provider_reference_unique');
            $table->dropConstrainedForeignId('provider_integration_id');
            $table->dropColumn(['checkout_url', 'provider_transaction_id', 'expires_at']);
        });

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropConstrainedForeignId('provider_integration_id');
        });

        Schema::dropIfExists('provider_integrations');
    }
};
