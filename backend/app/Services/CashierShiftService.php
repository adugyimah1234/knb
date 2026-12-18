<?php

namespace App\Services;

use App\Models\CashierShift;
use App\Models\CashMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CashierShiftService
{
    public function open(User $cashier, array $attributes): CashierShift
    {
        return DB::transaction(function () use ($cashier, $attributes) {
            User::query()->lockForUpdate()->findOrFail($cashier->id);

            if (CashierShift::query()
                ->where('cashier_id', $cashier->id)
                ->where('status', 'open')
                ->exists()) {
                throw ValidationException::withMessages([
                    'shift' => ['This cashier already has an open shift.'],
                ]);
            }

            return CashierShift::create([
                'shift_number' => 'CS-'.now()->format('ymd').'-'.Str::upper(Str::random(8)),
                'cashier_id' => $cashier->id,
                'store_location_id' => $attributes['store_location_id'] ?? null,
                'opened_at' => now(),
                'opening_float' => $attributes['opening_float'],
                'expected_cash' => $attributes['opening_float'],
                'status' => 'open',
            ])->load('cashier:id,name');
        });
    }

    public function close(CashierShift $shift, array $attributes, User $actor): array
    {
        return DB::transaction(function () use ($shift, $attributes, $actor) {
            $lockedShift = CashierShift::query()->lockForUpdate()->findOrFail($shift->id);
            if ($lockedShift->status !== 'open') {
                throw ValidationException::withMessages([
                    'shift' => ['Only open shifts can be closed.'],
                ]);
            }

            $summary = $this->cashSummary($lockedShift);
            $countedCents = $this->toCents($attributes['counted_cash']);
            $differenceCents = $countedCents - $summary['expected_cash_cents'];

            $lockedShift->update([
                'closed_by' => $actor->id,
                'closed_at' => now(),
                'expected_cash' => $this->fromCents($summary['expected_cash_cents']),
                'counted_cash' => $this->fromCents($countedCents),
                'cash_difference' => $this->fromCents($differenceCents),
                'closing_note' => $attributes['closing_note'] ?? null,
                'status' => 'closed',
            ]);

            return [
                'shift' => $lockedShift->refresh()->load(['cashier:id,name', 'closedBy:id,name']),
                'cash_summary' => $this->publicCashSummary($summary, $countedCents, $differenceCents),
            ];
        });
    }

    public function recordMovement(CashierShift $shift, array $attributes, User $actor): array
    {
        return DB::transaction(function () use ($shift, $attributes, $actor) {
            $lockedShift = CashierShift::query()->lockForUpdate()->findOrFail($shift->id);
            if ($lockedShift->status !== 'open') {
                throw ValidationException::withMessages([
                    'shift' => ['Cash movements can only be recorded on an open shift.'],
                ]);
            }

            $amountCents = $this->toCents($attributes['amount']);
            if ($attributes['type'] === 'cash_out') {
                $this->assertCashAvailable($lockedShift, $attributes['amount'], 'Cash-out cannot exceed the expected drawer balance.');
            }

            $movement = CashMovement::create([
                'cashier_shift_id' => $lockedShift->id,
                'user_id' => $actor->id,
                'type' => $attributes['type'],
                'amount' => $attributes['amount'],
                'reference' => $attributes['reference'] ?? null,
                'description' => $attributes['description'],
            ]);

            return [
                'movement' => $movement,
                'cash_summary' => $this->publicCashSummary($this->cashSummary($lockedShift)),
            ];
        });
    }

    public function assertCashAvailable(CashierShift $shift, string|int|float $amount, string $message): void
    {
        $summary = $this->cashSummary($shift);
        if ($this->toCents($amount) > $summary['expected_cash_cents']) {
            throw ValidationException::withMessages(['amount' => [$message]]);
        }
    }

    public function cashSummary(CashierShift $shift): array
    {
        return $this->cashSummariesFor(collect([$shift]))[$shift->id];
    }

    public function cashSummariesFor(Collection $shifts): array
    {
        if ($shifts->isEmpty()) {
            return [];
        }

        $shiftIds = $shifts->pluck('id')->all();
        $payments = DB::table('sale_payments')
            ->whereIn('cashier_shift_id', $shiftIds)
            ->where('method', 'cash')
            ->select('cashier_shift_id')
            ->selectRaw('SUM(amount_base) as cash_sales')
            ->groupBy('cashier_shift_id')
            ->get()
            ->keyBy('cashier_shift_id');
        $refunds = DB::table('refunds')
            ->join('sales', 'sales.id', '=', 'refunds.sale_id')
            ->whereIn('refunds.cashier_shift_id', $shiftIds)
            ->where('refunds.method', 'cash')
            ->where('refunds.status', 'completed')
            ->select('refunds.cashier_shift_id')
            ->selectRaw('SUM(refunds.amount * sales.exchange_rate) as cash_refunds')
            ->groupBy('refunds.cashier_shift_id')
            ->get()
            ->keyBy('cashier_shift_id');
        $movements = DB::table('cash_movements')
            ->whereIn('cashier_shift_id', $shiftIds)
            ->select('cashier_shift_id')
            ->selectRaw("SUM(CASE WHEN type = 'cash_in' THEN amount ELSE 0 END) as cash_in")
            ->selectRaw("SUM(CASE WHEN type = 'cash_out' THEN amount ELSE 0 END) as cash_out")
            ->groupBy('cashier_shift_id')
            ->get()
            ->keyBy('cashier_shift_id');

        $summaries = [];
        foreach ($shifts as $shift) {
            $cashSalesCents = $this->toCents($payments->get($shift->id)?->cash_sales);
            $cashRefundsCents = $this->toCents($refunds->get($shift->id)?->cash_refunds);
            $cashInCents = $this->toCents($movements->get($shift->id)?->cash_in);
            $cashOutCents = $this->toCents($movements->get($shift->id)?->cash_out);
            $openingCents = $this->toCents($shift->opening_float);

            $summaries[$shift->id] = [
                'opening_float_cents' => $openingCents,
                'cash_sales_cents' => $cashSalesCents,
                'cash_refunds_cents' => $cashRefundsCents,
                'cash_in_cents' => $cashInCents,
                'cash_out_cents' => $cashOutCents,
                'expected_cash_cents' => $openingCents + $cashSalesCents - $cashRefundsCents + $cashInCents - $cashOutCents,
            ];
        }

        return $summaries;
    }

    public function publicCashSummary(array $summary, ?int $countedCents = null, ?int $differenceCents = null): array
    {
        return [
            'opening_float' => $this->fromCents($summary['opening_float_cents']),
            'cash_sales' => $this->fromCents($summary['cash_sales_cents']),
            'cash_refunds' => $this->fromCents($summary['cash_refunds_cents']),
            'cash_in' => $this->fromCents($summary['cash_in_cents']),
            'cash_out' => $this->fromCents($summary['cash_out_cents']),
            'expected_cash' => $this->fromCents($summary['expected_cash_cents']),
            'counted_cash' => $countedCents === null ? null : $this->fromCents($countedCents),
            'difference' => $differenceCents === null ? null : $this->fromCents($differenceCents),
        ];
    }

    public function canManageAll(User $user): bool
    {
        return $user->role === 'admin'
            || $user->roles()->whereIn('slug', ['admin', 'manager'])->exists();
    }

    private function toCents(string|int|float|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private function fromCents(int $amount): string
    {
        return number_format($amount / 100, 2, '.', '');
    }
}
