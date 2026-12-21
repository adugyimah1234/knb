<?php

namespace App\Jobs;

use App\Models\ChannelWebhookDelivery;
use App\Services\ChannelWebhookUrlPolicy;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Http\Client\ConnectionException;
use InvalidArgumentException;

class DeliverChannelWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $deliveryId)
    {
        $this->afterCommit = true;
    }

    public function handle(ChannelWebhookUrlPolicy $urlPolicy): void
    {
        $delivery = DB::transaction(function () {
            $record = ChannelWebhookDelivery::query()
                ->lockForUpdate()
                ->find($this->deliveryId);
            $record?->load('subscription');
            if (
                ! $record
                || ! $record->subscription
                || ! $record->subscription->is_active
                || $record->status === 'delivered'
                || ($record->status === 'sending' && $record->updated_at?->isAfter(now()->subMinutes(5)))
                || ($record->next_attempt_at && $record->next_attempt_at->isFuture())
            ) {
                return null;
            }
            $record->update([
                'status' => 'sending',
                'attempt_count' => $record->attempt_count + 1,
            ]);

            return $record->fresh()->load('subscription');
        });
        if (! $delivery || ! $delivery->subscription || ! $delivery->subscription->is_active) {
            return;
        }

        $body = json_encode($delivery->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $signature = hash_hmac('sha256', $body, $delivery->subscription->secret);

        try {
            $urlPolicy->assertSafe($delivery->subscription->url, true);
            $response = Http::timeout(10)
                ->withOptions(['allow_redirects' => false])
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'X-WC-Webhook-Topic' => $delivery->topic ?? $delivery->event,
                    'X-WC-Webhook-Event' => $delivery->event,
                    'X-WC-Webhook-ID' => (string) $delivery->event_id,
                    'X-WC-Webhook-Signature' => 'sha256='.$signature,
                    'X-KBMS-Event' => $delivery->event,
                    'X-KBMS-Event-Id' => $delivery->event_id,
                    'X-KBMS-Signature' => 'sha256='.$signature,
                ])
                ->withBody($body, 'application/json')
                ->post($delivery->subscription->url);
        } catch (ConnectionException) {
            $this->retryOrDeadLetter($delivery, null, 'Connection to webhook endpoint failed.');

            return;
        } catch (InvalidArgumentException $exception) {
            $delivery->update([
                'status' => 'dead_letter',
                'response_body' => $exception->getMessage(),
                'next_attempt_at' => null,
            ]);
            Log::warning('Channel webhook endpoint rejected by URL policy.', [
                'delivery_id' => $delivery->id,
                'subscription_id' => $delivery->channel_webhook_subscription_id,
            ]);

            return;
        }

        if ($response->successful()) {
            DB::transaction(function () use ($delivery, $response) {
                $delivery->update([
                    'status' => 'delivered',
                    'response_status' => $response->status(),
                    'response_body' => Str::limit($response->body(), 4000, ''),
                    'delivered_at' => now(),
                    'next_attempt_at' => null,
                ]);
                $delivery->subscription()->update(['last_delivered_at' => now()]);
            });

            return;
        }

        $retryable = $response->status() === 408 || $response->status() === 429 || $response->serverError();
        $this->retryOrDeadLetter(
            $delivery,
            $response->status(),
            Str::limit($response->body(), 4000, ''),
            $retryable,
        );
    }

    private function retryOrDeadLetter(
        ChannelWebhookDelivery $delivery,
        ?int $status,
        string $body,
        bool $retryable = true,
    ): void {
        $attempt = $delivery->attempt_count;
        $backoff = [10, 60, 300, 900, 3600, 14400, 43200, 86400];
        $canRetry = $retryable && $attempt < count($backoff);
        $delivery->update([
            'status' => $canRetry ? 'pending' : 'dead_letter',
            'response_status' => $status,
            'response_body' => $body,
            'next_attempt_at' => $canRetry ? now()->addSeconds($backoff[$attempt - 1]) : null,
        ]);

        if ($canRetry) {
            self::dispatch($delivery->id)->delay(now()->addSeconds($backoff[$attempt - 1]))->afterCommit();

            return;
        }

        Log::warning('Channel webhook moved to the dead-letter queue.', [
            'delivery_id' => $delivery->id,
            'subscription_id' => $delivery->channel_webhook_subscription_id,
            'response_status' => $status,
        ]);
    }
}
