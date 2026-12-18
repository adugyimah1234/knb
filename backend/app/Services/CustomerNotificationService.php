<?php

namespace App\Services;

use App\Jobs\SendCustomerNotification;
use App\Models\NotificationTemplate;
use App\Models\OutboundNotification;
use App\Models\ProviderIntegration;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CustomerNotificationService
{
    public const TEMPLATE_CODES = [
        'marketplace_order_created',
        'payment_confirmed',
        'delivery_packed',
        'delivery_out_for_delivery',
        'delivery_delivered',
    ];

    public const TEMPLATE_VARIABLES = [
        'sale_number',
        'customer_name',
        'total',
        'currency',
        'delivery_status',
    ];

    public function queueSaleEvent(Sale $sale, string $event): array
    {
        if (! in_array($event, self::TEMPLATE_CODES, true)) {
            throw new RuntimeException('Unsupported customer notification event.');
        }

        $variables = $this->saleVariables($sale);
        $notifications = [];
        foreach (['sms', 'email'] as $channel) {
            $recipient = $channel === 'sms'
                ? ($sale->customer_phone ?: $sale->customer?->phone)
                : ($sale->customer_email ?: $sale->customer?->email);
            if ($channel === 'sms' && $recipient !== null) {
                $recipient = ltrim(trim($recipient), '+');
            }
            if (! $recipient) {
                continue;
            }

            $template = NotificationTemplate::query()
                ->where('code', $event)
                ->where('channel', $channel)
                ->where('is_active', true)
                ->first();
            $integration = $this->activeIntegration($channel);
            $rendered = $this->renderTemplate($template, $variables);
            $error = $rendered['error'] ?? $this->configurationError(
                $channel,
                $recipient,
                $template,
                $integration,
                $rendered['content'],
                $rendered['subject'],
            );

            $notification = OutboundNotification::create([
                'uuid' => (string) Str::uuid(),
                'notifiable_type' => Sale::class,
                'notifiable_id' => $sale->id,
                'channel' => $channel,
                'provider_integration_id' => $integration?->id,
                'type' => $event,
                'recipient' => $recipient,
                'data' => [
                    'subject' => $rendered['subject'],
                    'content' => $rendered['content'],
                    'variables' => $variables,
                ],
                'status' => $error === null ? 'queued' : 'failed',
                'error' => $error,
            ]);
            $notifications[] = $notification;

            if ($error !== null) {
                Log::warning('Customer notification was not queued.', [
                    'notification_id' => $notification->id,
                    'sale_id' => $sale->id,
                    'channel' => $channel,
                    'reason' => $error,
                ]);
                continue;
            }

            DB::afterCommit(static fn () => SendCustomerNotification::dispatch($notification->id));
        }

        return $notifications;
    }

    public function retry(OutboundNotification $notification): OutboundNotification
    {
        if (! in_array($notification->channel, ['sms', 'email'], true) || $notification->status !== 'failed') {
            throw ValidationException::withMessages([
                'notification' => ['Only failed SMS or email notifications can be retried.'],
            ]);
        }

        $template = NotificationTemplate::query()
            ->where('code', $notification->type)
            ->where('channel', $notification->channel)
            ->where('is_active', true)
            ->first();
        $integration = $this->activeIntegration($notification->channel);
        $variables = $notification->data['variables'] ?? [];
        $rendered = $this->renderTemplate($template, $variables);
        $error = $rendered['error'] ?? $this->configurationError(
            $notification->channel,
            $notification->recipient,
            $template,
            $integration,
            $rendered['content'],
            $rendered['subject'],
        );
        if ($error !== null) {
            throw ValidationException::withMessages(['notification' => [$error]]);
        }

        $notification->update([
            'provider_integration_id' => $integration->id,
            'data' => [
                'subject' => $rendered['subject'],
                'content' => $rendered['content'],
                'variables' => $variables,
            ],
            'status' => 'queued',
            'error' => null,
        ]);

        DB::afterCommit(static fn () => SendCustomerNotification::dispatch($notification->id));

        return $notification->refresh();
    }

    private function activeIntegration(string $channel): ?ProviderIntegration
    {
        [$category, $driver] = $channel === 'sms'
            ? ['sms', 'hubtel_sms']
            : ['email', 'smtp'];

        return ProviderIntegration::query()
            ->where('category', $category)
            ->where('driver', $driver)
            ->where('is_enabled', true)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
    }

    private function renderTemplate(?NotificationTemplate $template, array $variables): array
    {
        if (! $template) {
            return [
                'content' => null,
                'subject' => null,
                'error' => 'An active template is not configured for this event and channel.',
            ];
        }

        try {
            return [
                'content' => $this->render($template->body, $variables),
                'subject' => $template->channel === 'email' ? $this->render($template->subject ?? '', $variables) : null,
                'error' => null,
            ];
        } catch (RuntimeException $exception) {
            return ['content' => null, 'subject' => null, 'error' => $exception->getMessage()];
        }
    }

    private function configurationError(
        string $channel,
        ?string $recipient,
        ?NotificationTemplate $template,
        ?ProviderIntegration $integration,
        ?string $content,
        ?string $subject,
    ): ?string {
        if (! $template || $content === null) {
            return 'An active template is not configured for this event and channel.';
        }
        if ($channel === 'email' && ($subject === null || $subject === '')) {
            return 'The email template subject is required.';
        }
        if (! $recipient || ($channel === 'email' && ! filter_var($recipient, FILTER_VALIDATE_EMAIL))) {
            return $channel === 'email' ? 'A valid customer email address is required.' : 'Customer phone number is missing.';
        }
        if (! $integration) {
            return $channel === 'email'
                ? 'No enabled SMTP email integration is configured.'
                : 'No enabled Hubtel SMS integration is configured.';
        }

        $credentials = $integration->credentials ?? [];
        if ($channel === 'sms') {
            return empty($credentials['client_id']) || empty($credentials['client_secret']) || empty($integration->configuration['sender_id'])
                ? 'Hubtel SMS credentials and an approved sender ID must be configured.'
                : null;
        }

        return $this->validSmtpCredentials($credentials)
            ? null
            : 'All required SMTP credentials must be configured.';
    }

    private function validSmtpCredentials(array $credentials): bool
    {
        return ! empty($credentials['host'])
            && filter_var($credentials['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])
            && ! empty($credentials['username'])
            && ! empty($credentials['password'])
            && in_array($credentials['encryption'] ?? null, ['tls', 'ssl', 'none'], true)
            && filter_var($credentials['from_address'] ?? null, FILTER_VALIDATE_EMAIL)
            && ! empty($credentials['from_name']);
    }

    private function render(string $text, array $variables): string
    {
        preg_match_all('/\{([a-z_]+)\}/', $text, $matches);
        $unknown = array_diff($matches[1], self::TEMPLATE_VARIABLES);
        if ($unknown !== []) {
            throw new RuntimeException('Notification template contains unsupported placeholders: '.implode(', ', $unknown));
        }

        $replacements = [];
        foreach (self::TEMPLATE_VARIABLES as $variable) {
            $replacements['{'.$variable.'}'] = (string) ($variables[$variable] ?? '');
        }

        return strtr($text, $replacements);
    }

    private function saleVariables(Sale $sale): array
    {
        return [
            'sale_number' => $sale->sale_number,
            'customer_name' => $sale->customer_name ?: $sale->customer?->name ?: 'Customer',
            'total' => $sale->total,
            'currency' => $sale->currency,
            'delivery_status' => $sale->delivery_status ? Str::headline($sale->delivery_status) : '',
        ];
    }
}
