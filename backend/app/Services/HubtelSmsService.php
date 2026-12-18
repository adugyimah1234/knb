<?php

namespace App\Services;

use App\Models\OutboundNotification;
use App\Models\ProviderIntegration;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class HubtelSmsService
{
    public function sendTestMessage(
        ProviderIntegration $integration,
        User $actor,
        string $recipient,
        string $content,
    ): OutboundNotification {
        if ($integration->category !== 'sms' || $integration->driver !== 'hubtel_sms' || ! $integration->is_enabled) {
            throw new RuntimeException('An enabled Hubtel SMS integration is required.');
        }

        $credentials = $integration->credentials ?? [];
        $senderId = $integration->configuration['sender_id'] ?? null;
        if (empty($credentials['client_id']) || empty($credentials['client_secret']) || empty($senderId)) {
            throw new RuntimeException('Hubtel SMS credentials and an approved sender ID must be configured.');
        }

        $recipient = ltrim($recipient, '+');
        $notification = OutboundNotification::create([
            'uuid' => (string) Str::uuid(),
            'notifiable_type' => User::class,
            'notifiable_id' => $actor->id,
            'channel' => 'sms',
            'provider_integration_id' => $integration->id,
            'type' => 'test_message',
            'recipient' => $recipient,
            'data' => ['content' => $content],
            'attempt_count' => 1,
            'status' => 'queued',
        ]);

        try {
            $result = $this->submit($integration, $recipient, $content);
            $notification->update([
                'provider_message_id' => $result['messageId'],
                'sent_at' => now(),
                'status' => 'sent',
                'error' => null,
            ]);

            return $notification->refresh();
        } catch (Throwable $exception) {
            $notification->update([
                'status' => 'failed',
                'error' => 'SMS provider request failed.',
            ]);
            throw $exception;
        }
    }

    public function sendQueuedNotification(OutboundNotification $notification): void
    {
        $notification->refresh();
        if ($notification->status === 'sent') {
            return;
        }

        $integration = $notification->providerIntegration;
        $credentials = $integration?->credentials ?? [];
        $senderId = $integration?->configuration['sender_id'] ?? null;
        $content = $notification->data['content'] ?? null;
        if (
            ! $integration
            || $integration->category !== 'sms'
            || $integration->driver !== 'hubtel_sms'
            || ! $integration->is_enabled
            || empty($credentials['client_id'])
            || empty($credentials['client_secret'])
            || empty($senderId)
            || empty($notification->recipient)
            || ! is_string($content)
            || $content === ''
        ) {
            throw new RuntimeException('The queued SMS notification has incomplete provider configuration or content.');
        }

        $notification->update([
            'attempt_count' => $notification->attempt_count + 1,
            'status' => 'sending',
            'error' => null,
        ]);

        try {
            $result = $this->submit($integration, $notification->recipient, $content);
            $notification->update([
                'provider_message_id' => $result['messageId'],
                'sent_at' => now(),
                'status' => 'sent',
                'error' => null,
            ]);
        } catch (Throwable $exception) {
            $notification->update([
                'status' => 'queued',
                'error' => 'SMS provider request failed; delivery will be retried.',
            ]);
            throw $exception;
        }
    }

    public function refreshDeliveryStatus(OutboundNotification $notification): OutboundNotification
    {
        $notification->refresh();
        if ($notification->channel !== 'sms') {
            throw new RuntimeException('Delivery status refresh is available for SMS notifications only.');
        }
        if (! $notification->provider_message_id) {
            throw new RuntimeException('This notification has no provider message ID.');
        }

        $integration = $notification->providerIntegration;
        $credentials = $integration?->credentials ?? [];
        if (
            ! $integration
            || $integration->category !== 'sms'
            || $integration->driver !== 'hubtel_sms'
            || empty($credentials['client_id'])
            || empty($credentials['client_secret'])
        ) {
            throw new RuntimeException('The Hubtel SMS provider integration is missing or incomplete.');
        }

        $baseUrl = $integration->is_test_mode
            ? 'https://developers.hubtel.com/sandbox/v1/sms'
            : 'https://sms.hubtel.com';
        $response = Http::withBasicAuth($credentials['client_id'], $credentials['client_secret'])
            ->acceptJson()
            ->timeout(20)
            ->get(rtrim($baseUrl, '/').'/v1/messages/'.rawurlencode($notification->provider_message_id))
            ->throw()
            ->json();

        $payload = $response['data'] ?? $response;
        $providerStatus = $payload['deliveryStatus']
            ?? $payload['status']
            ?? $payload['Status']
            ?? $response['statusDescription']
            ?? 'unknown';
        $normalized = $this->normalizeDeliveryStatus((string) $providerStatus);
        $data = $notification->data ?? [];
        $data['delivery_status'] = $normalized;
        $data['delivery_status_raw'] = (string) $providerStatus;
        $data['delivery_status_checked_at'] = now()->toIso8601String();
        $data['delivery_status_provider_response'] = $payload;

        $notification->update([
            'data' => $data,
            'error' => $normalized === 'failed'
                ? ('SMS provider delivery failed: '.($payload['statusDescription'] ?? $providerStatus))
                : null,
        ]);

        return $notification->refresh();
    }

    private function submit(ProviderIntegration $integration, string $recipient, string $content): array
    {
        $credentials = $integration->credentials ?? [];
        $senderId = $integration->configuration['sender_id'] ?? null;
        if (empty($credentials['client_id']) || empty($credentials['client_secret']) || empty($senderId)) {
            throw new RuntimeException('Hubtel SMS credentials and an approved sender ID must be configured.');
        }

        $baseUrl = $integration->is_test_mode
            ? 'https://developers.hubtel.com/sandbox/v1/sms'
            : 'https://sms.hubtel.com';
        $result = Http::withBasicAuth($credentials['client_id'], $credentials['client_secret'])
            ->acceptJson()
            ->asJson()
            ->timeout(20)
            ->post(rtrim($baseUrl, '/').'/v1/messages/send', [
                'From' => $senderId,
                'To' => $recipient,
                'Content' => $content,
            ])
            ->throw()
            ->json();

        if (($result['status'] ?? null) !== 0 || empty($result['messageId'])) {
            throw new RuntimeException('Hubtel did not accept the SMS: '.($result['statusDescription'] ?? 'unknown provider response'));
        }

        return $result;
    }

    private function normalizeDeliveryStatus(string $status): string
    {
        $status = strtolower(trim($status));

        return match (true) {
            str_contains($status, 'deliver') || in_array($status, ['success', 'successful'], true) => 'delivered',
            str_contains($status, 'fail') || str_contains($status, 'reject') || str_contains($status, 'expire') || str_contains($status, 'invalid') => 'failed',
            default => 'pending',
        };
    }
}
