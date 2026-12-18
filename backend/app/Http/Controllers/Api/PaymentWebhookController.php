<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentTransaction;
use App\Models\PaymentWebhook;
use App\Models\ProviderIntegration;
use App\Services\PaymentConfirmationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PaymentWebhookController extends Controller
{
    public function paystack(
        Request $request,
        string $code,
        PaymentConfirmationService $confirmationService,
    ): Response {
        $integration = ProviderIntegration::query()
            ->where('code', $code)
            ->where('driver', 'paystack')
            ->firstOrFail();
        $secret = $integration->credentials['secret_key'] ?? null;
        $signature = $request->header('x-paystack-signature');

        if (! $secret || ! $signature || ! hash_equals(
            hash_hmac('sha512', $request->getContent(), $secret),
            $signature,
        )) {
            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }

        $body = $request->json()->all();
        $event = (string) ($body['event'] ?? 'unknown');
        $reference = (string) ($body['data']['reference'] ?? '');
        $eventKey = $event.':'.$reference;
        $webhook = $this->record($request, $integration, $event, $eventKey, [
            'event' => $event,
            'reference' => $reference,
        ], $signature);

        if ($webhook->processed_at) {
            return response()->noContent();
        }

        if ($event === 'charge.success' && $reference !== '') {
            $confirmed = $confirmationService->confirmPaystackReference($reference, $integration->id);
            if (! $confirmed) {
                $transaction = PaymentTransaction::where('provider_integration_id', $integration->id)
                    ->where('provider_reference', $reference)
                    ->first();

                if ($transaction?->status === 'pending') {
                    $webhook->update(['status' => 'verification_pending']);

                    return response()->json(['message' => 'Payment verification is pending.'], 503);
                }
            }
        }

        $webhook->update(['status' => 'processed', 'processed_at' => now()]);

        return response()->noContent();
    }

    public function hubtel(
        Request $request,
        string $code,
        PaymentConfirmationService $confirmationService,
    ): Response {
        $integration = ProviderIntegration::query()
            ->where('code', $code)
            ->where('driver', 'hubtel_checkout')
            ->firstOrFail();
        $body = $request->json()->all();
        $data = $body['Data'] ?? [];
        $reference = (string) ($data['ClientReference'] ?? '');
        if ($reference === '') {
            return response()->json(['message' => 'Missing payment reference.'], 422);
        }

        $event = (string) ($body['ResponseCode'] ?? 'unknown');
        $webhook = $this->record($request, $integration, $event, 'hubtel:'.$reference, [
            'response_code' => $event,
            'reference' => $reference,
            'status' => $data['Status'] ?? null,
        ], null);

        if ($webhook->processed_at) {
            return response()->noContent();
        }

        $confirmed = $confirmationService->confirmHubtelReference($reference, $integration->id);
        if (! $confirmed) {
            $transaction = PaymentTransaction::where('provider_integration_id', $integration->id)
                ->where('provider_reference', $reference)
                ->first();

            if ($transaction?->status === 'pending' && ($body['ResponseCode'] ?? null) === '0000') {
                $webhook->update(['status' => 'verification_pending']);

                return response()->json(['message' => 'Payment verification is pending.'], 503);
            }
        }

        $webhook->update(['status' => 'processed', 'processed_at' => now()]);

        return response()->noContent();
    }

    private function record(
        Request $request,
        ProviderIntegration $integration,
        string $event,
        string $eventKey,
        array $payload,
        ?string $signature,
    ): PaymentWebhook {
        return PaymentWebhook::firstOrCreate(
            [
                'provider_integration_id' => $integration->id,
                'event_key' => $eventKey,
            ],
            [
                'provider' => $integration->driver,
                'event' => $event,
                'payload' => $payload,
                'signature' => $signature,
                'ip_address' => $request->ip(),
                'status' => 'received',
            ],
        );
    }
}
