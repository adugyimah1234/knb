<?php

namespace App\Services;

use App\Models\PaymentTransaction;
use App\Models\ProviderIntegration;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class PaymentCheckoutService
{
    public function start(Sale $sale, ?string $email, ?int $integrationId = null): array
    {
        $integrationQuery = ProviderIntegration::query()
            ->where('category', 'payment')
            ->where('is_enabled', true);

        $integration = $integrationId
            ? $integrationQuery->whereKey($integrationId)->first()
            : $integrationQuery->where('is_default', true)->first();

        if (! $integration) {
            throw ValidationException::withMessages([
                'provider_integration_id' => ['No enabled payment provider is configured as the default.'],
            ]);
        }

        if ($integration->driver === 'paystack' && ! $email) {
            throw ValidationException::withMessages([
                'email' => ['An email address is required by Paystack to initialize checkout.'],
            ]);
        }

        if (! in_array($integration->driver, ['paystack', 'hubtel_checkout'], true)) {
            throw ValidationException::withMessages([
                'provider_integration_id' => ['The selected integration cannot process payments.'],
            ]);
        }

        $transaction = DB::transaction(function () use ($sale, $integration) {
            $lockedSale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            if ($lockedSale->status !== 'pending') {
                throw ValidationException::withMessages([
                    'sale' => ['Only pending orders can start a payment.'],
                ]);
            }

            $existing = PaymentTransaction::query()
                ->where('sale_id', $lockedSale->id)
                ->where('provider_integration_id', $integration->id)
                ->whereIn('status', ['initializing', 'pending'])
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if ($existing->checkout_url) {
                    return $existing;
                }

                throw ValidationException::withMessages([
                    'payment' => ['Checkout initialization is already in progress. Retry shortly.'],
                ]);
            }

            return PaymentTransaction::create([
                'transaction_number' => 'PT-'.Str::upper(Str::random(20)),
                'sale_id' => $lockedSale->id,
                'provider_integration_id' => $integration->id,
                'provider' => $integration->driver,
                'provider_reference' => 'RP'.Str::upper(Str::random(20)),
                'type' => 'charge',
                'amount' => $lockedSale->total,
                'currency' => $lockedSale->currency ?: 'GHS',
                'status' => 'initializing',
                'expires_at' => now()->addHours(2),
            ]);
        });

        if ($transaction->checkout_url) {
            return $this->checkoutData($transaction);
        }

        try {
            $checkout = $integration->driver === 'paystack'
                ? $this->startPaystack($integration, $transaction, $sale, $email)
                : $this->startHubtel($integration, $transaction, $sale);
        } catch (Throwable $exception) {
            $transaction->update([
                'status' => 'failed',
                'provider_payload' => ['initialization_error' => 'Provider checkout could not be initialized.'],
            ]);

            throw $exception;
        }

        $transaction->update([
            'status' => 'pending',
            'checkout_url' => $checkout['checkout_url'],
            'provider_transaction_id' => $checkout['provider_transaction_id'] ?? null,
            'provider_payload' => $checkout['provider_payload'] ?? null,
        ]);

        return $this->checkoutData($transaction->refresh());
    }

    private function startPaystack(
        ProviderIntegration $integration,
        PaymentTransaction $transaction,
        Sale $sale,
        ?string $email,
    ): array {
        $credentials = $integration->credentials ?? [];
        if (empty($credentials['secret_key'])) {
            throw new RuntimeException('Paystack secret key is not configured.');
        }

        $amountSubunit = (int) round(((float) $transaction->amount) * 100);
        $configuration = $integration->configuration ?? [];
        $payload = [
            'email' => $email,
            'amount' => (string) $amountSubunit,
            'currency' => $transaction->currency,
            'reference' => $transaction->provider_reference,
            'metadata' => [
                'sale_id' => $sale->id,
                'sale_number' => $sale->sale_number,
                'payment_transaction' => $transaction->transaction_number,
            ],
        ];
        if (! empty($configuration['callback_url'])) {
            $payload['callback_url'] = $configuration['callback_url'];
        }

        $response = Http::withToken($credentials['secret_key'])
            ->acceptJson()
            ->asJson()
            ->timeout(20)
            ->post('https://api.paystack.co/transaction/initialize', $payload)
            ->throw()
            ->json();

        if (($response['status'] ?? false) !== true || empty($response['data']['authorization_url'])) {
            throw new RuntimeException('Paystack did not return a checkout URL.');
        }

        return [
            'checkout_url' => $response['data']['authorization_url'],
            'provider_transaction_id' => isset($response['data']['reference']) ? (string) $response['data']['reference'] : null,
            'provider_payload' => [
                'access_code' => $response['data']['access_code'] ?? null,
            ],
        ];
    }

    private function startHubtel(
        ProviderIntegration $integration,
        PaymentTransaction $transaction,
        Sale $sale,
    ): array {
        $credentials = $integration->credentials ?? [];
        $configuration = $integration->configuration ?? [];
        if (empty($credentials['api_id']) || empty($credentials['api_key']) || empty($configuration['collection_account'])) {
            throw new RuntimeException('Hubtel payment credentials and collection account are not configured.');
        }

        $baseUrl = $integration->is_test_mode
            ? 'https://developers.hubtel.com/sandbox/v1/payproxyapi'
            : 'https://payproxyapi.hubtel.com';

        $payload = [
            'totalAmount' => (float) $transaction->amount,
            'description' => 'Retail sale '.$sale->id,
            'callbackUrl' => rtrim(config('app.url'), '/').'/api/webhooks/payments/hubtel_checkout/'.$integration->code,
            'returnUrl' => $configuration['return_url'],
            'cancellationUrl' => $configuration['cancellation_url'],
            'merchantAccountNumber' => $configuration['collection_account'],
            'clientReference' => $transaction->provider_reference,
        ];

        $response = Http::withBasicAuth($credentials['api_id'], $credentials['api_key'])
            ->acceptJson()
            ->asJson()
            ->timeout(20)
            ->post(rtrim($baseUrl, '/').'/items/initiate', $payload)
            ->throw()
            ->json();

        if (($response['responseCode'] ?? null) !== '0000' || empty($response['data']['checkoutUrl'])) {
            throw new RuntimeException('Hubtel did not return a checkout URL.');
        }

        return [
            'checkout_url' => $response['data']['checkoutUrl'],
            'provider_transaction_id' => $response['data']['checkoutId'] ?? null,
            'provider_payload' => [
                'checkout_direct_url' => $response['data']['checkoutDirectUrl'] ?? null,
            ],
        ];
    }

    private function checkoutData(PaymentTransaction $transaction): array
    {
        return [
            'transaction_number' => $transaction->transaction_number,
            'reference' => $transaction->provider_reference,
            'status' => $transaction->status,
            'checkout_url' => $transaction->checkout_url,
            'expires_at' => $transaction->expires_at,
        ];
    }
}
