<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $credentials['email'])->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password) || ! $user->is_active) {
            throw ValidationException::withMessages([
                'email' => ['These credentials do not match an active staff account.'],
            ]);
        }

        $token = $user->createToken('retailpro-dashboard')->plainTextToken;

        return response()->json([
            'data' => [
                'token' => $token,
                'user' => $this->userData($user),
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->userData($request->user())]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['data' => ['message' => 'Signed out.']]);
    }

    private function userData(User $user): array
    {
        $permissions = $user->role === 'admin'
            ? Permission::query()->whereHas('module', fn ($query) => $query->where('is_enabled', true))->pluck('slug')
            : $user->roles()
                ->where(function ($query) {
                    $query->whereNull('user_role.expires_at')
                        ->orWhere('user_role.expires_at', '>', now());
                })
                ->with(['permissions' => fn ($query) => $query->whereHas('module', fn ($module) => $module->where('is_enabled', true))])
                ->get()
                ->flatMap(fn ($role) => $role->permissions->pluck('slug'))
                ->unique()
                ->values();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'phone' => $user->phone,
            'roles' => $user->roles()->pluck('slug'),
            'permissions' => $permissions,
        ];
    }
}
