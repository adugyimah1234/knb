<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateMarketplaceKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.marketplace.key');
        $provided = (string) $request->header('X-Marketplace-Key');

        if ($expected === '') {
            return response()->json(['message' => 'Marketplace API access is not configured.'], 503);
        }

        if ($provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json(['message' => 'A valid marketplace API key is required.'], 401);
        }

        return $next($request);
    }
}
