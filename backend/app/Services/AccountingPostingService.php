<?php

namespace App\Services;

use App\Models\AccountingPostingEvent;
use App\Models\AccountingPostingRule;
use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\Sale;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AccountingPostingService
{
    public function recordPaidPayrollRun(PayrollRun $payrollRun): ?AccountingPostingEvent
    {
        if ($payrollRun->status !== 'paid' || ! $payrollRun->id) {
            return null;
        }

        $items = $payrollRun->items()->with('payout')->get();
        $amounts = [
            'payroll_gross' => number_format((float) $items->sum('gross_pay'), 2, '.', ''),
            'payroll_employee_deductions' => number_format((float) $items->sum('total_deductions'), 2, '.', ''),
            'payroll_employer_contributions_expense' => number_format((float) $items->sum('total_employer_contributions'), 2, '.', ''),
            'payroll_employer_contribution_payable' => number_format((float) $items->sum('total_employer_contributions'), 2, '.', ''),
            'payroll_net_paid' => number_format((float) $items->sum(fn ($item) => (float) ($item->payout?->amount_base ?? 0)), 2, '.', ''),
        ];
        $baseCurrencyCode = app(CurrencyService::class)->baseCurrency()->code;

        return DB::transaction(function () use ($payrollRun, $amounts, $baseCurrencyCode) {
            $event = AccountingPostingEvent::query()->firstOrCreate(
                [
                    'event_key' => 'payroll_paid',
                    'source_type' => PayrollRun::class,
                    'source_id' => $payrollRun->id,
                ],
                [
                    'occurred_on' => $payrollRun->pay_date->toDateString(),
                    'currency_code' => $baseCurrencyCode,
                    'exchange_rate' => 1,
                    'amounts' => $amounts,
                    'status' => 'pending',
                ],
            );
            if ($event->amounts !== $amounts) {
                throw new \LogicException('A payroll accounting event already exists with different amounts.');
            }

            return $this->attempt($event, $baseCurrencyCode);
        });
    }

    public function recordPaidSale(Sale $sale): ?AccountingPostingEvent
    {
        if ($sale->status !== 'paid' || ! $sale->id) {
            return null;
        }

        $paymentBaseTotals = $sale->payments()
            ->selectRaw('method, SUM(amount_base) as total')
            ->groupBy('method')
            ->pluck('total', 'method');
        $exchangeRate = (float) $sale->exchange_rate;
        $payments = $paymentBaseTotals->map(
            fn ($total) => number_format(round((float) $total / $exchangeRate, 2), 2, '.', ''),
        );
        $costOfGoodsSold = (int) round($sale->items()
            ->get()
            ->sum(fn ($item) => (float) ($item->unit_cost ?? 0) * (float) $item->quantity) * 100);
        $amounts = [
            'payment_cash' => number_format((float) $payments->get('cash', 0), 2, '.', ''),
            'payment_mobile_money' => number_format((float) $payments->get('mobile_money', 0), 2, '.', ''),
            'payment_card' => number_format((float) $payments->get('card', 0), 2, '.', ''),
            'payment_online' => number_format((float) $payments->get('online', 0), 2, '.', ''),
            'payment_loyalty_redemption' => number_format((float) $payments->get('loyalty_redemption', 0), 2, '.', ''),
            'accounts_receivable' => number_format((float) $sale->balance_due, 2, '.', ''),
            'sales_subtotal' => number_format((float) $sale->subtotal, 2, '.', ''),
            'sales_tax' => number_format((float) $sale->tax_total, 2, '.', ''),
            'cost_of_goods_sold' => number_format($costOfGoodsSold / 100, 2, '.', ''),
            'inventory_asset' => number_format($costOfGoodsSold / 100, 2, '.', ''),
        ];
        $baseCurrencyCode = app(CurrencyService::class)->baseCurrency()->code;
        $event = DB::transaction(function () use ($sale, $amounts, $baseCurrencyCode) {
            $event = AccountingPostingEvent::query()->firstOrCreate(
                [
                    'event_key' => 'sale_paid',
                    'source_type' => Sale::class,
                    'source_id' => $sale->id,
                ],
                [
                    'occurred_on' => $sale->created_at?->toDateString() ?? today()->toDateString(),
                    'currency_code' => $sale->currency ?? 'GHS',
                    'exchange_rate' => $sale->exchange_rate,
                    'amounts' => $amounts,
                    'status' => 'pending',
                ],
            );
            if ($event->amounts !== $amounts) {
                throw new \LogicException('A sale accounting event already exists with different amounts.');
            }

            return $this->attempt($event, $baseCurrencyCode);
        });

        return $event;
    }

    public function retry(AccountingPostingEvent $postingEvent): AccountingPostingEvent
    {
        return DB::transaction(function () use ($postingEvent) {
            $event = AccountingPostingEvent::query()->lockForUpdate()->findOrFail($postingEvent->id);

            return $this->attempt($event, app(CurrencyService::class)->baseCurrency()->code);
        });
    }

    private function attempt(AccountingPostingEvent $event, string $baseCurrencyCode): AccountingPostingEvent
    {
        if ($event->status === 'posted') {
            return $event->load('journalEntry');
        }

        $rules = AccountingPostingRule::query()
            ->with('account')
            ->where('event_key', $event->event_key)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();
        if ($rules->isEmpty()) {
            return $this->pend($event, 'No active posting rules are configured for this event.');
        }
        if ($event->exchange_rate === null) {
            return $this->pend($event, 'A verified exchange-rate snapshot is required before posting this foreign-currency sale.');
        }

        $missingAmounts = collect($event->amounts)
            ->filter(fn ($amount) => $this->cents($amount) > 0)
            ->keys()
            ->diff($rules->pluck('amount_key')->unique());
        if ($missingAmounts->isNotEmpty()) {
            return $this->pend($event, 'Missing posting rules for: '.$missingAmounts->implode(', ').'.');
        }

        $period = FiscalPeriod::query()
            ->where('status', 'open')
            ->whereDate('starts_on', '<=', $event->occurred_on->toDateString())
            ->whereDate('ends_on', '>=', $event->occurred_on->toDateString())
            ->lockForUpdate()
            ->first();
        if (! $period) {
            return $this->pend($event, 'No open fiscal period contains the event date.');
        }

        $lines = $this->journalLines(
            $rules,
            $event->amounts,
            $event->currency_code,
            $baseCurrencyCode,
            (float) $event->exchange_rate,
        );
        if ($lines->count() < 2) {
            return $this->pend($event, 'Posting rules did not produce at least two non-zero journal lines.');
        }
        $debits = $lines->sum(fn ($line) => $this->cents($line['debit_base']));
        $credits = $lines->sum(fn ($line) => $this->cents($line['credit_base']));
        if ($debits !== $credits) {
            return $this->pend($event, 'Configured posting rules do not balance this financial event.');
        }

        $entry = JournalEntry::create([
            'entry_number' => 'JRN-'.now()->format('ymd').'-'.\Illuminate\Support\Str::upper(\Illuminate\Support\Str::random(6)),
            'fiscal_period_id' => $period->id,
            'entry_date' => $event->occurred_on,
            'status' => 'posted',
            'source_type' => AccountingPostingEvent::class,
            'source_id' => $event->id,
            'idempotency_key' => 'accounting-event:'.$event->id,
            'payload_hash' => hash('sha256', json_encode($event->amounts, JSON_THROW_ON_ERROR)),
            'description' => 'Automatic posting for '.$event->event_key.' '.$event->source_type.'#'.$event->source_id,
            'posted_at' => now(),
        ]);
        $entry->lines()->createMany($lines->all());
        $event->update([
            'status' => 'posted',
            'journal_entry_id' => $entry->id,
            'last_error' => null,
            'attempts' => $event->attempts + 1,
            'posted_at' => now(),
        ]);

        return $event->refresh()->load('journalEntry');
    }

    private function journalLines(
        Collection $rules,
        array $amounts,
        string $currencyCode,
        string $baseCurrencyCode,
        float $exchangeRate,
    ): Collection
    {
        return $rules->filter(fn (AccountingPostingRule $rule) => $this->cents($amounts[$rule->amount_key] ?? 0) > 0)
            ->map(function (AccountingPostingRule $rule) use ($amounts, $currencyCode, $baseCurrencyCode, $exchangeRate) {
                $amount = $this->cents($amounts[$rule->amount_key]);
                $isBaseAmount = in_array($rule->amount_key, ['cost_of_goods_sold', 'inventory_asset'], true);
                $lineCurrencyCode = $isBaseAmount ? $baseCurrencyCode : $currencyCode;
                $lineExchangeRate = $isBaseAmount ? 1 : $exchangeRate;
                $baseAmount = (int) round($amount * $lineExchangeRate);

                return [
                    'ledger_account_id' => $rule->ledger_account_id,
                    'cost_centre_id' => $rule->cost_centre_id,
                    'currency_code' => $lineCurrencyCode,
                    'exchange_rate' => number_format($lineExchangeRate, 8, '.', ''),
                    'debit' => $rule->side === 'debit' ? $this->amount($amount) : '0.00',
                    'credit' => $rule->side === 'credit' ? $this->amount($amount) : '0.00',
                    'debit_base' => $rule->side === 'debit' ? $this->amount($baseAmount) : '0.00',
                    'credit_base' => $rule->side === 'credit' ? $this->amount($baseAmount) : '0.00',
                ];
            })
            ->values();
    }

    private function pend(AccountingPostingEvent $event, string $reason): AccountingPostingEvent
    {
        $event->update([
            'status' => 'pending',
            'last_error' => $reason,
            'attempts' => $event->attempts + 1,
        ]);

        return $event->refresh();
    }

    private function cents(string|int|float|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private function amount(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
