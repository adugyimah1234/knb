<?php

namespace App\Http\Middleware;

use App\Models\SupplierPortalAccount;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSupplierPortalAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->user();

        if (! ($account instanceof SupplierPortalAccount)) {
            return response()->json(['message' => 'A supplier portal account is required.'], 401);
        }

        if (! $account->is_active || ! $account->supplier()->where('is_active', true)->exists()) {
            $account->tokens()->delete();
            return response()->json(['message' => 'This supplier portal account is inactive. Contact the store administrator.'], 401);
        }

        return $next($request);
    }
}
