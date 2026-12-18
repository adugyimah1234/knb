<?php

namespace App\Http\Middleware;

use App\Models\ApiClient;
use App\Models\ApiClientRequest;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AuthenticateIntegrationClient
{
    public function handle(Request $request, Closure $next): Response
    {
        $keyId = $request->header('X-API-Key-Id');
        $secret = $request->header('X-API-Key-Secret');
        if (! $keyId || ! $secret) {
            return response()->json(['message' => 'Integration API credentials are required.'], 401);
        }

        $client = ApiClient::query()
            ->with(['channel.location'])
            ->where('key_id', $keyId)
            ->where('is_active', true)
            ->whereNotNull('sales_channel_id')
            ->first();

        if (
            ! $client
            || ! $client->channel?->is_active
            || ($client->expires_at && $client->expires_at->isPast())
            || ! Hash::check($secret, $client->secret_hash)
        ) {
            return response()->json(['message' => 'Integration API credentials are invalid or expired.'], 401);
        }

        $ip = $request->ip();
        if ($client->allowed_ips && ! in_array($ip, $client->allowed_ips, true)) {
            $this->logRequest($request, $client, 403);

            return response()->json(['message' => 'This client IP address is not allowed.'], 403);
        }

        $origin = $request->header('Origin');
        if ($client->allowed_origins && $origin && ! in_array($origin, $client->allowed_origins, true)) {
            $this->logRequest($request, $client, 403);

            return response()->json(['message' => 'This request origin is not allowed.'], 403);
        }

        $rateKey = 'integration-api:'.$client->key_id.':'.now()->format('YmdHi');
        if (RateLimiter::tooManyAttempts($rateKey, $client->rate_limit_per_minute)) {
            $this->logRequest($request, $client, 429);

            return response()->json(['message' => 'Integration API rate limit exceeded.'], 429)
                ->header('Retry-After', RateLimiter::availableIn($rateKey));
        }
        RateLimiter::hit($rateKey, 60);
        $request->attributes->set('integration_client', $client);

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->logRequest($request, $client, 500);
            throw $exception;
        }

        $this->logRequest($request, $client, $response->getStatusCode());

        return $response;
    }

    private function logRequest(Request $request, ApiClient $client, int $status): void
    {
        ApiClientRequest::create([
            'api_client_id' => $client->id,
            'client_key_id' => $client->key_id,
            'method' => $request->method(),
            'path' => substr($request->path(), 0, 255),
            'response_status' => $status,
            'ip_address' => $request->ip(),
        ]);
    }
}
