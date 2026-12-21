<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Customer;
use App\Models\Sale;
use Illuminate\Validation\ValidationException;

class CouponRedemptionService
{
    public function assertAvailable(
        Coupon $coupon,
        ?Customer $customer = null,
        bool $lock = false,
        bool $requireCustomer = true,
    ): Coupon
    {
        if ($lock) {
            $coupon = Coupon::query()->lockForUpdate()->findOrFail($coupon->id);
        }

        if (
            ! $coupon->is_active
            || ($coupon->starts_at && $coupon->starts_at->isFuture())
            || ($coupon->ends_at && $coupon->ends_at->isPast())
        ) {
            throw ValidationException::withMessages([
                'code' => ['Coupon code is not currently valid.'],
            ]);
        }

        $redemptions = CouponRedemption::query()->where('coupon_id', $coupon->id);
        if ($coupon->usage_limit !== null && $redemptions->count() >= $coupon->usage_limit) {
            throw ValidationException::withMessages([
                'code' => ['Coupon code has reached its usage limit.'],
            ]);
        }

        if ($coupon->usage_limit_per_customer !== null) {
            if (! $customer) {
                if ($requireCustomer) {
                    throw ValidationException::withMessages([
                        'customer_email' => ['An email address is required to use this coupon.'],
                    ]);
                }
            } else {
                $customerRedemptions = CouponRedemption::query()
                    ->where('coupon_id', $coupon->id)
                    ->where('customer_id', $customer->id)
                    ->count();
                if ($customerRedemptions >= $coupon->usage_limit_per_customer) {
                    throw ValidationException::withMessages([
                        'code' => ['This customer has already used the coupon the maximum number of times.'],
                    ]);
                }
            }
        }

        return $coupon;
    }

    public function recordPaidSale(Sale $sale): ?CouponRedemption
    {
        if (! $sale->coupon_id || (float) $sale->discount_total <= 0) {
            return null;
        }

        $existing = CouponRedemption::query()->where('sale_id', $sale->id)->first();
        if ($existing) {
            return $existing;
        }

        $coupon = Coupon::query()->lockForUpdate()->findOrFail($sale->coupon_id);
        $customer = $sale->customer_id ? Customer::query()->find($sale->customer_id) : null;
        $this->assertAvailable($coupon, $customer);

        return CouponRedemption::create([
            'coupon_id' => $coupon->id,
            'customer_id' => $customer?->id,
            'sale_id' => $sale->id,
            'discount_amount' => $sale->discount_total,
        ]);
    }
}
