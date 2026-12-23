<?php

namespace App\Http\Middleware;

use Closure;
use App\Services\StorefrontAvailability;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStorefrontEnabled
{
    public function __construct(private readonly StorefrontAvailability $availability) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->availability->isEnabled()) {
            return response()->json([
                'message' => 'The online storefront is currently disabled by the store administrator.',
            ], 503);
        }

        return $next($request);
    }
}
