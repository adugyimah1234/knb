<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Services\GoogleIdentityTokenVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class StorefrontCustomerController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:32'],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
        ]);
        $email = mb_strtolower(trim($data['email']));

        if (Customer::query()->where('account_email', $email)->exists()) {
            throw ValidationException::withMessages([
                'email' => ['An account with this email already exists. Sign in or use another email.'],
            ]);
        }

        $customer = Customer::create([
            'name' => trim($data['name']),
            'email' => $email,
            'account_email' => $email,
            'phone' => trim($data['phone']),
            'password' => $data['password'],
            'is_active' => true,
        ]);

        return $this->tokenResponse($customer, 'storefront', 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
        ]);
        $customer = Customer::query()
            ->where('account_email', mb_strtolower(trim($data['email'])))
            ->where('is_active', true)
            ->first();

        if (! $customer || ! $customer->password || ! Hash::check($data['password'], $customer->password)) {
            throw ValidationException::withMessages([
                'email' => ['These credentials do not match an active customer account.'],
            ]);
        }

        return $this->tokenResponse($customer, 'storefront');
    }

    public function googleLogin(Request $request, GoogleIdentityTokenVerifier $verifier): JsonResponse
    {
        $data = $request->validate([
            'credential' => ['required', 'string', 'max:8192'],
        ]);
        $identity = $verifier->verify($data['credential']);

        if (! $identity) {
            throw ValidationException::withMessages([
                'credential' => ['Google could not verify this sign-in. Please try again.'],
            ]);
        }

        $customer = Customer::query()->where('google_id', $identity['sub'])->first();
        $status = 200;
        if (! $customer && $identity['email_is_trusted']) {
            $customer = Customer::query()->where('account_email', $identity['email'])->first();
        }

        if ($customer) {
            if (! $customer->is_active) {
                throw ValidationException::withMessages([
                    'credential' => ['This customer account is inactive. Contact the store for help.'],
                ]);
            }

            if ($customer->google_id && ! hash_equals($customer->google_id, $identity['sub'])) {
                throw ValidationException::withMessages([
                    'credential' => ['This email is linked to another Google account. Sign in with your existing method.'],
                ]);
            }

            if (! $customer->google_id) {
                $customer->update(['google_id' => $identity['sub']]);
            }
        } else {
            $customer = Customer::create([
                'name' => $identity['name'],
                'email' => $identity['email'],
                'account_email' => $identity['email_is_trusted'] ? $identity['email'] : null,
                'google_id' => $identity['sub'],
                'is_active' => true,
            ]);
            $status = 201;
        }

        return $this->tokenResponse($customer, 'storefront-google', $status);
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->customerData($this->authenticatedCustomer($request))]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'phone' => ['sometimes', 'required', 'string', 'max:32'],
        ]);
        $customer = $this->authenticatedCustomer($request);
        $customer->update($data);

        return response()->json(['data' => $this->customerData($customer->refresh())]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
        ]);
        $customer = $this->authenticatedCustomer($request);

        if (! Hash::check($data['current_password'], $customer->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Your current password is incorrect.'],
            ]);
        }

        $customer->update(['password' => $data['password']]);
        $currentToken = $customer->currentAccessToken();
        if ($currentToken) {
            $customer->tokens()->whereKeyNot($currentToken->getKey())->delete();
        }

        return response()->json(['data' => ['message' => 'Password updated.']]);
    }

    public function orders(Request $request): JsonResponse
    {
        $orders = $this->authenticatedCustomer($request)
            ->sales()
            ->where('source', 'marketplace')
            ->with(['items:id,sale_id,product_name,quantity,unit_price,line_total'])
            ->latest('id')
            ->limit(50)
            ->get(['id', 'sale_number', 'customer_id', 'status', 'delivery_status', 'total', 'currency', 'created_at'])
            ->map(fn ($sale) => [
                'sale_number' => $sale->sale_number,
                'status' => $sale->status,
                'delivery_status' => $sale->delivery_status,
                'total' => $sale->total,
                'currency' => $sale->currency,
                'created_at' => $sale->created_at,
                'items' => $sale->items->map(fn ($item) => [
                    'name' => $item->product_name,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'line_total' => $item->line_total,
                ])->values(),
            ])
            ->values();

        return response()->json(['data' => $orders]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->authenticatedCustomer($request)->currentAccessToken()?->delete();

        return response()->json(['data' => ['message' => 'Signed out.']]);
    }

    private function tokenResponse(Customer $customer, string $tokenName, int $status = 200): JsonResponse
    {
        return response()->json([
            'data' => [
                'token' => $customer->createToken($tokenName)->plainTextToken,
                'customer' => $this->customerData($customer),
            ],
        ], $status);
    }

    private function customerData(Customer $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'email' => $customer->account_email ?? $customer->email,
            'phone' => $customer->phone,
        ];
    }

    private function authenticatedCustomer(Request $request): Customer
    {
        $customer = $request->user();
        abort_unless($customer instanceof Customer, 403);

        return $customer;
    }
}
