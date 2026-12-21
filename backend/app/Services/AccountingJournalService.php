<?php

namespace App\Services;

use App\Models\CostCentre;
use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\LedgerAccount;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccountingJournalService
{
    public function validateTemplateLines(array $lines): void
    {
        $normalizedLines = $this->normalizeLines($lines);
        $this->assertBalanced($normalizedLines);
    }

    public function createDraft(array $data, User $user, ?string $idempotencyKey = null): JournalEntry
    {
        return DB::transaction(function () use ($data, $user, $idempotencyKey) {
            $payloadHash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            if ($idempotencyKey !== null) {
                $existing = JournalEntry::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    if (! hash_equals((string) $existing->payload_hash, $payloadHash)) {
                        throw ValidationException::withMessages([
                            'Idempotency-Key' => ['This key was already used with a different journal payload.'],
                        ]);
                    }

                    return $existing->load(['fiscalPeriod', 'lines.account', 'lines.costCentre']);
                }
            }

            $period = FiscalPeriod::query()
                ->lockForUpdate()
                ->findOrFail($data['fiscal_period_id']);
            $this->assertPeriodAllowsDate($period, $data['entry_date']);
            if (
                ($data['source_type'] ?? null) !== 'year_end_close'
                && JournalEntry::query()
                    ->where('fiscal_period_id', $period->id)
                    ->where('source_type', 'year_end_close')
                    ->whereIn('status', ['draft', 'posted'])
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'fiscal_period_id' => ['The year-end close has started; no other journals can be added to this period.'],
                ]);
            }
            $lines = $this->normalizeLines($data['lines']);
            $this->assertBalanced($lines);

            $entry = JournalEntry::create([
                'entry_number' => 'JRN-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
                'fiscal_period_id' => $period->id,
                'entry_date' => $data['entry_date'],
                'status' => 'draft',
                'source_type' => $data['source_type'] ?? null,
                'source_id' => $data['source_id'] ?? null,
                'idempotency_key' => $idempotencyKey,
                'payload_hash' => $payloadHash,
                'description' => $data['description'],
                'created_by' => $user->id,
            ]);

            $entry->lines()->createMany($lines->all());

            return $entry->load(['fiscalPeriod', 'lines.account', 'lines.costCentre']);
        });
    }

    public function post(JournalEntry $journalEntry, User $user): JournalEntry
    {
        return DB::transaction(function () use ($journalEntry, $user) {
            $entry = JournalEntry::query()->lockForUpdate()->findOrFail($journalEntry->id);
            if ($entry->status !== 'draft') {
                throw ValidationException::withMessages(['status' => ['Only draft journals can be posted.']]);
            }

            $period = FiscalPeriod::query()->lockForUpdate()->findOrFail($entry->fiscal_period_id);
            $this->assertPeriodAllowsDate($period, $entry->entry_date->toDateString());
            if (
                $entry->source_type !== 'year_end_close'
                && JournalEntry::query()
                    ->where('fiscal_period_id', $period->id)
                    ->where('source_type', 'year_end_close')
                    ->whereIn('status', ['draft', 'posted'])
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'fiscal_period_id' => ['The year-end close has started; no other journals can be posted to this period.'],
                ]);
            }
            $lines = $entry->lines()->lockForUpdate()->get();
            $this->assertBalanced($lines);

            $entry->update([
                'status' => 'posted',
                'posted_by' => $user->id,
                'posted_at' => now(),
            ]);

            return $entry->refresh()->load(['fiscalPeriod', 'lines.account', 'lines.costCentre']);
        });
    }

    public function reverse(JournalEntry $journalEntry, string $reversalDate, User $user): JournalEntry
    {
        return DB::transaction(function () use ($journalEntry, $reversalDate, $user) {
            $original = JournalEntry::query()->lockForUpdate()->findOrFail($journalEntry->id);
            if ($original->status !== 'posted') {
                throw ValidationException::withMessages(['journal_entry' => ['Only posted journals can be reversed.']]);
            }
            if ($original->reversal()->exists()) {
                throw ValidationException::withMessages(['journal_entry' => ['This journal has already been reversed.']]);
            }

            $period = FiscalPeriod::query()
                ->where('status', 'open')
                ->whereDate('starts_on', '<=', $reversalDate)
                ->whereDate('ends_on', '>=', $reversalDate)
                ->lockForUpdate()
                ->first();
            if (! $period) {
                throw ValidationException::withMessages([
                    'entry_date' => ['Choose a date in an open fiscal period to reverse this journal.'],
                ]);
            }
            if ($period->journalEntries()
                ->where('source_type', 'year_end_close')
                ->whereIn('status', ['draft', 'posted'])
                ->exists()) {
                throw ValidationException::withMessages([
                    'entry_date' => ['The year-end close has started; journals in this fiscal period can no longer be reversed.'],
                ]);
            }

            $reversal = JournalEntry::create([
                'entry_number' => 'JRN-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
                'fiscal_period_id' => $period->id,
                'entry_date' => $reversalDate,
                'status' => 'posted',
                'source_type' => 'journal_reversal',
                'source_id' => $original->id,
                'description' => 'Reversal of '.$original->entry_number,
                'created_by' => $user->id,
                'posted_by' => $user->id,
                'reversal_of_id' => $original->id,
                'posted_at' => now(),
            ]);

            foreach ($original->lines()->lockForUpdate()->get() as $line) {
                $reversal->lines()->create([
                    'ledger_account_id' => $line->ledger_account_id,
                    'cost_centre_id' => $line->cost_centre_id,
                    'currency_code' => $line->currency_code,
                    'exchange_rate' => $line->exchange_rate,
                    'debit' => $line->credit,
                    'credit' => $line->debit,
                    'debit_base' => $line->credit_base,
                    'credit_base' => $line->debit_base,
                    'description' => $line->description,
                ]);
            }

            return $reversal->load(['fiscalPeriod', 'lines.account', 'lines.costCentre']);
        });
    }

    private function normalizeLines(array $inputLines): Collection
    {
        $lines = collect($inputLines)->map(function (array $line) {
            $debitCents = $this->cents($line['debit'] ?? 0);
            $creditCents = $this->cents($line['credit'] ?? 0);
            if (($debitCents > 0) === ($creditCents > 0)) {
                throw ValidationException::withMessages([
                    'lines' => ['Each journal line must have either a debit or a credit amount.'],
                ]);
            }

            $exchangeRate = (float) ($line['exchange_rate'] ?? 1);
            if ($exchangeRate <= 0) {
                throw ValidationException::withMessages(['lines' => ['Exchange rates must be greater than zero.']]);
            }

            $account = LedgerAccount::query()
                ->lockForUpdate()
                ->findOrFail($line['ledger_account_id']);
            if (! $account->is_active) {
                throw ValidationException::withMessages([
                    'lines' => ["Ledger account {$account->code} is inactive."],
                ]);
            }

            $costCentreId = $line['cost_centre_id'] ?? null;
            if ($costCentreId !== null && ! CostCentre::query()
                ->whereKey($costCentreId)
                ->where('is_active', true)
                ->exists()) {
                throw ValidationException::withMessages([
                    'lines' => ['Choose an active cost centre for each journal line.'],
                ]);
            }

            return [
                'ledger_account_id' => $account->id,
                'cost_centre_id' => $costCentreId,
                'currency_code' => strtoupper($line['currency_code'] ?? 'GHS'),
                'exchange_rate' => number_format($exchangeRate, 8, '.', ''),
                'debit' => $this->amount($debitCents),
                'credit' => $this->amount($creditCents),
                'debit_base' => $this->amount((int) round($debitCents * $exchangeRate)),
                'credit_base' => $this->amount((int) round($creditCents * $exchangeRate)),
                'description' => $line['description'] ?? null,
            ];
        });

        if ($lines->count() < 2) {
            throw ValidationException::withMessages([
                'lines' => ['A journal entry must contain at least two lines.'],
            ]);
        }

        return $lines;
    }

    private function assertBalanced(Collection $lines): void
    {
        $debits = $lines->sum(fn ($line) => $this->cents($line['debit_base'] ?? $line->debit_base));
        $credits = $lines->sum(fn ($line) => $this->cents($line['credit_base'] ?? $line->credit_base));
        if ($debits !== $credits) {
            throw ValidationException::withMessages([
                'lines' => ['Journal debits and credits must balance in the base currency.'],
            ]);
        }
    }

    private function assertPeriodAllowsDate(FiscalPeriod $period, string $date): void
    {
        if (
            $period->status !== 'open'
            || $date < $period->starts_on->toDateString()
            || $date > $period->ends_on->toDateString()
        ) {
            throw ValidationException::withMessages([
                'entry_date' => ['The journal date must fall within the selected open fiscal period.'],
            ]);
        }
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
