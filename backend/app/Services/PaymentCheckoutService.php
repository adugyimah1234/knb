<?php

namespace App\Services;

use App\Models\PaymentTransaction;
use App\Models\CustomerPaymentMethod;
use App\Models\ProviderIntegration;
use App\Models\Sale;
use App\Support\PaystackHttp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class PaymentCheckoutService
{
    public function __construct(private readonly PaymentConfirmationService $confirmationService) {}

    public function start(Sale $sale, ?string $email, ?int $integrationId = null): array
    {
        $integrationQuery = ProviderIntegration::query()
            ->where('category', 'payment')
            ->where('is_enabled', true);

        $integration = $integrationId
            ? $integrationQuery->whereKey($integrationId)->where('is_default', true)->first()
            : $integrationQuery->where('is_default', true)->first();

        if (! $integration) {
            throw ValidationException::withMessages([
                'provider_integration_id' => [
                    $integrationId
                        ? 'The selected payment provider is no longer the default. Refresh checkout and try again.'
                        : 'No enabled payment provider is configured as the default.',
                ],
            ]);
        }

        if ($integration->driver === 'paystack' && ! $email) {
            throw ValidationException::withMessages([
                'email' => ['An email address is required by Paystack to initialize checkout.'],
            ]);
        }

        if (! in_array($integration->driver, ['paystack', 'hubtel_checkout', 'expresspay'], true)) {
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
            $checkout = match ($integration->driver) {
                'paystack' => $this->startPaystack($integration, $transaction, $sale, $email),
                'hubtel_checkout' => $this->startHubtel($integration, $transaction, $sale),
                'expresspay' => $this->startExpressPay($integration, $transaction, $sale, $email),
            };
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

    public function startSaved(Sale $sale, CustomerPaymentMethod $method, ?string $email): array
    {
        if (! $email || $sale->customer_id !== $method->customer_id || $method->provider !== 'paystack') {
            throw ValidationException::withMessages([
                'payment_method_id' => ['Choose a saved Paystack card that belongs to your account.'],
            ]);
        }

        $integration = ProviderIntegration::query()
            ->where('category', 'payment')
            ->where('driver', 'paystack')
            ->where('is_enabled', true)
            ->where('is_default', true)
            ->first();
        if (! $integration) {
            throw ValidationException::withMessages([
                'provider_integration_id' => ['No enabled Paystack provider is configured as the default.'],
            ]);
        }

        $transaction = DB::transaction(function () use ($sale, $integration) {
            $lockedSale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            if ($lockedSale->status !== 'pending') {
                throw ValidationException::withMessages([
                    'sale' => ['Only pending orders can start a payment.'],
                ]);
            }

            return PaymentTransaction::create([
                'transaction_number' => 'PT-'.Str::upper(Str::random(20)),
                'sale_id' => $lockedSale->id,
                'provider_integration_id' => $integration->id,
                'provider' => 'paystack',
                'provider_reference' => 'RP'.Str::upper(Str::random(20)),
                'type' => 'charge',
                'amount' => $lockedSale->total,
                'currency' => $lockedSale->currency ?: 'GHS',
                'status' => 'initializing',
                'expires_at' => now()->addHours(2),
            ]);
        });

        try {
            $response = $this->chargeSavedPaystack($integration, $transaction, $sale, $method, $email);
            $transaction->update([
                'status' => 'pending',
                'provider_transaction_id' => isset($response['id']) ? (string) $response['id'] : null,
                'provider_payload' => [
                    'authorization_code' => $method->provider_reference,
                    'status' => $response['status'] ?? null,
                ],
            ]);
            if (! $this->confirmationService->confirmPaystackReference(
                $transaction->provider_reference,
                (int) $integration->id,
            )) {
                throw new RuntimeException('The saved card payment could not be confirmed.');
            }
        } catch (Throwable $exception) {
            $transaction->update([
                'status' => 'failed',
                'provider_payload' => ['initialization_error' => 'Saved card payment could not be completed.'],
            ]);
            throw $exception;
        }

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

        $configuration = $integration->configuration ?? [];
        $currency = $configuration['currency'] ?? 'GHS';
        if ($transaction->currency !== $currency) {
            throw ValidationException::withMessages([
                'currency' => ['The order currency does not match the configured Paystack currency.'],
            ]);
        }

        $amountSubunit = $this->amountInSubunit((string) $transaction->amount);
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
        $channels = $configuration['channels'] ?? ['card', 'mobile_money', 'bank_transfer'];
        if (is_array($channels) && $channels !== []) {
            $payload['channels'] = array_values($channels);
        }
        if (! empty($configuration['callback_url'])) {
            $payload['callback_url'] = $configuration['callback_url'];
        }

        $response = PaystackHttp::client()
            ->withToken($credentials['secret_key'])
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

    private function chargeSavedPaystack(
        ProviderIntegration $integration,
        PaymentTransaction $transaction,
        Sale $sale,
        CustomerPaymentMethod $method,
        string $email,
    ): array {
        $credentials = $integration->credentials ?? [];
        if (empty($credentials['secret_key'])) {
            throw new RuntimeException('Paystack secret key is not configured.');
        }

        $response = PaystackHttp::client()
            ->withToken($credentials['secret_key'])
            ->acceptJson()
            ->asJson()
            ->timeout(20)
            ->post('https://api.paystack.co/transaction/charge_authorization', [
                'authorization_code' => $method->provider_reference,
                'email' => $email,
                'amount' => (string) $this->amountInSubunit((string) $transaction->amount),
                'currency' => $transaction->currency,
                'reference' => $transaction->provider_reference,
                'metadata' => [
                    'sale_id' => $sale->id,
                    'sale_number' => $sale->sale_number,
                    'payment_transaction' => $transaction->transaction_number,
                ],
            ])
            ->throw()
            ->json();

        $data = $response['data'] ?? [];
        if (($response['status'] ?? false) !== true || ($data['status'] ?? null) !== 'success') {
            throw new RuntimeException('Paystack rejected the saved card payment.');
        }

        return $data;
    }

    private function amountInSubunit(string $amount): int
    {
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $amount, $parts)) {
            throw new RuntimeException('The payment amount must be a non-negative GHS amount with at most two decimal places.');
        }

        return ((int) $parts[1] * 100) + (int) str_pad($parts[2] ?? '', 2, '0');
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

    private function startExpressPay(
        ProviderIntegration $integration,
        PaymentTransaction $transaction,
        Sale $sale,
        ?string $email,
    ): array {
        $credentials = $integration->credentials ?? [];
        $configuration = $integration->configuration ?? [];
        if (empty($credentials['merchant_id'])
            || empty($credentials['api_key'])
            || empty($configuration['account_number'])
            || empty($configuration['return_url'])) {
            throw new RuntimeException('ExpressPay merchant credentials and account number are not configured.');
        }

        if ($transaction->currency !== 'GHS') {
            throw ValidationException::withMessages([
                'currency' => ['ExpressPay checkout currently supports GHS orders only.'],
            ]);
        }

        $baseUrl = $integration->is_test_mode
            ? 'https://sandbox.expresspaygh.com/api'
            : 'https://expresspaygh.com/api';
        $names = preg_split('/\s+/', trim((string) $sale->customer_name), 2) ?: [];
        $payload = [
            'merchant-id' => $credentials['merchant_id'],
            'api-key' => $credentials['api_key'],
            'currency' => $transaction->currency,
            'amount' => number_format((float) $transaction->amount, 2, '.', ''),
            'order-id' => $sale->sale_number,
            'order-desc' => 'Retail order '.$sale->sale_number,
            'accountnumber' => $configuration['account_number'],
            'redirect-url' => $configuration['return_url'],
        ];
        if (! empty($names[0])) {
            $payload['firstname'] = $names[0];
        }
        if (! empty($names[1])) {
            $payload['lastname'] = $names[1];
        }
        if (! empty($sale->customer_phone)) {
            $payload['phonenumber'] = $sale->customer_phone;
        }
        if ($email) {
            $payload['email'] = $email;
        }

        $response = Http::asForm()
            ->acceptJson()
            ->timeout(20)
            ->post($baseUrl.'/submit.php', $payload)
            ->throw()
            ->json();

        if (! is_array($response)) {
            throw new RuntimeException('ExpressPay returned an invalid invoice response.');
        }

        $token = $response['token'] ?? null;
        if ((int) ($response['status'] ?? 0) !== 1 || ! is_string($token) || $token === '') {
            throw new RuntimeException('ExpressPay did not return a valid checkout token.');
        }

        return [
            'checkout_url' => $baseUrl.'/checkout.php?token='.rawurlencode($token),
            'provider_transaction_id' => $token,
            'provider_payload' => [
                'order_id' => $response['order-id'] ?? $sale->sale_number,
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
