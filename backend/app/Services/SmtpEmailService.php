<?php

namespace App\Services;

use App\Mail\CustomerNotificationMail;
use App\Models\OutboundNotification;
use App\Models\PurchaseOrder;
use App\Models\ProviderIntegration;
use App\Models\SupplierPortalAccount;
use App\Models\User;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SmtpEmailService
{
    public function sendSupplierPurchaseOrder(SupplierPortalAccount $account, PurchaseOrder $order): bool
    {
        $integration = ProviderIntegration::query()
            ->where('category', 'email')
            ->where('driver', 'smtp')
            ->where('is_enabled', true)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        if (! $integration) {
            return false;
        }

        $order->loadMissing(['supplier:id,name', 'location:id,name', 'items.product:id,name,sku', 'items.variant:id,sku']);
        $itemLines = $order->items->map(function ($item): string {
            $sku = $item->variant?->sku ?? $item->product->sku;

            return "- {$item->product->name} ({$sku}): {$item->quantity_ordered} ordered";
        })->implode("\n");
        $portalUrl = rtrim((string) config('retailpro.frontend_url'), '/').'/supplier/login';
        $content = implode("\n", [
            "Hello {$account->name},",
            '',
            "A new purchase order from RetailPro is ready for your review.",
            "Purchase order: {$order->order_number}",
            'Deliver to: '.($order->location?->name ?? 'the agreed receiving location'),
            '',
            $itemLines,
            '',
            "Order total: {$order->currency} {$order->total}",
            $order->notes ? "Store note: {$order->notes}" : '',
            '',
            "Review and respond in the supplier portal: {$portalUrl}",
        ]);

        $this->send(
            $integration,
            $account->email,
            "RetailPro purchase order {$order->order_number}",
            trim($content),
        );

        return true;
    }

    public function sendPasswordResetLink(User $user, string $token): void
    {
        $integration = ProviderIntegration::query()
            ->where('category', 'email')
            ->where('driver', 'smtp')
            ->where('is_enabled', true)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        if (! $integration) {
            throw new RuntimeException('An enabled SMTP email integration is required to send password reset links.');
        }

        $resetPayload = rtrim(strtr(base64_encode(json_encode([
            'email' => $user->email,
            'token' => $token,
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $resetUrl = rtrim((string) config('retailpro.frontend_url'), '/').'/pages/auth/reset-password?reset='.$resetPayload;
        $this->send(
            $integration,
            $user->email,
            'Reset your RetailPro password',
            "A password reset was requested for your RetailPro staff account.\n\nReset your password using this link:\n{$resetUrl}\n\nThis link expires in 60 minutes. If you did not request this, you can ignore this email.",
        );
    }

    public function sendTestMessage(
        ProviderIntegration $integration,
        User $actor,
        string $recipient,
        string $subject,
        string $content,
    ): OutboundNotification {
        $this->assertEnabledIntegration($integration);
        $notification = OutboundNotification::create([
            'uuid' => (string) Str::uuid(),
            'notifiable_type' => User::class,
            'notifiable_id' => $actor->id,
            'channel' => 'email',
            'provider_integration_id' => $integration->id,
            'type' => 'test_message',
            'recipient' => $recipient,
            'data' => ['subject' => $subject, 'content' => $content],
            'attempt_count' => 1,
            'status' => 'sending',
        ]);

        try {
            $this->send($integration, $recipient, $subject, $content);
            $notification->update(['sent_at' => now(), 'status' => 'sent', 'error' => null]);

            return $notification->refresh();
        } catch (Throwable $exception) {
            $notification->update(['status' => 'failed', 'error' => 'SMTP provider request failed.']);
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
        if (! $integration) {
            throw new RuntimeException('The queued email notification has no provider integration.');
        }
        $this->assertEnabledIntegration($integration);

        $subject = $notification->data['subject'] ?? null;
        $content = $notification->data['content'] ?? null;
        if (
            ! is_string($notification->recipient)
            || ! is_string($subject)
            || $subject === ''
            || ! is_string($content)
            || $content === ''
        ) {
            throw new RuntimeException('The queued email notification has incomplete recipient or content.');
        }

        $notification->update([
            'attempt_count' => $notification->attempt_count + 1,
            'status' => 'sending',
            'error' => null,
        ]);

        try {
            $this->send($integration, $notification->recipient, $subject, $content);
            $notification->update([
                'sent_at' => now(),
                'status' => 'sent',
                'error' => null,
            ]);
        } catch (Throwable $exception) {
            $notification->update([
                'status' => 'queued',
                'error' => 'SMTP provider request failed; delivery will be retried.',
            ]);
            throw $exception;
        }
    }

    private function send(ProviderIntegration $integration, string $recipient, string $subject, string $content): void
    {
        $credentials = $integration->credentials ?? [];
        $this->assertCredentials($credentials);

        $encryption = $credentials['encryption'];
        config()->set("mail.mailers.integration_{$integration->id}", [
            'transport' => 'smtp',
            'scheme' => $encryption === 'ssl' ? 'smtps' : 'smtp',
            'host' => $credentials['host'],
            'port' => (int) $credentials['port'],
            'username' => $credentials['username'],
            'password' => $credentials['password'],
            'timeout' => 20,
            'local_domain' => parse_url(config('app.url'), PHP_URL_HOST) ?: 'localhost',
            'auto_tls' => $encryption !== 'none',
            'require_tls' => $encryption === 'tls',
            'verify_peer' => ! app()->environment('local'),
        ]);

        try {
            Mail::mailer("integration_{$integration->id}")
                ->to($recipient)
                ->send(new CustomerNotificationMail(
                    $content,
                    $subject,
                    $credentials['from_address'],
                    $credentials['from_name'],
                ));
        } finally {
            $mailManager = Mail::getFacadeRoot();
            if (method_exists($mailManager, 'purge')) {
                $mailManager->purge("integration_{$integration->id}");
            }
            config()->offsetUnset("mail.mailers.integration_{$integration->id}");
        }
    }

    private function assertEnabledIntegration(ProviderIntegration $integration): void
    {
        if ($integration->category !== 'email' || $integration->driver !== 'smtp' || ! $integration->is_enabled) {
            throw new RuntimeException('An enabled SMTP email integration is required.');
        }

        $this->assertCredentials($integration->credentials ?? []);
    }

    private function assertCredentials(array $credentials): void
    {
        foreach (['host', 'port', 'username', 'password', 'encryption', 'from_address', 'from_name'] as $key) {
            if (! isset($credentials[$key]) || $credentials[$key] === '') {
                throw new RuntimeException('All required SMTP credentials must be configured.');
            }
        }

        if (! filter_var($credentials['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])) {
            throw new RuntimeException('SMTP port must be an integer between 1 and 65535.');
        }
        if (! in_array($credentials['encryption'], ['tls', 'ssl', 'none'], true)) {
            throw new RuntimeException('SMTP encryption must be tls, ssl, or none.');
        }
        if (! filter_var($credentials['from_address'], FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('SMTP sender address must be a valid email address.');
        }
    }
}
