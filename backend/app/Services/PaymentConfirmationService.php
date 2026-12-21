<?php

namespace App\Services;

use App\Models\PaymentTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Illuminate\Validation\ValidationException;

class PaymentConfirmationService
{
    public function __construct(private readonly CustomerNotificationService $notificationService) {}

    public function confirmPaystackReference(string $reference, int $integrationId): bool
    {
        $transaction = PaymentTransaction::query()
            ->where('provider_integration_id', $integrationId)
            ->where('provider', 'paystack')
            ->where('provider_reference', $reference)
            ->first();

        if (! $transaction) {
            return false;
        }

        $integration = $transaction->providerIntegration;
        $credentials = $integration?->credentials ?? [];
        $secretKey = $credentials['secret_key'] ?? null;
        if (! $secretKey) {
            throw new RuntimeException('Paystack secret key is not configured.');
        }

        $response = Http::withToken($secretKey)
            ->acceptJson()
            ->timeout(20)
            ->get('https://api.paystack.co/transaction/verify/'.rawurlencode($reference))
            ->throw()
            ->json();
        $data = $response['data'] ?? [];

        if (($response['status'] ?? false) !== true || ($data['reference'] ?? null) !== $reference) {
            throw new RuntimeException('Paystack could not verify the payment reference.');
        }

        if (($data['status'] ?? null) !== 'success') {
            $transaction->update(['status' => 'failed']);

            return false;
        }

        $expectedAmount = (int) round(((float) $transaction->amount) * 100);
        if ((int) ($data['amount'] ?? -1) !== $expectedAmount || ($data['currency'] ?? null) !== $transaction->currency) {
            $transaction->update([
                'status' => 'needs_review',
                'provider_payload' => ['verification_error' => 'Amount or currency does not match the order.'],
            ]);

            return false;
        }

        return $this->markPaid($transaction, [
            'provider_transaction_id' => isset($data['id']) ? (string) $data['id'] : null,
            'paid_at' => $data['paid_at'] ?? null,
            'verification' => [
                'status' => $data['status'],
                'amount' => $data['amount'],
                'currency' => $data['currency'],
            ],
        ]);
    }

    public function confirmHubtelReference(string $reference, int $integrationId): bool
    {
        $transaction = PaymentTransaction::query()
            ->where('provider_integration_id', $integrationId)
            ->where('provider', 'hubtel_checkout')
            ->where('provider_reference', $reference)
            ->first();

        if (! $transaction) {
            return false;
        }

        $integration = $transaction->providerIntegration;
        $credentials = $integration?->credentials ?? [];
        $configuration = $integration?->configuration ?? [];
        $collectionAccount = $configuration['collection_account'] ?? null;
        if (empty($credentials['api_id']) || empty($credentials['api_key']) || ! $collectionAccount) {
            throw new RuntimeException('Hubtel payment credentials and collection account are not configured.');
        }

        $baseUrl = $integration->is_test_mode
            ? 'https://developers.hubtel.com/sandbox/v1/api-txnstatus'
            : 'https://api-txnstatus.hubtel.com';
        $response = Http::withBasicAuth($credentials['api_id'], $credentials['api_key'])
            ->acceptJson()
            ->timeout(20)
            ->get(rtrim($baseUrl, '/').'/transactions/'.rawurlencode($collectionAccount).'/status', [
                'clientReference' => $reference,
            ])
            ->throw()
            ->json();
        $data = $response['data'] ?? [];

        if (($response['responseCode'] ?? null) !== '0000' || ($data['clientReference'] ?? null) !== $reference) {
            throw new RuntimeException('Hubtel could not verify the payment reference.');
        }

        if (($data['status'] ?? null) !== 'Paid') {
            if (in_array($data['status'] ?? null, ['Unpaid', 'Refunded'], true)) {
                $transaction->update(['status' => strtolower($data['status'])]);
            }

            return false;
        }

        $expectedCents = (int) round(((float) $transaction->amount) * 100);
        $receivedCents = (int) round(((float) ($data['amount'] ?? 0)) * 100);
        if ($receivedCents !== $expectedCents || (! empty($data['currencyCode']) && $data['currencyCode'] !== $transaction->currency)) {
            $transaction->update([
                'status' => 'needs_review',
                'provider_payload' => ['verification_error' => 'Amount or currency does not match the order.'],
            ]);

            return false;
        }

        return $this->markPaid($transaction, [
            'provider_transaction_id' => isset($data['transactionId']) ? (string) $data['transactionId'] : null,
            'paid_at' => $data['date'] ?? null,
            'verification' => [
                'status' => $data['status'],
                'amount' => $data['amount'],
                'currency' => $data['currencyCode'] ?? null,
            ],
        ]);
    }

    private function markPaid(PaymentTransaction $transaction, array $verified): bool
    {
        return DB::transaction(function () use ($transaction, $verified): bool {
            $lockedTransaction = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            if ($lockedTransaction->status === 'paid') {
                return true;
            }

            $sale = $lockedTransaction->sale()->lockForUpdate()->firstOrFail();
            if ($sale->status !== 'pending') {
                $lockedTransaction->update([
                    'status' => 'needs_review',
                    'provider_payload' => ['verification_error' => 'Sale is no longer pending.'],
                ]);

                return false;
            }

            try {
                app(CouponRedemptionService::class)->recordPaidSale($sale);
            } catch (ValidationException) {
                $lockedTransaction->update([
                    'status' => 'needs_review',
                    'provider_payload' => [
                        'verification_error' => 'Coupon usage limits were reached before payment settlement.',
                    ],
                ]);

                return false;
            }

            $sale->update([
                'status' => 'paid',
                'payment_method' => 'online',
                'amount_paid' => $sale->total,
                'balance_due' => '0.00',
            ]);
            $sale->payments()->firstOrCreate(
                ['reference' => $lockedTransaction->provider_reference],
                [
                    'method' => 'online',
                    'amount' => $lockedTransaction->amount,
                ],
            );
            $lockedTransaction->update([
                'status' => 'paid',
                'provider_transaction_id' => $verified['provider_transaction_id'],
                'provider_payload' => $verified['verification'],
                'paid_at' => $verified['paid_at'] ?? now(),
            ]);
            app(AccountingPostingService::class)->recordPaidSale($sale);

            $this->notificationService->queueSaleEvent($sale, 'payment_confirmed');
            if ($sale->sales_channel_id) {
                app(ChannelWebhookService::class)->queueEvent('order.status_changed', [
                    'external_order_id' => $sale->external_order_id,
                    'sale_number' => $sale->sale_number,
                    'status' => $sale->status,
                    'delivery_status' => $sale->delivery_status,
                ], $sale->sales_channel_id);
            }

            return true;
        });
    }
}
