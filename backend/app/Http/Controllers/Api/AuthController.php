<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\User;
use App\Services\SmtpEmailService;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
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

    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
        ]);

        $user = $request->user();
        $user->fill($data)->save();

        return response()->json(['data' => $this->userData($user->refresh())]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password:sanctum'],
            'password' => ['required', 'string', 'min:12', 'confirmed', 'different:current_password'],
        ]);

        $request->user()->update(['password' => $data['password']]);

        return response()->json(['data' => ['message' => 'Your password has been changed.']]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['data' => ['message' => 'Signed out.']]);
    }

    public function forgotPassword(Request $request, SmtpEmailService $emailService): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        Password::sendResetLink(
            $credentials,
            fn (User $user, string $token) => $user->is_active
                ? $emailService->sendPasswordResetLink($user, $token)
                : $this->discardResetToken($user),
        );

        return response()->json([
            'data' => [
                'message' => 'If an active staff account exists for that email, a password reset link has been sent.',
            ],
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);

        $status = Password::reset($credentials, function (User $user, string $password): void {
            $user->forceFill([
                'password' => $password,
                'remember_token' => Str::random(60),
            ])->save();
            $user->tokens()->delete();
        });

        if ($status !== PasswordBroker::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => ['This password reset link is invalid or has expired. Request a new link and try again.'],
            ]);
        }

        return response()->json([
            'data' => ['message' => 'Your password has been reset. You can now sign in.'],
        ]);
    }

    private function discardResetToken(User $user): string
    {
        Password::getRepository()->delete($user);

        return PasswordBroker::INVALID_USER;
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
