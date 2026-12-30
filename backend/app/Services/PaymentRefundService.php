<?php

namespace App\Services;

use App\Models\PaymentTransaction;
use App\Models\Refund;
use App\Support\PaystackHttp;
use Illuminate\Validation\ValidationException;
use Throwable;

class PaymentRefundService
{
    public function initiate(Refund $refund): array
    {
        $sale = $refund->sale()->with('paymentTransactions')->first();
        $transaction = $sale?->paymentTransactions()
            ->whereIn('status', ['paid', 'partially_refunded'])
            ->whereIn('provider', ['paystack', 'hubtel_checkout'])
            ->latest('id')
            ->first();

        if (! $sale || $sale->payment_method !== 'online' || ! $transaction) {
            throw ValidationException::withMessages([
                'refund' => ['No paid online payment transaction is available for this refund.'],
            ]);
        }
        if (! $transaction->providerIntegration) {
            throw ValidationException::withMessages([
                'refund' => ['The payment provider integration is missing or was deleted.'],
            ]);
        }

        return match ($transaction->provider) {
            'paystack' => $this->refundPaystack($refund, $transaction),
            'hubtel_checkout' => throw ValidationException::withMessages([
                'refund' => ['Hubtel provider refunds are not supported until the merchant refund API is confirmed.'],
            ]),
            default => throw ValidationException::withMessages([
                'refund' => ['The original payment provider does not support automatic refunds.'],
            ]),
        };
    }

    private function refundPaystack(Refund $refund, PaymentTransaction $transaction): array
    {
        $integration = $transaction->providerIntegration;
        $credentials = $integration->credentials ?? [];
        $secretKey = $credentials['secret_key'] ?? null;
        if (! $integration->is_enabled || ! $secretKey) {
            throw ValidationException::withMessages([
                'refund' => ['The enabled Paystack integration has no valid secret key.'],
            ]);
        }

        $amountSubunit = (int) round(((float) $refund->amount) * 100);
        $providerTransaction = $transaction->provider_transaction_id
            ?: $transaction->provider_reference;
        if (! $providerTransaction) {
            throw ValidationException::withMessages([
                'refund' => ['The original Paystack transaction reference is missing.'],
            ]);
        }

        try {
            $response = PaystackHttp::client()
                ->withToken($secretKey)
                ->acceptJson()
                ->asJson()
                ->timeout(20)
                ->post('https://api.paystack.co/refund', [
                    'transaction' => $providerTransaction,
                    'amount' => (string) $amountSubunit,
                    'merchant_note' => 'Retail sale return '.$refund->refund_number,
                    'customer_note' => 'Refund for returned merchandise',
                ])
                ->throw()
                ->json();
        } catch (Throwable $exception) {
            throw ValidationException::withMessages([
                'refund' => ['Paystack could not initiate the refund: '.$this->safeProviderError($exception)],
            ]);
        }

        $data = $response['data'] ?? [];
        $providerStatus = strtolower((string) ($data['status'] ?? 'pending'));
        $providerReference = isset($data['domain'])
            ? (string) ($data['domain'].'/'.$data['id'])
            : (string) ($data['id'] ?? '');

        if (($response['status'] ?? false) !== true || $providerReference === '') {
            throw ValidationException::withMessages([
                'refund' => ['Paystack did not accept the refund request.'],
            ]);
        }

        return [
            'provider' => 'paystack',
            'provider_reference' => $providerReference,
            'provider_status' => $providerStatus,
            'processed' => in_array($providerStatus, ['processed', 'success', 'completed'], true),
            'payload' => $data,
        ];
    }

    private function safeProviderError(Throwable $exception): string
    {
        $message = trim($exception->getMessage());

        if ($message === '') {
            return 'provider request failed';
        }

        return mb_substr($message, 0, 160);
    }
}
