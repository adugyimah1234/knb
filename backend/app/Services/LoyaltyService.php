<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyProgramSetting;
use App\Models\LoyaltyTransaction;
use App\Models\Refund;
use App\Models\Sale;
use App\Models\SalePayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LoyaltyService
{
    public function quoteRedemption(
        int $customerId,
        float $points,
        float $exchangeRate,
        int $saleTotalBaseCents,
    ): array {
        $settings = LoyaltyProgramSetting::query()->lockForUpdate()->findOrFail(1);
        $account = LoyaltyAccount::query()
            ->where('customer_id', $customerId)
            ->lockForUpdate()
            ->first();

        if (! $settings->is_enabled || (float) $settings->redemption_points_per_base_currency <= 0) {
            throw ValidationException::withMessages([
                'points_to_redeem' => ['Loyalty redemption is not enabled.'],
            ]);
        }
        if (! $account || $points > (float) $account->points_balance) {
            throw ValidationException::withMessages([
                'points_to_redeem' => ['The customer does not have enough loyalty points.'],
            ]);
        }
        if ($exchangeRate <= 0) {
            throw new \LogicException('A positive exchange rate is required to redeem loyalty points.');
        }

        $saleAmountCents = (int) floor(
            ($points / (float) $settings->redemption_points_per_base_currency / $exchangeRate * 100) + 0.00000001
        );
        $baseAmountCents = (int) round($saleAmountCents * $exchangeRate);
        if ($saleAmountCents < 1 || $baseAmountCents < 1) {
            throw ValidationException::withMessages([
                'points_to_redeem' => ['The requested points are worth less than the minimum currency unit.'],
            ]);
        }
        if ($baseAmountCents > $saleTotalBaseCents) {
            throw ValidationException::withMessages([
                'points_to_redeem' => ['Loyalty points cannot cover more than the sale total.'],
            ]);
        }

        return [
            'account_id' => $account->id,
            'points' => number_format($points, 3, '.', ''),
            'amount' => number_format($saleAmountCents / 100, 2, '.', ''),
            'amount_base' => number_format($baseAmountCents / 100, 2, '.', ''),
            'amount_base_cents' => $baseAmountCents,
        ];
    }

    public function redeemForSale(Sale $sale, array $redemption): LoyaltyTransaction
    {
        $account = LoyaltyAccount::query()->lockForUpdate()->findOrFail($redemption['account_id']);
        $points = (float) $redemption['points'];
        if ($sale->customer_id !== $account->customer_id || $points > (float) $account->points_balance) {
            throw ValidationException::withMessages([
                'points_to_redeem' => ['The customer loyalty balance changed before checkout could complete.'],
            ]);
        }

        $account->update([
            'points_balance' => number_format((float) $account->points_balance - $points, 3, '.', ''),
        ]);

        return $account->transactions()->create([
            'sale_id' => $sale->id,
            'points' => number_format(-$points, 3, '.', ''),
            'type' => 'redemption',
            'description' => 'Points redeemed on sale '.$sale->sale_number,
        ]);
    }

    public function awardForSale(Sale $sale): ?LoyaltyTransaction
    {
        if ($sale->status !== 'paid' || ! $sale->customer_id) {
            return null;
        }

        $settings = LoyaltyProgramSetting::query()->find(1);
        $points = round((float) $sale->base_total * (float) ($settings?->points_per_base_currency ?? 0), 3);
        if (! $settings?->is_enabled || $points <= 0) {
            return null;
        }

        return DB::transaction(function () use ($sale, $points) {
            $lockedSale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            $customer = Customer::query()->lockForUpdate()->findOrFail($lockedSale->customer_id);
            $account = LoyaltyAccount::query()->firstOrCreate(
                ['customer_id' => $customer->id],
                ['points_balance' => 0, 'lifetime_points' => 0],
            );
            $account = LoyaltyAccount::query()->lockForUpdate()->findOrFail($account->id);
            $existing = $account->transactions()
                ->where('sale_id', $lockedSale->id)
                ->where('type', 'earn')
                ->first();
            if ($existing) {
                return $existing;
            }

            $account->update([
                'points_balance' => number_format((float) $account->points_balance + $points, 3, '.', ''),
                'lifetime_points' => number_format((float) $account->lifetime_points + $points, 3, '.', ''),
            ]);

            return $account->transactions()->create([
                'sale_id' => $lockedSale->id,
                'points' => number_format($points, 3, '.', ''),
                'type' => 'earn',
                'description' => 'Points earned from sale '.$lockedSale->sale_number,
            ]);
        });
    }

    public function reverseForRefund(Refund $refund): void
    {
        $sale = Sale::query()->lockForUpdate()->findOrFail($refund->sale_id);
        if (! $sale->customer_id || (float) $sale->base_total <= 0) {
            return;
        }

        $account = LoyaltyAccount::query()
            ->where('customer_id', $sale->customer_id)
            ->lockForUpdate()
            ->first();
        if (! $account) {
            return;
        }

        $earned = (float) $account->transactions()
            ->where('sale_id', $sale->id)
            ->where('type', 'earn')
            ->sum('points');
        if ($earned <= 0) {
            return;
        }

        $refundedBase = (float) Refund::query()
            ->where('sale_id', $sale->id)
            ->where('status', 'completed')
            ->get()
            ->sum(fn (Refund $completedRefund) => (float) $completedRefund->amount * (float) $sale->exchange_rate);
        $targetReversal = min($earned, round($earned * $refundedBase / (float) $sale->base_total, 3));
        $alreadyReversed = abs((float) $account->transactions()
            ->where('sale_id', $sale->id)
            ->where('type', 'refund_reversal')
            ->sum('points'));
        $reversal = round($targetReversal - $alreadyReversed, 3);
        if ($reversal <= 0) {
            return;
        }

        $account->update([
            'points_balance' => number_format((float) $account->points_balance - $reversal, 3, '.', ''),
        ]);
        $account->transactions()->create([
            'sale_id' => $sale->id,
            'points' => number_format(-$reversal, 3, '.', ''),
            'type' => 'refund_reversal',
            'description' => 'Points reversed for completed refund '.$refund->refund_number,
        ]);
    }

    public function reinstateRedeemedPoints(Sale $sale): void
    {
        if (! $sale->customer_id) {
            return;
        }

        $account = LoyaltyAccount::query()
            ->where('customer_id', $sale->customer_id)
            ->lockForUpdate()
            ->first();
        if (! $account) {
            throw new \LogicException('A loyalty redemption refund has no loyalty account.');
        }

        $redeemedPoints = abs((float) $account->transactions()
            ->where('sale_id', $sale->id)
            ->where('type', 'redemption')
            ->sum('points'));
        $redeemedAmountCents = (int) round((float) SalePayment::query()
            ->where('sale_id', $sale->id)
            ->where('method', 'loyalty_redemption')
            ->sum('amount') * 100);
        if ($redeemedPoints <= 0 || $redeemedAmountCents <= 0) {
            return;
        }

        $refundedAmountCents = (int) round((float) Refund::query()
            ->where('sale_id', $sale->id)
            ->where('method', 'loyalty_points')
            ->where('status', 'completed')
            ->sum('amount') * 100);
        $targetReinstatement = min(
            $redeemedPoints,
            round($redeemedPoints * $refundedAmountCents / $redeemedAmountCents, 3),
        );
        $alreadyReinstated = (float) $account->transactions()
            ->where('sale_id', $sale->id)
            ->where('type', 'refund_reinstatement')
            ->sum('points');
        $points = round($targetReinstatement - $alreadyReinstated, 3);
        if ($points <= 0) {
            return;
        }

        $account->update([
            'points_balance' => number_format((float) $account->points_balance + $points, 3, '.', ''),
        ]);
        $account->transactions()->create([
            'sale_id' => $sale->id,
            'points' => number_format($points, 3, '.', ''),
            'type' => 'refund_reinstatement',
            'description' => 'Redeemed points restored for refunded sale '.$sale->sale_number,
        ]);
    }

    public function adjust(Customer $customer, float $points, string $reason): LoyaltyTransaction
    {
        if ($points === 0.0) {
            throw ValidationException::withMessages(['points' => ['An adjustment must change the points balance.']]);
        }

        return DB::transaction(function () use ($customer, $points, $reason) {
            $lockedCustomer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $account = LoyaltyAccount::query()->firstOrCreate(
                ['customer_id' => $lockedCustomer->id],
                ['points_balance' => 0, 'lifetime_points' => 0],
            );
            $account = LoyaltyAccount::query()->lockForUpdate()->findOrFail($account->id);
            $newBalance = round((float) $account->points_balance + $points, 3);
            if ($newBalance < 0) {
                throw ValidationException::withMessages(['points' => ['An adjustment cannot make the points balance negative.']]);
            }
            $account->update([
                'points_balance' => number_format($newBalance, 3, '.', ''),
            ]);

            return $account->transactions()->create([
                'points' => number_format($points, 3, '.', ''),
                'type' => 'adjustment',
                'description' => $reason,
            ]);
        });
    }
}
