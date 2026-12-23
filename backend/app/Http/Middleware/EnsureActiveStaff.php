<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! ($user instanceof User)) {
            return response()->json(['message' => 'An active staff account is required.'], 401);
        }

        if (! $user->is_active) {
            $user->tokens()->delete();
            return response()->json(['message' => 'This staff account is inactive. Sign in with an active account.'], 401);
        }

        return $next($request);
    }
}
