<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerPaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Wishlist;
use App\Services\GoogleIdentityTokenVerifier;
use App\Services\InventoryStockService;
use App\Services\SaleReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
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

        $account = Customer::query()
            ->where(function ($query) use ($email) {
                $query->where('account_email', $email)
                    ->orWhere('email', $email);
            })
            ->orderByRaw('CASE WHEN account_email = ? THEN 0 ELSE 1 END', [$email])
            ->first();

        if ($account && $account->account_email === $email && $account->password) {
            throw ValidationException::withMessages([
                'email' => ['An account with this email already exists. Sign in or use another email.'],
            ]);
        }

        if ($account) {
            $account->update([
                'name' => trim($data['name']),
                'email' => $email,
                'account_email' => $email,
                'phone' => trim($data['phone']),
                'password' => $data['password'],
                'is_active' => true,
            ]);
            $customer = $account;
            $this->linkCustomerSalesAndMergeDuplicates($customer);
        } else {
            $customer = Customer::create([
                'name' => trim($data['name']),
                'email' => $email,
                'account_email' => $email,
                'phone' => trim($data['phone']),
                'password' => $data['password'],
                'is_active' => true,
            ]);
        }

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

        $this->linkCustomerSalesAndMergeDuplicates($customer);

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
            $email = mb_strtolower(trim($identity['email']));
            $customer = Customer::query()
                ->where('account_email', $email)
                ->first();
            if ($customer) {
                $customer->update([
                    'account_email' => $email,
                    'is_active' => true,
                ]);
            }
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
            $this->linkCustomerSalesAndMergeDuplicates($customer);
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
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('customers', 'account_email')->ignore($request->user()->id)],
        ]);
        $customer = $this->authenticatedCustomer($request);
        if (isset($data['email'])) {
            $email = mb_strtolower(trim($data['email']));
            $data['email'] = $email;
            $data['account_email'] = $email;
            unset($data['email']);
        }
        $customer->update($data);

        return response()->json(['data' => $this->customerData($customer->refresh())]);
    }

    public function deleteAccount(Request $request): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        $customer->delete();

        return response()->json(['data' => ['message' => 'Account deleted.']]);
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
        $customer = $this->authenticatedCustomer($request);
        $email = mb_strtolower(trim((string) ($customer->account_email ?: $customer->email)));
        $orders = Sale::query()
            ->where('source', 'marketplace')
            ->where(function ($query) use ($customer, $email) {
                $query->where('customer_id', $customer->id);
                if ($email !== '') {
                    $query->orWhereRaw('LOWER(customer_email) = ?', [$email]);
                }
            })
            ->with(['items:id,sale_id,product_id,product_variant_id,product_name,quantity,unit_price,line_total'])
            ->latest('id')
            ->limit(50)
            ->get(['id', 'sale_number', 'tracking_token', 'customer_id', 'status', 'delivery_status', 'total', 'currency', 'created_at'])
            ->map(fn ($sale) => [
                'sale_number' => $sale->sale_number,
                'tracking_token' => $sale->tracking_token,
                'status' => $sale->status,
                'delivery_status' => $sale->delivery_status,
                'total' => $sale->total,
                'currency' => $sale->currency,
                'created_at' => $sale->created_at,
                'items' => $sale->items->map(fn ($item) => [
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'name' => $item->product_name,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'line_total' => $item->line_total,
                ])->values(),
            ])
            ->values();

        return response()->json(['data' => $orders]);
    }

    public function cancelOrder(Request $request, string $saleNumber): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        $email = mb_strtolower(trim((string) ($customer->account_email ?: $customer->email)));
        $sale = Sale::query()
            ->where('source', 'marketplace')
            ->where(function ($query) use ($customer, $email) {
                $query->where('customer_id', $customer->id);
                if ($email !== '') {
                    $query->orWhereRaw('LOWER(customer_email) = ?', [$email]);
                }
            })
            ->where('sale_number', $saleNumber)
            ->firstOrFail();

        DB::transaction(function () use ($sale) {
            $lockedSale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            if ($lockedSale->status !== 'pending') {
                throw ValidationException::withMessages([
                    'sale' => ['Only pending orders can be cancelled.'],
                ]);
            }

            $stockService = app(InventoryStockService::class);
            foreach ($lockedSale->items as $item) {
                $product = $stockService->lockProduct($item->product_id);
                $locationId = $lockedSale->store_location_id ?? $stockService->primaryLocation()->id;
                $quantityMilli = $stockService->milli($item->quantity);
                $balance = $stockService->add($product, $locationId, $quantityMilli);
                $stockService->recordMovement(
                    $product,
                    null,
                    $locationId,
                    'sale_cancellation',
                    $quantityMilli,
                    $lockedSale->sale_number,
                    'Storefront order cancelled and stock restored',
                    $balance,
                );
            }
            $lockedSale->update(['status' => 'cancelled']);
        });

        return response()->json(['data' => ['message' => 'Order cancelled.']]);
    }

    public function requestReturn(
        Request $request,
        string $saleNumber,
        SaleReturnService $returnService,
    ): JsonResponse {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $customer = $this->authenticatedCustomer($request);
        $email = mb_strtolower(trim((string) ($customer->account_email ?: $customer->email)));
        $sale = Sale::query()
            ->where('source', 'marketplace')
            ->where(function ($query) use ($customer, $email) {
                $query->where('customer_id', $customer->id);
                if ($email !== '') {
                    $query->orWhereRaw('LOWER(customer_email) = ?', [$email]);
                }
            })
            ->where('sale_number', $saleNumber)
            ->firstOrFail();
        $items = $sale->items()->get()->map(fn ($item) => [
            'sale_item_id' => $item->id,
            'quantity' => $item->quantity,
            'restock' => true,
        ])->all();

        $return = $returnService->create($sale, [
            ...$data,
            'refund_method' => $sale->payment_method === 'online' ? 'card' : 'cash',
            'items' => $items,
        ], null);

        return response()->json(['data' => [
            'return_number' => $return->return_number,
            'status' => $return->status,
            'message' => 'Your return request was submitted for review.',
        ]], 201);
    }

    public function addresses(Request $request): JsonResponse
    {
        $addresses = $this->authenticatedCustomer($request)
            ->addresses()
            ->orderByDesc('is_default')
            ->latest('id')
            ->get()
            ->map(fn (CustomerAddress $address) => $this->addressData($address))
            ->values();

        return response()->json(['data' => $addresses]);
    }

    public function storeAddress(Request $request): JsonResponse
    {
        $data = $this->validatedAddress($request);
        $customer = $this->authenticatedCustomer($request);

        $address = $customer->addresses()->create($data);
        if ($data['is_default']) {
            $this->makeAddressDefault($customer, $address);
        }

        return response()->json(['data' => $this->addressData($address->refresh())], 201);
    }

    public function updateAddress(Request $request, CustomerAddress $address): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        abort_unless($address->customer_id === $customer->id, 404);

        $data = $this->validatedAddress($request, false);
        $address->update($data);
        if ($data['is_default'] ?? false) {
            $this->makeAddressDefault($customer, $address);
        }

        return response()->json(['data' => $this->addressData($address->refresh())]);
    }

    public function deleteAddress(Request $request, CustomerAddress $address): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        abort_unless($address->customer_id === $customer->id, 404);
        $address->delete();

        return response()->json(['data' => ['message' => 'Address deleted.']]);
    }

    public function setDefaultAddress(Request $request, CustomerAddress $address): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        abort_unless($address->customer_id === $customer->id, 404);
        $this->makeAddressDefault($customer, $address);

        return response()->json(['data' => $this->addressData($address->refresh())]);
    }

    public function wishlist(Request $request): JsonResponse
    {
        $items = $this->authenticatedCustomer($request)
            ->wishlist()
            ->with(['product.media'])
            ->latest('id')
            ->get()
            ->map(fn (Wishlist $item) => $this->wishlistData($item))
            ->values();

        return response()->json(['data' => $items]);
    }

    public function addWishlist(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
        ]);
        $customer = $this->authenticatedCustomer($request);
        $product = Product::query()->findOrFail($data['product_id']);
        abort_unless($product->is_active && $product->is_web_visible && $product->status === 'publish', 404);

        $item = $customer->wishlist()->firstOrCreate([
            'product_id' => $product->id,
            'product_variant_id' => null,
        ]);

        return response()->json(['data' => $this->wishlistData($item->load('product.media'))], 201);
    }

    public function removeWishlist(Request $request, Product $product): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        $customer->wishlist()->where('product_id', $product->id)->delete();

        return response()->json(['data' => ['message' => 'Removed from wishlist.']]);
    }

    public function paymentMethods(Request $request): JsonResponse
    {
        $methods = $this->authenticatedCustomer($request)
            ->paymentMethods()
            ->orderByDesc('is_default')
            ->latest('id')
            ->get()
            ->map(fn (CustomerPaymentMethod $method) => $this->paymentMethodData($method))
            ->values();

        return response()->json(['data' => $methods]);
    }

    public function deletePaymentMethod(Request $request, CustomerPaymentMethod $paymentMethod): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        abort_unless($paymentMethod->customer_id === $customer->id, 404);
        $paymentMethod->delete();

        return response()->json(['data' => ['message' => 'Payment method removed.']]);
    }

    public function setDefaultPaymentMethod(Request $request, CustomerPaymentMethod $paymentMethod): JsonResponse
    {
        $customer = $this->authenticatedCustomer($request);
        abort_unless($paymentMethod->customer_id === $customer->id, 404);
        $customer->paymentMethods()->whereKeyNot($paymentMethod->getKey())->update(['is_default' => false]);
        $paymentMethod->update(['is_default' => true]);

        return response()->json(['data' => $this->paymentMethodData($paymentMethod->refresh())]);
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

    private function validatedAddress(Request $request, bool $creating = true): array
    {
        $data = $request->validate([
            'label' => ['nullable', 'string', 'max:32'],
            'recipient_name' => [$creating ? 'required' : 'sometimes', 'required', 'string', 'max:255'],
            'phone' => [$creating ? 'required' : 'sometimes', 'required', 'string', 'max:32'],
            'address_line_1' => [$creating ? 'required' : 'sometimes', 'required', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:120'],
            'region' => ['nullable', 'string', 'max:120'],
            'postal_code' => ['nullable', 'string', 'max:32'],
            'country' => [$creating ? 'required' : 'sometimes', 'required', 'string', 'size:2'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'is_default' => ['sometimes', 'boolean'],
        ]);

        $data['label'] = isset($data['label']) ? trim($data['label']) ?: null : null;
        $data['recipient_name'] = isset($data['recipient_name']) ? trim($data['recipient_name']) : null;
        $data['phone'] = isset($data['phone']) ? trim($data['phone']) : null;
        $data['address_line_1'] = isset($data['address_line_1']) ? trim($data['address_line_1']) : null;
        $data['address_line_2'] = isset($data['address_line_2']) ? trim($data['address_line_2']) ?: null : null;
        $data['city'] = isset($data['city']) ? trim($data['city']) ?: null : null;
        $data['region'] = isset($data['region']) ? trim($data['region']) ?: null : null;
        $data['postal_code'] = isset($data['postal_code']) ? trim($data['postal_code']) ?: null : null;
        $data['country'] = isset($data['country']) ? mb_strtoupper(trim($data['country'])) : null;
        $data['is_default'] = $data['is_default'] ?? false;

        return $data;
    }

    private function makeAddressDefault(Customer $customer, CustomerAddress $address): void
    {
        $customer->addresses()->whereKeyNot($address->getKey())->update(['is_default' => false]);
        $address->update(['is_default' => true]);
    }

    private function addressData(CustomerAddress $address): array
    {
        return [
            'id' => $address->id,
            'label' => $address->label,
            'recipient_name' => $address->recipient_name,
            'phone' => $address->phone,
            'address_line_1' => $address->address_line_1,
            'address_line_2' => $address->address_line_2,
            'city' => $address->city,
            'region' => $address->region,
            'postal_code' => $address->postal_code,
            'country' => $address->country,
            'latitude' => $address->latitude,
            'longitude' => $address->longitude,
            'is_default' => $address->is_default,
        ];
    }

    private function wishlistData(Wishlist $item): array
    {
        $product = $item->product;
        $media = $product?->media->first();

        return [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'name' => $product?->name,
            'slug' => $product?->slug,
            'price' => $product?->price,
            'currency' => 'GHS',
            'image' => $media ? ['url' => $media->url, 'alt' => $media->alt_text ?? $product?->name] : null,
        ];
    }

    private function paymentMethodData(CustomerPaymentMethod $method): array
    {
        return [
            'id' => $method->id,
            'provider' => $method->provider,
            'brand' => $method->brand,
            'last4' => $method->last4,
            'exp_month' => $method->exp_month,
            'exp_year' => $method->exp_year,
            'is_default' => $method->is_default,
        ];
    }

    private function linkCustomerSalesAndMergeDuplicates(Customer $account): void
    {
        $email = mb_strtolower(trim((string) ($account->account_email ?: $account->email)));
        if ($email === '') {
            return;
        }

        $duplicates = Customer::query()
            ->whereKeyNot($account->id)
            ->where(function ($query) use ($email) {
                $query->whereRaw('LOWER(account_email) = ?', [$email])
                    ->orWhereRaw('LOWER(email) = ?', [$email]);
            })
            ->get();

        $tables = [
            'sales',
            'carts',
            'customer_addresses',
            'wishlists',
            'customer_payment_methods',
            'loyalty_accounts',
            'channel_customers',
            'coupon_redemptions',
            'pos_holds',
            'product_reviews',
            'quotes',
            'sale_returns',
            'stock_notifications',
            'preorders',
            'customer_accounts',
        ];

        foreach ($duplicates as $duplicate) {
            foreach ($tables as $table) {
                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'customer_id')) {
                    continue;
                }

                try {
                    DB::table($table)
                        ->where('customer_id', $duplicate->id)
                        ->update(['customer_id' => $account->id]);
                } catch (\Throwable) {
                    // Keep the duplicate record if a table has a conflicting unique relationship.
                }
            }

            $duplicate->delete();
        }

        Sale::query()
            ->where('source', 'marketplace')
            ->whereRaw('LOWER(customer_email) = ?', [$email])
            ->update(['customer_id' => $account->id]);
    }

    private function authenticatedCustomer(Request $request): Customer
    {
        $customer = $request->user();
        abort_unless($customer instanceof Customer, 403);

        return $customer;
    }
}
