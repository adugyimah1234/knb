<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneRate;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\SaleService;
use App\Services\CouponRedemptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StoreApiController extends Controller
{
    public function cart(Request $request): JsonResponse
    {
        $cart = $this->cartForRequest($request, true);
        return $this->cartResponse($cart);
    }

    public function addItem(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'product_variant_id' => ['sometimes', 'nullable', 'integer', 'exists:product_variants,id'],
            'quantity' => ['sometimes', 'numeric', 'gt:0', 'decimal:0,3'],
        ]);
        $cart = $this->cartForRequest($request, true);
        $product = Product::query()->where('is_active', true)->findOrFail($data['product_id']);
        $variant = null;
        if (! empty($data['product_variant_id'])) {
            $variant = ProductVariant::query()
                ->where('product_id', $product->id)
                ->where('is_active', true)
                ->findOrFail($data['product_variant_id']);
        }
        $quantity = (float) ($data['quantity'] ?? 1);
        $item = CartItem::query()
            ->where('cart_id', $cart->id)
            ->where('product_id', $product->id)
            ->where('product_variant_id', $variant?->id)
            ->first();
        if ($item) {
            $item->update(['quantity' => (float) $item->quantity + $quantity]);
        } else {
            $item = CartItem::create([
                'cart_id' => $cart->id,
                'product_id' => $product->id,
                'product_variant_id' => $variant?->id,
                'quantity' => $quantity,
                'unit_price' => $variant?->price ?? $product->price,
            ]);
        }
        return $this->cartResponse($cart->refresh());
    }

    public function updateItem(Request $request, int $itemId): JsonResponse
    {
        $data = $request->validate(['quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3']]);
        $cart = $this->cartForRequest($request);
        $item = $cart->items()->findOrFail($itemId);
        $item->update(['quantity' => $data['quantity']]);
        return $this->cartResponse($cart->refresh());
    }

    public function removeItem(Request $request, int $itemId): JsonResponse
    {
        $cart = $this->cartForRequest($request);
        $cart->items()->findOrFail($itemId)->delete();
        return $this->cartResponse($cart->refresh());
    }

    public function applyCoupon(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:64']]);
        $cart = $this->cartForRequest($request);
        $coupon = Coupon::query()
            ->whereRaw('LOWER(code) = ?', [strtolower(trim($data['code']))])
            ->where('is_active', true)
            ->first();
        if (! $coupon) {
            throw ValidationException::withMessages(['code' => ['Coupon code is invalid or inactive.']]);
        }
        app(CouponRedemptionService::class)->assertAvailable($coupon, null, false, false);
        $cart->update(['coupon_id' => $coupon->id]);
        return $this->cartResponse($cart->refresh());
    }

    public function removeCoupon(Request $request): JsonResponse
    {
        $cart = $this->cartForRequest($request);
        $cart->update(['coupon_id' => null, 'discount_total' => 0]);
        return $this->cartResponse($cart->refresh());
    }

    public function updateCustomer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'billing_address' => ['sometimes', 'array'],
            'shipping_address' => ['sometimes', 'array'],
            'fulfillment_type' => ['sometimes', 'string', 'in:delivery,pickup'],
            'requested_delivery_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:today'],
        ]);
        $cart = $this->cartForRequest($request);
        $cart->update(array_intersect_key($data, array_flip([
            'billing_address',
            'shipping_address',
            'fulfillment_type',
            'requested_delivery_date',
        ])));
        return $this->cartResponse($cart->refresh());
    }

    public function shippingRates(Request $request): JsonResponse
    {
        $cart = $this->cartForRequest($request);
        return response()->json(['data' => $this->availableShippingRates($cart)->values()]);
    }

    public function selectShipping(Request $request): JsonResponse
    {
        $data = $request->validate([
            'method_code' => ['required', 'string', 'max:64'],
            'zone_rate_id' => ['sometimes', 'integer', 'exists:delivery_zone_rates,id'],
        ]);
        $cart = $this->cartForRequest($request);
        $rates = $this->availableShippingRates($cart)
            ->where('code', $data['method_code'])
            ->when(
                isset($data['zone_rate_id']),
                fn ($items) => $items->where('zone_rate_id', $data['zone_rate_id']),
            )
            ->sortBy('fee')
            ->values();
        $rate = $rates->first();
        if (! $rate) {
            throw ValidationException::withMessages(['method_code' => ['The shipping method is not available for this address and cart.']]);
        }
        $cart->update([
            'shipping_method_code' => $rate['code'],
            'shipping_zone_rate_id' => $rate['zone_rate_id'],
            'shipping_total' => $rate['fee'],
        ]);
        return $this->cartResponse($cart->refresh());
    }

    public function checkout(
        Request $request,
        SaleService $saleService,
        CouponRedemptionService $couponRedemptionService,
    ): JsonResponse
    {
        $data = $request->validate([
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:32'],
        ]);
        $cart = $this->cartForRequest($request);
        $accountCustomer = $request->user('sanctum');
        $accountCustomer = $accountCustomer instanceof Customer ? $accountCustomer : null;
        $sale = DB::transaction(function () use ($cart, $saleService, $couponRedemptionService, $data, $accountCustomer) {
            $cart = Cart::query()->lockForUpdate()->findOrFail($cart->id);
            if ($cart->status !== 'active' || $cart->expires_at?->isPast()) {
                throw ValidationException::withMessages(['cart' => ['Cart token is missing or expired.']]);
            }
            $cart->load(['items.product', 'items.variant', 'coupon']);
            if ($cart->items->isEmpty()) {
                throw ValidationException::withMessages(['cart' => ['The cart is empty.']]);
            }

            $billingAddress = $cart->billing_address ?? [];
            $shippingAddress = $cart->shipping_address ?? [];
            $customerEmail = $accountCustomer?->account_email ?? $data['customer_email'] ?? ($billingAddress['email'] ?? null);
            $customerName = $accountCustomer?->name
                ?? $data['customer_name']
                ?? (trim(($billingAddress['first_name'] ?? '').' '.($billingAddress['last_name'] ?? '')) ?: null);
            $customerPhone = $accountCustomer?->phone ?? $data['customer_phone'] ?? ($billingAddress['phone'] ?? null);
            if ($accountCustomer) {
                $billingAddress['email'] = $accountCustomer->account_email;
                $billingAddress['phone'] = $accountCustomer->phone;
                $shippingAddress['email'] = $accountCustomer->account_email;
                $shippingAddress['phone'] = $accountCustomer->phone;
            }
            $customer = $accountCustomer ?? ($customerEmail
                ? Customer::query()->firstOrCreate(
                    ['email' => $customerEmail],
                    [
                        'name' => $customerName ?: 'Store Customer',
                        'phone' => $customerPhone,
                    ],
                )
                : null);

            $coupon = null;
            if ($cart->coupon_id) {
                $coupon = $couponRedemptionService->assertAvailable(
                    $cart->coupon,
                    $customer,
                    true,
                );
            }
            $calculated = $this->calculate($cart);
            $sale = $saleService->create([
                'customer_id' => $customer?->id,
                'coupon_id' => $coupon?->id,
                'customer_name' => $customerName ?? $customer?->name,
                'customer_phone' => $customerPhone ?? $customer?->phone,
                'customer_email' => $customerEmail ?? $customer?->email,
                'billing_address' => $billingAddress,
                'shipping_address' => $shippingAddress,
                'discount_total' => $calculated['discount_total'],
                'shipping_total' => $calculated['shipping_total'],
                'payment_method' => 'online',
                'status' => 'pending',
                'source' => 'marketplace',
                'delivery_status' => 'pending',
                'tracking_token' => (string) Str::uuid(),
                'items' => $cart->items->map(fn (CartItem $item) => [
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'quantity' => $item->quantity,
                    'discount_amount' => number_format(
                        ($calculated['line_discount_cents'][$item->id] ?? 0) / 100,
                        2,
                        '.',
                        '',
                    ),
                ])->all(),
            ], null);
            if ($customer) {
                $cart->update(['customer_id' => $customer->id]);
            }
            $cart->update(['status' => 'converted']);
            $cart->items()->delete();
            foreach ([
                'billing' => $billingAddress,
                'shipping' => $shippingAddress,
            ] as $addressType => $address) {
                if ($address) {
                    $sale->addresses()->create(array_merge(
                        ['address_type' => $addressType],
                        collect($address)->only([
                            'first_name', 'last_name', 'company', 'address_line_1',
                            'address_line_2', 'city', 'state', 'postcode', 'country',
                            'email', 'phone',
                        ])->all(),
                    ));
                }
            }
            return $sale->refresh();
        });

        return response()->json([
            'data' => [
                'sale_number' => $sale->sale_number,
                'tracking_token' => $sale->tracking_token,
                'status' => $sale->status,
                'total' => $sale->total,
            ],
        ], 201);
    }

    private function cartForRequest(Request $request, bool $create = false): Cart
    {
        $token = $request->header('X-Cart-Token');
        $cart = $token
            ? Cart::query()
                ->where('cart_token', $token)
                ->where('status', 'active')
                ->where('expires_at', '>', now())
                ->first()
            : null;
        if (! $cart && $create && ! $token) {
            $cart = Cart::create([
                'session_token' => (string) Str::uuid(),
                'cart_token' => (string) Str::uuid(),
                'currency' => 'GHS',
                'status' => 'active',
                'expires_at' => now()->addDays(30),
            ]);
        }
        if (! $cart) {
            throw ValidationException::withMessages(['cart' => ['Cart token is missing or expired.']]);
        }
        return $cart;
    }

    private function cartResponse(Cart $cart): JsonResponse
    {
        $cart->load(['items.product', 'items.variant', 'coupon']);
        $calculated = $this->calculate($cart);
        unset($calculated['line_discount_cents']);
        $response = response()->json([
            'data' => [
                'cart_token' => $cart->cart_token,
                'currency' => $cart->currency,
                'items' => $cart->items->map(fn (CartItem $item) => [
                    'key' => (string) $item->id,
                    'product_id' => $item->product_id,
                    'variant_id' => $item->product_variant_id,
                    'name' => $item->variant ? $item->product->name.' - '.$item->variant->sku : $item->product->name,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'line_total' => number_format((float) $item->unit_price * (float) $item->quantity, 2, '.', ''),
                ]),
                'coupons' => $cart->coupon ? [['code' => $cart->coupon->code]] : [],
                'billing_address' => $cart->billing_address,
                'shipping_address' => $cart->shipping_address,
                'shipping_method' => $cart->shipping_method_code,
                'shipping_rate_id' => $cart->shipping_zone_rate_id,
                'totals' => $calculated,
            ],
        ]);
        return $response->header('X-Cart-Token', $cart->cart_token);
    }

    private function calculate(Cart $cart): array
    {
        $subtotalCents = 0;
        foreach ($cart->items as $item) {
            $subtotalCents += (int) round((float) $item->unit_price * 100 * (float) $item->quantity);
        }
        $discountCents = 0;
        if ($cart->coupon) {
            $coupon = $cart->coupon;
            if ((float) $coupon->minimum_order_amount <= $subtotalCents / 100) {
                $discountCents = match ($coupon->type) {
                    'percent' => (int) round($subtotalCents * (float) $coupon->value / 100),
                    'fixed_product' => $cart->items->sum(fn (CartItem $item) => min(
                        (int) round((float) $item->unit_price * 100 * (float) $item->quantity),
                        (int) round((float) $coupon->value * 100 * (float) $item->quantity),
                    )),
                    default => (int) round((float) $coupon->value * 100),
                };
                if ($coupon->maximum_discount_amount !== null) {
                    $discountCents = min($discountCents, (int) round((float) $coupon->maximum_discount_amount * 100));
                }
                $discountCents = min($discountCents, $subtotalCents);
            }
        }
        $lineDiscountCents = [];
        $allocatedDiscountCents = 0;
        $discountWeights = $cart->items->mapWithKeys(function (CartItem $item) use ($cart) {
            $lineCents = (int) round((float) $item->unit_price * 100 * (float) $item->quantity);
            $weight = $cart->coupon?->type === 'fixed_product'
                ? min(
                    $lineCents,
                    (int) round((float) $cart->coupon->value * 100 * (float) $item->quantity),
                )
                : $lineCents;

            return [$item->id => $weight];
        });
        $weightTotal = $discountWeights->sum();
        foreach ($cart->items as $index => $item) {
            $lineCents = (int) round((float) $item->unit_price * 100 * (float) $item->quantity);
            if ($weightTotal > 0) {
                $lineDiscount = (int) floor($discountCents * $discountWeights[$item->id] / $weightTotal);
                if ($index === $cart->items->count() - 1) {
                    $lineDiscount = $discountCents - $allocatedDiscountCents;
                }
                $lineDiscount = min($lineDiscount, $lineCents);
            } else {
                $lineDiscount = 0;
            }
            $lineDiscountCents[$item->id] = $lineDiscount;
            $allocatedDiscountCents += $lineDiscount;
        }
        $unallocatedDiscountCents = $discountCents - $allocatedDiscountCents;
        foreach ($cart->items as $item) {
            if ($unallocatedDiscountCents <= 0) {
                break;
            }
            $lineCents = (int) round((float) $item->unit_price * 100 * (float) $item->quantity);
            $remainingLineCents = $lineCents - ($lineDiscountCents[$item->id] ?? 0);
            $additionalDiscountCents = min($unallocatedDiscountCents, $remainingLineCents);
            $lineDiscountCents[$item->id] = ($lineDiscountCents[$item->id] ?? 0) + $additionalDiscountCents;
            $unallocatedDiscountCents -= $additionalDiscountCents;
        }
        $taxCents = 0;
        foreach ($cart->items as $item) {
            $lineCents = (int) round((float) $item->unit_price * 100 * (float) $item->quantity);
            $taxBaseCents = max(0, $lineCents - ($lineDiscountCents[$item->id] ?? 0));
            $lineTaxCents = 0;
            $taxRates = $item->product->taxRates()->where('is_active', true)->orderBy('position')->orderBy('id')->get();
            foreach ($taxRates as $taxRate) {
                $base = $taxBaseCents + ($taxRate->is_compound ? $lineTaxCents : 0);
                $lineTaxCents += (int) round($base * (float) $taxRate->rate / 100);
            }
            $taxCents += $lineTaxCents;
        }
        $shippingCents = (int) round((float) $cart->shipping_total * 100);
        $cartUpdates = ['discount_total' => $discountCents / 100];
        if ($cart->shipping_zone_rate_id !== null) {
            $selectedRate = $this->availableShippingRates($cart)
                ->firstWhere('zone_rate_id', $cart->shipping_zone_rate_id);
            if ($selectedRate) {
                $shippingCents = (int) round((float) $selectedRate['fee'] * 100);
                $cartUpdates['shipping_total'] = number_format($shippingCents / 100, 2, '.', '');
            } else {
                $shippingCents = 0;
                $cartUpdates['shipping_method_code'] = null;
                $cartUpdates['shipping_zone_rate_id'] = null;
                $cartUpdates['shipping_total'] = '0.00';
            }
        }
        $cart->update($cartUpdates);
        return [
            'subtotal' => number_format($subtotalCents / 100, 2, '.', ''),
            'tax_total' => number_format($taxCents / 100, 2, '.', ''),
            'discount_total' => number_format($discountCents / 100, 2, '.', ''),
            'shipping_total' => number_format($shippingCents / 100, 2, '.', ''),
            'total' => number_format(max(0, $subtotalCents - $discountCents + $taxCents + $shippingCents) / 100, 2, '.', ''),
            'line_discount_cents' => $lineDiscountCents,
        ];
    }

    private function availableShippingRates(Cart $cart): \Illuminate\Support\Collection
    {
        $address = $cart->shipping_address ?? [];
        $fulfillmentType = $cart->fulfillment_type ?? 'delivery';
        $country = strtoupper(trim((string) ($address['country'] ?? '')));
        $region = strtolower(trim((string) ($address['state'] ?? $address['region'] ?? '')));
        $postalCode = strtolower(trim((string) ($address['postcode'] ?? '')));
        $items = $cart->items()->with(['product', 'variant'])->get();
        $weight = $items->sum(fn (CartItem $item) =>
            (float) ($item->variant?->weight ?? $item->product->weight ?? 0) * (float) $item->quantity
        );
        $subtotalCents = $items->sum(fn (CartItem $item) =>
            (int) round((float) $item->unit_price * 100 * (float) $item->quantity)
        );
        $physicalItems = $items->filter(fn (CartItem $item) => ! $item->product->virtual);
        if ($physicalItems->isEmpty()) {
            return collect();
        }

        $zoneQuery = DeliveryZone::query()->where('is_active', true);
        $matchingZoneIds = $fulfillmentType === 'pickup'
            ? $zoneQuery->pluck('id')
            : $zoneQuery->get()
            ->filter(function (DeliveryZone $zone) use ($country, $region, $postalCode) {
                $regions = collect($zone->regions ?? [])->map(fn ($value) => strtolower(trim((string) $value)));
                $postcodes = collect($zone->postal_codes ?? [])->map(fn ($value) => strtolower(trim((string) $value)));
                $regionMatches = $regions->isEmpty()
                    || ($region !== '' && $regions->contains($region))
                    || ($country !== '' && $regions->contains(strtolower($country)));
                $postalMatches = $postcodes->isEmpty()
                    || ($postalCode !== '' && $postcodes->contains($postalCode));

                return $regionMatches && $postalMatches;
            })
            ->pluck('id');

        return DeliveryZoneRate::query()
            ->with(['method', 'zone'])
            ->whereIn('delivery_zone_id', $matchingZoneIds)
            ->get()
            ->filter(function (DeliveryZoneRate $rate) use ($weight, $fulfillmentType) {
                return $rate->method?->is_active
                    && $rate->method->fulfillment_type === $fulfillmentType
                    && $weight >= (float) $rate->minimum_weight
                    && ($rate->maximum_weight === null || $weight <= (float) $rate->maximum_weight);
            })
            ->map(function (DeliveryZoneRate $rate) use ($subtotalCents) {
                $method = $rate->method;
                $feeCents = (int) round(((float) $method->base_fee + (float) $rate->fee) * 100);
                if (
                    $method->free_delivery_minimum !== null
                    && $subtotalCents >= (int) round((float) $method->free_delivery_minimum * 100)
                ) {
                    $feeCents = 0;
                }

                return [
                    'zone_rate_id' => $rate->id,
                    'zone' => $rate->zone?->name,
                    'code' => $method->code,
                    'name' => $method->name,
                    'fee' => number_format($feeCents / 100, 2, '.', ''),
                    'estimated_days' => $method->estimated_days_min.'-'.$method->estimated_days_max,
                    'fulfillment_type' => $method->fulfillment_type,
                    'pickup_address' => $method->pickup_address,
                ];
            })
            ->sortBy('fee')
            ->values();
    }
}
