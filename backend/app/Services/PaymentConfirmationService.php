<?php

namespace App\Services;

use App\Models\PaymentTransaction;
use App\Models\CustomerPaymentMethod;
use App\Support\PaystackHttp;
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

        $response = PaystackHttp::client()
            ->withToken($secretKey)
            ->acceptJson()
            ->timeout(20)
            ->get('https://api.paystack.co/transaction/verify/'.rawurlencode($reference))
            ->throw()
            ->json();
        $data = $response['data'] ?? [];

        if (($response['status'] ?? false) !== true || ($data['reference'] ?? null) !== $reference) {
            throw new RuntimeException('Paystack could not verify the payment reference.');
        }

        $providerStatus = $data['status'] ?? null;
        if ($providerStatus !== 'success') {
            if (in_array($providerStatus, ['failed', 'abandoned'], true)) {
                $transaction->update(['status' => 'failed']);
            }

            return false;
        }

        $expectedAmount = $this->amountInSubunit((string) $transaction->amount);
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
            'authorization' => $data['authorization'] ?? null,
        ]);
    }

    private function amountInSubunit(string $amount): int
    {
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $amount, $parts)) {
            throw new RuntimeException('The payment amount is not a valid GHS amount.');
        }

        return ((int) $parts[1] * 100) + (int) str_pad($parts[2] ?? '', 2, '0');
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

    public function confirmExpressPayToken(string $token, int $integrationId): bool
    {
        $transaction = PaymentTransaction::query()
            ->where('provider_integration_id', $integrationId)
            ->where('provider', 'expresspay')
            ->where('provider_transaction_id', $token)
            ->first();

        if (! $transaction) {
            return false;
        }

        if ($transaction->status === 'paid') {
            return true;
        }

        $integration = $transaction->providerIntegration;
        $credentials = $integration?->credentials ?? [];
        if (empty($credentials['merchant_id']) || empty($credentials['api_key'])) {
            throw new RuntimeException('ExpressPay merchant credentials are not configured.');
        }

        $baseUrl = $integration->is_test_mode
            ? 'https://sandbox.expresspaygh.com/api'
            : 'https://expresspaygh.com/api';
        $response = Http::asForm()
            ->acceptJson()
            ->timeout(20)
            ->post($baseUrl.'/query.php', [
                'merchant-id' => $credentials['merchant_id'],
                'api-key' => $credentials['api_key'],
                'token' => $token,
            ])
            ->throw()
            ->json();

        if (! is_array($response)) {
            throw new RuntimeException('ExpressPay returned an invalid payment status response.');
        }

        $result = (int) ($response['result'] ?? 0);
        if ($result === 2) {
            $this->updateUnlessPaid($transaction, 'failed');
        }
        if ($result !== 1) {
            return false;
        }

        $sale = $transaction->sale;
        $expectedAmount = $this->amountInSubunit((string) $transaction->amount);
        $amount = (string) ($response['amount'] ?? '');
        $receivedAmount = preg_match('/^\d+(?:\.\d{1,2})?$/', $amount)
            ? $this->amountInSubunit($amount)
            : null;
        if (($response['token'] ?? null) !== $token
            || (string) ($response['order-id'] ?? '') !== (string) $sale->sale_number
            || $receivedAmount !== $expectedAmount
            || ($response['currency'] ?? null) !== $transaction->currency) {
            $this->updateUnlessPaid($transaction, 'needs_review', [
                'verification_error' => 'ExpressPay token, order, amount, or currency does not match.',
                'result' => $response['result'] ?? null,
                'order_id' => $response['order-id'] ?? null,
                'amount' => $response['amount'] ?? null,
                'currency' => $response['currency'] ?? null,
            ]);

            return false;
        }

        return $this->markPaid($transaction, [
            'provider_transaction_id' => $token,
            'paid_at' => $response['date-processed'] ?? null,
            'verification' => [
                'result' => $response['result'],
                'order_id' => $response['order-id'],
                'token' => $token,
                'transaction_id' => $response['transaction-id'] ?? null,
                'amount' => $response['amount'],
                'currency' => $response['currency'],
                'payment_option' => $response['payment_option'] ?? null,
                'payment_reference' => $response['payment_reference'] ?? null,
            ],
        ]);
    }

    private function updateUnlessPaid(PaymentTransaction $transaction, string $status, ?array $payload = null): void
    {
        DB::transaction(function () use ($transaction, $status, $payload): void {
            $lockedTransaction = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            if ($lockedTransaction->status === 'paid') {
                return;
            }

            $fields = ['status' => $status];
            if ($payload !== null) {
                $fields['provider_payload'] = $payload;
            }
            $lockedTransaction->update($fields);
        });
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
            $this->savePaymentMethod($sale, $verified['authorization'] ?? null);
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

    private function savePaymentMethod(\App\Models\Sale $sale, ?array $authorization): void
    {
        if (! $sale->customer_id || ! is_array($authorization)) {
            return;
        }
        $code = $authorization['authorization_code'] ?? null;
        if (! is_string($code) || $code === '') {
            return;
        }

        $method = CustomerPaymentMethod::query()->updateOrCreate([
            'customer_id' => $sale->customer_id,
            'provider' => 'paystack',
            'provider_reference' => $code,
        ], [
            'brand' => $authorization['card_type'] ?? $authorization['brand'] ?? null,
            'last4' => $authorization['last4'] ?? null,
            'exp_month' => $authorization['exp_month'] ?? null,
            'exp_year' => $authorization['exp_year'] ?? null,
        ]);
        if (! CustomerPaymentMethod::query()->where('customer_id', $sale->customer_id)->where('is_default', true)->exists()) {
            $method->update(['is_default' => true]);
        }
    }
}
