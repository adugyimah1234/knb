<?php

namespace App\Http\Middleware;

use App\Models\ApiClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureIntegrationScope
{
    public function handle(Request $request, Closure $next, string ...$requiredScopes): Response
    {
        $client = $request->attributes->get('integration_client');
        if (! $client instanceof ApiClient) {
            return response()->json(['message' => 'Integration API client context is missing.'], 401);
        }

        $scopes = $client->scopes ?? [];
        if (! in_array('*', $scopes, true) && array_diff($requiredScopes, $scopes) !== []) {
            return response()->json(['message' => 'This integration client is not authorized for the requested operation.'], 403);
        }

        return $next($request);
    }
}
