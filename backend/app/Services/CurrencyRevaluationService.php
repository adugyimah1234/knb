<?php

namespace App\Services;

use App\Models\CurrencyRevaluationRun;
use App\Models\FiscalPeriod;
use App\Models\JournalEntryLine;
use App\Models\LedgerAccount;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CurrencyRevaluationService
{
    public function __construct(
        private readonly AccountingJournalService $journalService,
        private readonly CurrencyService $currencyService,
    ) {}

    public function createDraft(
        string $asOf,
        int $gainAccountId,
        int $lossAccountId,
        User $user,
    ): CurrencyRevaluationRun {
        return DB::transaction(function () use ($asOf, $gainAccountId, $lossAccountId, $user) {
            $date = Carbon::parse($asOf);
            $dateKey = $date->toDateString();
            $baseCurrency = $this->currencyService->baseCurrency()->code;
            $period = FiscalPeriod::query()
                ->where('status', 'open')
                ->whereDate('starts_on', '<=', $dateKey)
                ->whereDate('ends_on', '>=', $dateKey)
                ->lockForUpdate()
                ->first();
            if (! $period) {
                throw ValidationException::withMessages([
                    'as_of' => ['Choose a date in an open fiscal period.'],
                ]);
            }
            if (CurrencyRevaluationRun::query()->whereDate('as_of', $dateKey)->exists()) {
                throw ValidationException::withMessages([
                    'as_of' => ['A currency revaluation already exists for this date.'],
                ]);
            }

            $gainAccount = LedgerAccount::query()->lockForUpdate()->findOrFail($gainAccountId);
            $lossAccount = LedgerAccount::query()->lockForUpdate()->findOrFail($lossAccountId);
            if (
                ! $gainAccount->is_active
                || $gainAccount->type !== 'income'
                || $gainAccount->currency !== $baseCurrency
                || ! $lossAccount->is_active
                || $lossAccount->type !== 'expense'
                || $lossAccount->currency !== $baseCurrency
                || $gainAccount->id === $lossAccount->id
            ) {
                throw ValidationException::withMessages([
                    'fx_accounts' => ['Select distinct active base-currency income and expense accounts for FX gain and loss.'],
                ]);
            }

            $balances = JournalEntryLine::query()
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
                ->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_entry_lines.ledger_account_id')
                ->where('journal_entries.status', 'posted')
                ->whereDate('journal_entries.entry_date', '<=', $dateKey)
                ->whereIn('ledger_accounts.type', ['asset', 'liability'])
                ->where('ledger_accounts.currency', '!=', $baseCurrency)
                ->select([
                    'ledger_accounts.id as account_id',
                    'ledger_accounts.code as account_code',
                    'ledger_accounts.name as account_name',
                    'ledger_accounts.type as account_type',
                    'ledger_accounts.currency as currency_code',
                    'ledger_accounts.is_active as is_active',
                ])
                ->selectRaw('SUM(CASE WHEN journal_entry_lines.currency_code = ledger_accounts.currency THEN journal_entry_lines.debit ELSE 0 END) as foreign_debits')
                ->selectRaw('SUM(CASE WHEN journal_entry_lines.currency_code = ledger_accounts.currency THEN journal_entry_lines.credit ELSE 0 END) as foreign_credits')
                ->selectRaw('SUM(journal_entry_lines.debit_base) as base_debits')
                ->selectRaw('SUM(journal_entry_lines.credit_base) as base_credits')
                ->groupBy(
                    'ledger_accounts.id',
                    'ledger_accounts.code',
                    'ledger_accounts.name',
                    'ledger_accounts.type',
                    'ledger_accounts.currency',
                    'ledger_accounts.is_active',
                )
                ->get();

            $lines = [];
            $items = [];
            foreach ($balances as $balance) {
                $foreignNet = $this->cents($balance->foreign_debits) - $this->cents($balance->foreign_credits);
                $naturalForeign = $balance->account_type === 'asset' ? $foreignNet : -$foreignNet;
                if ($naturalForeign === 0) {
                    continue;
                }

                $rate = $this->currencyService->rateToBase(
                    $balance->currency_code,
                    $date->copy()->endOfDay(),
                );
                $naturalBase = $balance->account_type === 'asset'
                    ? $this->cents($balance->base_debits) - $this->cents($balance->base_credits)
                    : $this->cents($balance->base_credits) - $this->cents($balance->base_debits);
                $revaluedBase = (int) round($naturalForeign * $rate);
                $difference = $revaluedBase - $naturalBase;
                if ($difference === 0) {
                    continue;
                }
                if (! $balance->is_active) {
                    throw ValidationException::withMessages([
                        'accounts' => ["Activate ledger account {$balance->account_code} before revaluing its balance."],
                    ]);
                }

                $accountDebit = $accountCredit = $gainDebit = $gainCredit = $lossDebit = $lossCredit = 0;
                if ($balance->account_type === 'asset') {
                    if ($difference > 0) {
                        $accountDebit = $difference;
                        $gainCredit = $difference;
                    } else {
                        $accountCredit = abs($difference);
                        $lossDebit = abs($difference);
                    }
                } elseif ($difference > 0) {
                    $accountCredit = $difference;
                    $lossDebit = $difference;
                } else {
                    $accountDebit = abs($difference);
                    $gainCredit = abs($difference);
                }

                $lines[] = $this->journalLine($balance->account_id, $baseCurrency, $accountDebit, $accountCredit, 'FX revaluation of '.$balance->account_code);
                if ($gainDebit > 0 || $gainCredit > 0) {
                    $lines[] = $this->journalLine($gainAccount->id, $baseCurrency, $gainDebit, $gainCredit, 'Foreign exchange gain');
                }
                if ($lossDebit > 0 || $lossCredit > 0) {
                    $lines[] = $this->journalLine($lossAccount->id, $baseCurrency, $lossDebit, $lossCredit, 'Foreign exchange loss');
                }
                $items[] = [
                    'ledger_account_id' => $balance->account_id,
                    'currency_code' => $balance->currency_code,
                    'exchange_rate' => number_format($rate, 8, '.', ''),
                    'foreign_balance' => $this->amount($naturalForeign),
                    'previous_base_balance' => $this->amount($naturalBase),
                    'revalued_base_balance' => $this->amount($revaluedBase),
                    'difference_base' => $this->amount($difference),
                ];
            }

            if ($items === []) {
                throw ValidationException::withMessages([
                    'as_of' => ['No foreign-currency asset or liability balances need revaluation on this date.'],
                ]);
            }

            $run = CurrencyRevaluationRun::create([
                'as_of' => $dateKey,
                'fx_gain_account_id' => $gainAccount->id,
                'fx_loss_account_id' => $lossAccount->id,
                'created_by' => $user->id,
            ]);
            $entry = $this->journalService->createDraft([
                'fiscal_period_id' => $period->id,
                'entry_date' => $dateKey,
                'source_type' => 'currency_revaluation',
                'source_id' => $run->id,
                'description' => 'Foreign currency revaluation as of '.$dateKey,
                'lines' => $lines,
            ], $user, 'currency-revaluation:'.$dateKey);

            $run->update(['journal_entry_id' => $entry->id]);
            $run->items()->createMany($items);

            return $run->refresh()->load(['journalEntry.lines.account', 'items.account', 'creator:id,name']);
        });
    }

    public function listing(): \Illuminate\Database\Eloquent\Collection
    {
        return CurrencyRevaluationRun::query()
            ->with(['journalEntry', 'items.account', 'creator:id,name'])
            ->orderByDesc('as_of')
            ->get();
    }

    private function journalLine(int $accountId, string $baseCurrency, int $debit, int $credit, string $description): array
    {
        return [
            'ledger_account_id' => $accountId,
            'currency_code' => $baseCurrency,
            'exchange_rate' => '1.00000000',
            'debit' => $this->amount($debit),
            'credit' => $this->amount($credit),
            'description' => $description,
        ];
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
