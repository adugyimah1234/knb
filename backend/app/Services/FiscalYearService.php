<?php

namespace App\Services;

use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\LedgerAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FiscalYearService
{
    public function __construct(
        private readonly AccountingJournalService $journalService,
        private readonly CurrencyService $currencyService,
    ) {}

    public function createOpeningBalanceDraft(FiscalPeriod $fiscalPeriod, array $lines, User $user): JournalEntry
    {
        return DB::transaction(function () use ($fiscalPeriod, $lines, $user) {
            $period = FiscalPeriod::query()->lockForUpdate()->findOrFail($fiscalPeriod->id);
            if ($period->status !== 'open') {
                throw ValidationException::withMessages(['fiscal_period' => ['Opening balances require an open fiscal period.']]);
            }
            if (JournalEntry::query()
                ->where('status', 'posted')
                ->whereDate('entry_date', '<', $period->starts_on->toDateString())
                ->exists()) {
                throw ValidationException::withMessages([
                    'fiscal_period' => ['Opening balances can only be recorded before any earlier posted journal history exists.'],
                ]);
            }

            $baseCurrency = $this->currencyService->baseCurrency()->code;
            $entryLines = [];
            foreach ($lines as $line) {
                $account = LedgerAccount::query()->lockForUpdate()->findOrFail($line['ledger_account_id']);
                if (! $account->is_active || ! in_array($account->type, ['asset', 'liability', 'equity'], true)) {
                    throw ValidationException::withMessages([
                        'lines' => ['Opening balances can only use active asset, liability, and equity accounts.'],
                    ]);
                }
                $currency = strtoupper($line['currency_code'] ?? $account->currency);
                if ($currency !== $account->currency) {
                    throw ValidationException::withMessages([
                        'lines' => ["Opening balance currency must match ledger account {$account->code}."],
                    ]);
                }
                $rate = $line['exchange_rate'] ?? $this->currencyService->rateToBase(
                    $currency,
                    $period->starts_on->copy()->endOfDay(),
                );
                $entryLines[] = [...$line, 'currency_code' => $currency, 'exchange_rate' => $rate];
            }

            return $this->journalService->createDraft([
                'fiscal_period_id' => $period->id,
                'entry_date' => $period->starts_on->toDateString(),
                'source_type' => 'opening_balance',
                'source_id' => $period->id,
                'description' => 'Opening balances for '.$period->name,
                'lines' => $entryLines,
            ], $user, 'opening-balance:'.$period->id);
        });
    }

    public function createYearEndCloseDraft(
        FiscalPeriod $fiscalPeriod,
        int $retainedEarningsAccountId,
        User $user,
    ): JournalEntry {
        return DB::transaction(function () use ($fiscalPeriod, $retainedEarningsAccountId, $user) {
            $period = FiscalPeriod::query()->lockForUpdate()->findOrFail($fiscalPeriod->id);
            $this->assertOpenAnnualPeriod($period);
            $idempotencyKey = 'year-end-close:'.$period->id;
            $existing = JournalEntry::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return $existing->load(['fiscalPeriod', 'lines.account', 'lines.costCentre']);
            }
            if ($period->journalEntries()->where('status', 'draft')->exists()) {
                throw ValidationException::withMessages([
                    'journal_entries' => ['Post all existing drafts before preparing the year-end close journal.'],
                ]);
            }

            $baseCurrency = $this->currencyService->baseCurrency()->code;
            $retainedEarnings = LedgerAccount::query()->lockForUpdate()->findOrFail($retainedEarningsAccountId);
            if (! $retainedEarnings->is_active || $retainedEarnings->type !== 'equity' || $retainedEarnings->currency !== $baseCurrency) {
                throw ValidationException::withMessages([
                    'retained_earnings_account_id' => ['Select an active equity account denominated in the base currency.'],
                ]);
            }

            $balances = JournalEntryLine::query()
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
                ->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_entry_lines.ledger_account_id')
                ->where('journal_entries.fiscal_period_id', $period->id)
                ->where('journal_entries.status', 'posted')
                ->whereIn('ledger_accounts.type', ['income', 'expense'])
                ->select([
                    'ledger_accounts.id as account_id',
                    'ledger_accounts.code as account_code',
                    'ledger_accounts.name as account_name',
                    'ledger_accounts.type as account_type',
                    'journal_entry_lines.cost_centre_id',
                ])
                ->selectRaw('SUM(journal_entry_lines.debit_base) as debit_base')
                ->selectRaw('SUM(journal_entry_lines.credit_base) as credit_base')
                ->groupBy(
                    'ledger_accounts.id',
                    'ledger_accounts.code',
                    'ledger_accounts.name',
                    'ledger_accounts.type',
                    'journal_entry_lines.cost_centre_id',
                )
                ->get();

            $lines = [];
            $netDebits = 0;
            $netCredits = 0;
            foreach ($balances as $balance) {
                $debitCents = $this->cents($balance->debit_base);
                $creditCents = $this->cents($balance->credit_base);
                $naturalBalance = $balance->account_type === 'income'
                    ? $creditCents - $debitCents
                    : $debitCents - $creditCents;
                if ($naturalBalance === 0) {
                    continue;
                }

                $debit = '0.00';
                $credit = '0.00';
                if ($balance->account_type === 'income') {
                    if ($naturalBalance > 0) {
                        $debit = $this->amount($naturalBalance);
                    } else {
                        $credit = $this->amount(abs($naturalBalance));
                    }
                } else {
                    if ($naturalBalance > 0) {
                        $credit = $this->amount($naturalBalance);
                    } else {
                        $debit = $this->amount(abs($naturalBalance));
                    }
                }
                $lineDebit = $this->cents($debit);
                $lineCredit = $this->cents($credit);
                $netDebits += $lineDebit;
                $netCredits += $lineCredit;
                $lines[] = [
                    'ledger_account_id' => $balance->account_id,
                    'cost_centre_id' => $balance->cost_centre_id,
                    'currency_code' => $baseCurrency,
                    'exchange_rate' => '1.00000000',
                    'debit' => $debit,
                    'credit' => $credit,
                    'description' => 'Close '.$balance->account_code.' - '.$balance->account_name,
                ];
            }
            if ($lines === []) {
                throw ValidationException::withMessages([
                    'fiscal_period' => ['There are no income or expense balances to close in this fiscal period.'],
                ]);
            }

            $retainedDebit = max(0, $netCredits - $netDebits);
            $retainedCredit = max(0, $netDebits - $netCredits);
            if ($retainedDebit > 0 || $retainedCredit > 0) {
                $lines[] = [
                    'ledger_account_id' => $retainedEarnings->id,
                    'currency_code' => $baseCurrency,
                    'exchange_rate' => '1.00000000',
                    'debit' => $this->amount($retainedDebit),
                    'credit' => $this->amount($retainedCredit),
                    'description' => 'Transfer fiscal-year result to retained earnings',
                ];
            }

            return $this->journalService->createDraft([
                'fiscal_period_id' => $period->id,
                'entry_date' => $period->ends_on->toDateString(),
                'source_type' => 'year_end_close',
                'source_id' => $period->id,
                'description' => 'Year-end closing entries for '.$period->name,
                'lines' => $lines,
            ], $user, $idempotencyKey);
        });
    }

    public function closePeriod(FiscalPeriod $fiscalPeriod, User $user): array
    {
        return DB::transaction(function () use ($fiscalPeriod, $user) {
            $period = FiscalPeriod::query()->lockForUpdate()->findOrFail($fiscalPeriod->id);
            if ($period->status !== 'open') {
                throw ValidationException::withMessages(['status' => ['Only open fiscal periods can be closed.']]);
            }
            if ($period->journalEntries()->where('status', 'draft')->exists()) {
                throw ValidationException::withMessages([
                    'journal_entries' => ['Post or discard all draft journals before closing the period.'],
                ]);
            }

            $nextPeriod = null;
            if ($this->isAnnualPeriod($period)) {
                $balances = $this->profitAndLossBalances($period);
                $hasUnclosedBalances = $balances->contains(fn ($balance) =>
                    $this->cents($balance->debit_base) !== $this->cents($balance->credit_base));
                if ($hasUnclosedBalances) {
                    $closingJournal = $period->journalEntries()
                        ->where('source_type', 'year_end_close')
                        ->where('source_id', $period->id)
                        ->where('status', 'posted')
                        ->exists();
                    if (! $closingJournal) {
                        throw ValidationException::withMessages([
                            'year_end_close' => ['Prepare and independently post the year-end closing journal before closing this fiscal year.'],
                        ]);
                    }
                    throw ValidationException::withMessages([
                        'year_end_close' => ['The year-end journal does not clear all income and expense balances; review the period before closing.'],
                    ]);
                }
                $nextPeriod = $this->createNextAnnualPeriod($period, $user);
            }

            $period->update([
                'status' => 'closed',
                'closed_by' => $user->id,
                'closed_at' => now(),
            ]);

            return [
                'period' => $period->refresh()->load('closer:id,name'),
                'next_period' => $nextPeriod,
            ];
        });
    }

    private function profitAndLossBalances(FiscalPeriod $period)
    {
        return JournalEntryLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_entry_lines.ledger_account_id')
            ->where('journal_entries.fiscal_period_id', $period->id)
            ->where('journal_entries.status', 'posted')
            ->whereIn('ledger_accounts.type', ['income', 'expense'])
            ->select(['ledger_accounts.id as account_id'])
            ->selectRaw('SUM(journal_entry_lines.debit_base) as debit_base')
            ->selectRaw('SUM(journal_entry_lines.credit_base) as credit_base')
            ->groupBy('ledger_accounts.id')
            ->get();
    }

    private function createNextAnnualPeriod(FiscalPeriod $period, User $user): FiscalPeriod
    {
        $startsOn = $period->ends_on->copy()->addDay();
        $endsOn = $startsOn->copy()->addYear()->subDay();
        $existing = FiscalPeriod::query()
            ->whereDate('starts_on', $startsOn->toDateString())
            ->whereDate('ends_on', $endsOn->toDateString())
            ->first();
        if ($existing) {
            if ($existing->status !== 'open') {
                throw ValidationException::withMessages([
                    'next_period' => ['The next fiscal year already exists but is not open.'],
                ]);
            }

            return $existing->load('creator:id,name');
        }

        $overlap = FiscalPeriod::query()
            ->whereDate('starts_on', '<=', $endsOn->toDateString())
            ->whereDate('ends_on', '>=', $startsOn->toDateString())
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages([
                'next_period' => ['An existing fiscal period overlaps the next fiscal year dates.'],
            ]);
        }
        $name = 'FY '.$endsOn->format('Y');
        if (FiscalPeriod::query()->where('name', $name)->exists()) {
            $name .= ' ('.$startsOn->toDateString().')';
        }

        return FiscalPeriod::create([
            'name' => $name,
            'starts_on' => $startsOn->toDateString(),
            'ends_on' => $endsOn->toDateString(),
            'status' => 'open',
            'created_by' => $user->id,
        ])->load('creator:id,name');
    }

    private function assertOpenAnnualPeriod(FiscalPeriod $period): void
    {
        if ($period->status !== 'open') {
            throw ValidationException::withMessages(['status' => ['The year-end close requires an open fiscal period.']]);
        }
        $days = (int) $period->starts_on->diffInDays($period->ends_on);
        if (! in_array($days, [364, 365, 366], true)) {
            throw ValidationException::withMessages([
                'fiscal_period' => ['Year-end close is only available for annual fiscal periods.'],
            ]);
        }
    }

    private function isAnnualPeriod(FiscalPeriod $period): bool
    {
        return in_array((int) $period->starts_on->diffInDays($period->ends_on), [364, 365, 366], true);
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
