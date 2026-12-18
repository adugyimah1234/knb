<?php

namespace App\Jobs;

use App\Models\OutboundNotification;
use App\Services\HubtelSmsService;
use App\Services\SmtpEmailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class SendCustomerNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public readonly int $notificationId) {}

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(HubtelSmsService $smsService, SmtpEmailService $emailService): void
    {
        $notification = OutboundNotification::findOrFail($this->notificationId);
        if ($notification->status === 'sent' || $notification->status === 'failed') {
            return;
        }

        switch ($notification->channel) {
            case 'sms':
                $smsService->sendQueuedNotification($notification);
                break;
            case 'email':
                $emailService->sendQueuedNotification($notification);
                break;
            default:
                throw new RuntimeException('Unsupported customer notification channel.');
        }
    }

    public function failed(?Throwable $exception): void
    {
        OutboundNotification::query()
            ->whereKey($this->notificationId)
            ->where('status', '!=', 'sent')
            ->update([
                'status' => 'failed',
                'error' => 'Notification delivery failed after all retry attempts.',
                'updated_at' => now(),
            ]);

        Log::error('Customer notification exhausted its retry attempts.', [
            'notification_id' => $this->notificationId,
            'exception' => $exception?->getMessage(),
        ]);
    }
}
