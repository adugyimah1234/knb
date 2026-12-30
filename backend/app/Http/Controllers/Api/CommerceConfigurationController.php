<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\DeliveryMethod;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneRate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CommerceConfigurationController extends Controller
{
    public function coupons(Request $request): JsonResponse
    {
        $coupons = Coupon::query()
            ->when($request->filled('q'), fn ($query) => $query->where('code', 'like', '%'.$request->string('q').'%'))
            ->latest()
            ->paginate(min($request->integer('per_page', 25), 100));
        return response()->json(['data' => $coupons]);
    }

    public function storeCoupon(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64', 'unique:coupons,code'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['required', Rule::in(['percent', 'fixed_cart', 'fixed_product'])],
            'value' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'minimum_order_amount' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'maximum_discount_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'usage_limit' => ['nullable', 'integer', 'min:1'],
            'usage_limit_per_customer' => ['nullable', 'integer', 'min:1'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $data['code'] = strtoupper(trim($data['code']));
        return response()->json(['data' => Coupon::create($data)], 201);
    }

    public function updateCoupon(Request $request, Coupon $coupon): JsonResponse
    {
        $data = $request->validate([
            'code' => ['sometimes', 'string', 'max:64', Rule::unique('coupons', 'code')->ignore($coupon->id)],
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['sometimes', Rule::in(['percent', 'fixed_cart', 'fixed_product'])],
            'value' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'minimum_order_amount' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'maximum_discount_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'usage_limit' => ['nullable', 'integer', 'min:1'],
            'usage_limit_per_customer' => ['nullable', 'integer', 'min:1'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['code'])) $data['code'] = strtoupper(trim($data['code']));
        $coupon->update($data);
        return response()->json(['data' => $coupon->refresh()]);
    }

    public function zones(): JsonResponse
    {
        return response()->json([
            'data' => DeliveryZone::query()
                ->with(['rates.method'])
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function storeZone(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:64', 'unique:delivery_zones,code'],
            'description' => ['nullable', 'string', 'max:2000'],
            'postal_codes' => ['nullable', 'array'],
            'postal_codes.*' => ['string', 'max:32'],
            'regions' => ['nullable', 'array'],
            'regions.*' => ['string', 'max:64'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $zone = DeliveryZone::create($data);
        return response()->json(['data' => $zone], 201);
    }

    public function methods(): JsonResponse
    {
        return response()->json(['data' => DeliveryMethod::query()->orderBy('name')->get()]);
    }

    public function storeMethod(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:64', 'unique:delivery_methods,code'],
            'provider' => ['sometimes', 'string', 'max:32'],
            'fulfillment_type' => ['sometimes', 'string', 'in:delivery,pickup'],
            'pickup_address' => ['nullable', 'array'],
            'base_fee' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'free_delivery_minimum' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'estimated_days_min' => ['sometimes', 'integer', 'min:0'],
            'estimated_days_max' => ['sometimes', 'integer', 'min:0', 'gte:estimated_days_min'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        return response()->json(['data' => DeliveryMethod::create($data)], 201);
    }

    public function storeZoneRate(Request $request, DeliveryZone $zone): JsonResponse
    {
        $data = $request->validate([
            'delivery_method_id' => ['required', 'integer', 'exists:delivery_methods,id'],
            'minimum_weight' => ['sometimes', 'numeric', 'min:0', 'decimal:0,3'],
            'maximum_weight' => ['nullable', 'numeric', 'gt:0', 'decimal:0,3'],
            'fee' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
        ]);
        $rate = $zone->rates()->create($data);
        return response()->json(['data' => $rate->load('method')], 201);
    }
}
