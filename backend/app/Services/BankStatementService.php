<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\JournalEntryLine;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class BankStatementService
{
    public function import(BankAccount $bankAccount, UploadedFile $file, array $metadata, User $user): BankStatementImport
    {
        if (! $bankAccount->is_active || ! $bankAccount->ledger_account_id) {
            throw ValidationException::withMessages([
                'bank_account' => ['Choose an active bank account linked to a ledger account.'],
            ]);
        }

        $rows = strtolower($file->getClientOriginalExtension()) === 'ofx'
            ? $this->parseOfx($file->get())
            : $this->parseCsv($file);
        if ($rows === []) {
            throw ValidationException::withMessages([
                'statement_file' => ['The statement must contain at least one transaction.'],
            ]);
        }
        foreach ($rows as $index => $row) {
            if ($row['transaction_date'] < $metadata['period_start'] || $row['transaction_date'] > $metadata['period_end']) {
                throw ValidationException::withMessages([
                    'statement_file' => ['Transaction dates must fall within the statement period (row '.($index + 2).').'],
                ]);
            }
        }

        return DB::transaction(function () use ($bankAccount, $file, $metadata, $user, $rows) {
            $bankAccount = BankAccount::query()->lockForUpdate()->findOrFail($bankAccount->id);
            $duplicate = BankStatementImport::query()
                ->where('bank_account_id', $bankAccount->id)
                ->where('statement_reference', $metadata['statement_reference'])
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages([
                    'statement_reference' => ['This statement reference has already been imported for this bank account.'],
                ]);
            }

            $statement = BankStatementImport::create([
                'bank_account_id' => $bankAccount->id,
                'statement_reference' => $metadata['statement_reference'],
                'period_start' => $metadata['period_start'],
                'period_end' => $metadata['period_end'],
                'opening_balance' => $metadata['opening_balance'],
                'closing_balance' => $metadata['closing_balance'],
                'source_file_name' => basename($file->getClientOriginalName()),
                'imported_by' => $user->id,
            ]);

            foreach ($rows as $row) {
                $statement->lines()->create($row);
            }
            $this->autoMatch($statement, $bankAccount);

            return $statement->refresh()->load(['bankAccount:id,name,currency', 'importer:id,name', 'lines.journalEntryLine.entry']);
        });
    }

    public function matchLine(
        BankStatementImport $statement,
        BankStatementLine $line,
        int $journalEntryLineId,
    ): BankStatementLine {
        return DB::transaction(function () use ($statement, $line, $journalEntryLineId) {
            $lockedStatement = BankStatementImport::query()->lockForUpdate()->findOrFail($statement->id);
            if ($lockedStatement->status !== 'imported') {
                throw ValidationException::withMessages(['statement' => ['A reconciled statement cannot be changed.']]);
            }
            $lockedLine = BankStatementLine::query()
                ->where('bank_statement_import_id', $lockedStatement->id)
                ->lockForUpdate()
                ->findOrFail($line->id);
            if ($lockedLine->journal_entry_line_id !== null) {
                throw ValidationException::withMessages(['line' => ['This statement line is already matched.']]);
            }
            if (BankStatementLine::query()->where('journal_entry_line_id', $journalEntryLineId)->exists()) {
                throw ValidationException::withMessages(['journal_entry_line_id' => ['This ledger line is already matched to a bank statement.']]);
            }

            $bankAccount = BankAccount::query()->findOrFail($lockedStatement->bank_account_id);
            $journalLine = JournalEntryLine::query()
                ->whereKey($journalEntryLineId)
                ->where('ledger_account_id', $bankAccount->ledger_account_id)
                ->where('currency_code', $bankAccount->currency)
                ->whereHas('entry', fn ($query) => $query->where('status', 'posted'))
                ->lockForUpdate()
                ->first();
            if (! $journalLine || ! $this->sameSignedAmount($lockedLine->amount, $journalLine->debit, $journalLine->credit)) {
                throw ValidationException::withMessages([
                    'journal_entry_line_id' => ['Select a posted ledger line for this bank account with the same signed amount.'],
                ]);
            }
            if (BankStatementLine::query()->where('journal_entry_line_id', $journalLine->id)->exists()) {
                throw ValidationException::withMessages(['journal_entry_line_id' => ['This ledger line is already matched to a bank statement.']]);
            }

            $lockedLine->update([
                'journal_entry_line_id' => $journalLine->id,
                'matched_at' => now(),
            ]);

            return $lockedLine->refresh()->load('journalEntryLine.entry');
        });
    }

    public function reconcile(BankStatementImport $statement, User $user): BankStatementImport
    {
        return DB::transaction(function () use ($statement, $user) {
            $locked = BankStatementImport::query()->lockForUpdate()->findOrFail($statement->id);
            if ($locked->status !== 'imported') {
                throw ValidationException::withMessages(['status' => ['Only imported statements can be reconciled.']]);
            }

            $lines = $locked->lines()->lockForUpdate()->get();
            if ($lines->isEmpty() || $lines->contains(fn (BankStatementLine $line) => $line->journal_entry_line_id === null)) {
                throw ValidationException::withMessages([
                    'lines' => ['Match every statement transaction to a posted ledger line before reconciling.'],
                ]);
            }
            $openingCents = $this->cents($locked->opening_balance);
            $closingCents = $this->cents($locked->closing_balance);
            $movementCents = $lines->sum(fn (BankStatementLine $line) => $this->cents($line->amount));
            if ($openingCents + $movementCents !== $closingCents) {
                throw ValidationException::withMessages([
                    'closing_balance' => ['Opening balance plus imported transactions does not equal the closing balance.'],
                ]);
            }
            $bankAccount = BankAccount::query()->lockForUpdate()->findOrFail($locked->bank_account_id);
            $ledgerOpeningCents = $this->cents((string) JournalEntryLine::query()
                ->where('ledger_account_id', $bankAccount->ledger_account_id)
                ->where('currency_code', $bankAccount->currency)
                ->whereHas('entry', fn ($query) => $query
                    ->where('status', 'posted')
                    ->whereDate('entry_date', '<', $locked->period_start->toDateString()))
                ->selectRaw('COALESCE(SUM(debit - credit), 0) as balance')
                ->value('balance'));
            if ($ledgerOpeningCents !== $openingCents) {
                throw ValidationException::withMessages([
                    'opening_balance' => ['The statement opening balance does not match the linked ledger account balance before the statement period.'],
                ]);
            }
            $unmatchedLedgerLine = JournalEntryLine::query()
                ->where('ledger_account_id', $bankAccount->ledger_account_id)
                ->where('currency_code', $bankAccount->currency)
                ->whereHas('entry', fn ($query) => $query
                    ->where('status', 'posted')
                    ->whereDate('entry_date', '>=', $locked->period_start->toDateString())
                    ->whereDate('entry_date', '<=', $locked->period_end->toDateString()))
                ->whereNotIn('id', BankStatementLine::query()->select('journal_entry_line_id')->whereNotNull('journal_entry_line_id'))
                ->exists();
            if ($unmatchedLedgerLine) {
                throw ValidationException::withMessages([
                    'lines' => ['Match every posted bank ledger line in the statement period before reconciling.'],
                ]);
            }

            $locked->update([
                'status' => 'reconciled',
                'reconciled_by' => $user->id,
                'reconciled_at' => now(),
            ]);
            BankAccount::query()
                ->whereKey($locked->bank_account_id)
                ->update(['current_balance' => $locked->closing_balance]);

            return $locked->refresh()->load(['bankAccount:id,name,currency', 'reconciler:id,name', 'lines.journalEntryLine.entry']);
        });
    }

    private function autoMatch(BankStatementImport $statement, BankAccount $bankAccount): void
    {
        foreach ($statement->lines()->orderBy('id')->get() as $line) {
            $query = JournalEntryLine::query()
                ->where('ledger_account_id', $bankAccount->ledger_account_id)
                ->where('currency_code', $bankAccount->currency)
                ->whereHas('entry', fn ($entries) => $entries
                    ->where('status', 'posted')
                    ->whereDate('entry_date', $line->transaction_date->toDateString()))
                ->whereNotIn('id', BankStatementLine::query()->select('journal_entry_line_id')->whereNotNull('journal_entry_line_id'));
            $amount = number_format(abs((float) $line->amount), 2, '.', '');
            if ((float) $line->amount > 0) {
                $query->where('debit', $amount)->where('credit', '0.00');
            } else {
                $query->where('credit', $amount)->where('debit', '0.00');
            }
            $matches = $query->limit(2)->get();
            if ($matches->count() === 1) {
                $line->update([
                    'journal_entry_line_id' => $matches->first()->id,
                    'matched_at' => now(),
                ]);
            }
        }
    }

    private function parseCsv(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'rb');
        if ($handle === false) {
            throw ValidationException::withMessages(['statement_file' => ['The uploaded statement could not be read.']]);
        }

        $header = fgetcsv($handle);
        if ($header === false) {
            fclose($handle);

            return [];
        }
        $header = array_map(fn ($value) => strtolower(trim(str_replace("\xEF\xBB\xBF", '', (string) $value))), $header);
        $dateIndex = $this->headerIndex($header, ['transaction_date', 'date']);
        $amountIndex = $this->headerIndex($header, ['amount']);
        $referenceIndex = $this->headerIndex($header, ['reference', 'fitid', 'transaction_id']);
        $descriptionIndex = $this->headerIndex($header, ['description', 'name', 'memo']);
        if ($dateIndex === null || $amountIndex === null) {
            fclose($handle);
            throw ValidationException::withMessages([
                'statement_file' => ['CSV headers must include transaction_date (or date) and amount.'],
            ]);
        }

        $rows = [];
        while (($values = fgetcsv($handle)) !== false) {
            if (count($values) === 1 && trim((string) $values[0]) === '') {
                continue;
            }
            if (count($rows) >= 5000) {
                fclose($handle);
                throw ValidationException::withMessages(['statement_file' => ['A statement may contain no more than 5,000 transactions.']]);
            }
            $rows[] = $this->normalizeRow(
                $values[$dateIndex] ?? '',
                $values[$amountIndex] ?? '',
                $referenceIndex !== null ? ($values[$referenceIndex] ?? null) : null,
                $descriptionIndex !== null ? ($values[$descriptionIndex] ?? null) : null,
            );
        }
        fclose($handle);

        return $rows;
    }

    private function parseOfx(string $content): array
    {
        preg_match_all('/<STMTTRN>(.*?)(?=<STMTTRN>|<\/BANKTRANLIST>|$)/si', $content, $transactions);
        $rows = [];
        foreach ($transactions[1] as $transaction) {
            if (count($rows) >= 5000) {
                throw ValidationException::withMessages(['statement_file' => ['A statement may contain no more than 5,000 transactions.']]);
            }
            $fields = [];
            foreach (['DTPOSTED', 'TRNAMT', 'FITID', 'NAME', 'MEMO'] as $tag) {
                if (preg_match('/<'.$tag.'>([^<\r\n]+)/i', $transaction, $match)) {
                    $fields[$tag] = trim($match[1]);
                }
            }
            $rows[] = $this->normalizeRow(
                substr($fields['DTPOSTED'] ?? '', 0, 8),
                $fields['TRNAMT'] ?? '',
                $fields['FITID'] ?? null,
                $fields['NAME'] ?? $fields['MEMO'] ?? null,
                'Ymd',
            );
        }

        return $rows;
    }

    private function normalizeRow(mixed $date, mixed $amount, mixed $reference, mixed $description, ?string $dateFormat = null): array
    {
        $date = trim((string) $date);
        $validatedDate = Validator::make(['date' => $date], ['date' => ['required', $dateFormat ? 'date_format:'.$dateFormat : 'date']]);
        if ($validatedDate->fails()) {
            throw ValidationException::withMessages(['statement_file' => ['A transaction has an invalid date.']]);
        }
        $amount = trim((string) $amount);
        if (! preg_match('/^-?\d+(?:\.\d{1,2})?$/', $amount) || (int) round((float) $amount * 100) === 0) {
            throw ValidationException::withMessages(['statement_file' => ['Every transaction must have a non-zero amount with at most two decimal places.']]);
        }

        return [
            'transaction_date' => Carbon::parse($dateFormat ? Carbon::createFromFormat($dateFormat, $date) : $date)->toDateString(),
            'amount' => number_format((float) $amount, 2, '.', ''),
            'reference' => $reference !== null ? substr(trim((string) $reference), 0, 255) : null,
            'description' => $description !== null ? trim((string) $description) : null,
        ];
    }

    private function headerIndex(array $header, array $alternatives): ?int
    {
        foreach ($alternatives as $alternative) {
            $index = array_search($alternative, $header, true);
            if ($index !== false) {
                return $index;
            }
        }

        return null;
    }

    private function sameSignedAmount(string|float $statementAmount, string|float $debit, string|float $credit): bool
    {
        return $this->cents($statementAmount) === $this->cents($debit) - $this->cents($credit);
    }

    private function cents(string|float $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
