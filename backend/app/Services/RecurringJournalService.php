<?php

namespace App\Services;

use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\RecurringJournal;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecurringJournalService
{
    public function __construct(private readonly AccountingJournalService $journalService) {}

    public function create(array $data, User $user): RecurringJournal
    {
        $this->journalService->validateTemplateLines($data['lines']);

        return DB::transaction(function () use ($data, $user) {
            $schedule = RecurringJournal::create([
                'name' => $data['name'],
                'description' => $data['description'],
                'frequency' => $data['frequency'],
                'starts_on' => $data['starts_on'],
                'ends_on' => $data['ends_on'] ?? null,
                'next_run_on' => $data['starts_on'],
                'is_active' => true,
                'created_by' => $user->id,
            ]);
            $schedule->lines()->createMany($data['lines']);

            return $schedule->load(['lines.account:id,code,name', 'lines.costCentre:id,code,name', 'creator:id,name']);
        });
    }

    public function generateNext(RecurringJournal $recurringJournal, User $user): JournalEntry
    {
        return DB::transaction(function () use ($recurringJournal, $user) {
            $schedule = RecurringJournal::query()->lockForUpdate()->findOrFail($recurringJournal->id);
            $date = $schedule->next_run_on;
            if (! $schedule->is_active) {
                throw ValidationException::withMessages(['is_active' => ['This recurring journal is inactive.']]);
            }
            if ($date->gt(today())) {
                throw ValidationException::withMessages(['next_run_on' => ['This recurring journal is not due yet.']]);
            }
            if ($schedule->ends_on && $date->gt($schedule->ends_on)) {
                throw ValidationException::withMessages(['ends_on' => ['This recurring journal has passed its end date.']]);
            }

            $period = FiscalPeriod::query()
                ->where('status', 'open')
                ->whereDate('starts_on', '<=', $date->toDateString())
                ->whereDate('ends_on', '>=', $date->toDateString())
                ->lockForUpdate()
                ->first();
            if (! $period) {
                throw ValidationException::withMessages([
                    'next_run_on' => ['The next run date must fall within an open fiscal period.'],
                ]);
            }
            $lines = $schedule->lines->map(fn ($line) => [
                'ledger_account_id' => $line->ledger_account_id,
                'cost_centre_id' => $line->cost_centre_id,
                'currency_code' => $line->currency_code,
                'exchange_rate' => $line->exchange_rate,
                'debit' => $line->debit,
                'credit' => $line->credit,
                'description' => $line->description,
            ])->all();
            $entry = $this->journalService->createDraft([
                'fiscal_period_id' => $period->id,
                'entry_date' => $date->toDateString(),
                'source_type' => RecurringJournal::class,
                'source_id' => $schedule->id,
                'description' => $schedule->description,
                'lines' => $lines,
            ], $user, 'recurring-journal:'.$schedule->id.':'.$date->toDateString());

            $nextDate = $this->nextOccurrence($schedule);
            $schedule->update([
                'next_run_on' => $nextDate->toDateString(),
                'is_active' => ! $schedule->ends_on || $nextDate->lte($schedule->ends_on),
            ]);

            return $entry->load(['fiscalPeriod', 'lines.account', 'lines.costCentre', 'creator:id,name']);
        });
    }

    public function updateActive(RecurringJournal $recurringJournal, bool $isActive): RecurringJournal
    {
        if ($isActive && $recurringJournal->ends_on && $recurringJournal->next_run_on->gt($recurringJournal->ends_on)) {
            throw ValidationException::withMessages(['is_active' => ['A recurring journal past its end date cannot be reactivated.']]);
        }
        $recurringJournal->update(['is_active' => $isActive]);

        return $recurringJournal->refresh()->load(['lines.account:id,code,name', 'creator:id,name']);
    }

    private function nextOccurrence(RecurringJournal $schedule): Carbon
    {
        $monthsPerRun = match ($schedule->frequency) {
            'monthly' => 1,
            'quarterly' => 3,
            'annually' => 12,
        };
        $monthsFromStart = $schedule->starts_on->copy()->startOfMonth()
            ->diffInMonths($schedule->next_run_on->copy()->startOfMonth());
        $nextMonth = $schedule->starts_on->copy()->startOfMonth()->addMonthsNoOverflow($monthsFromStart + $monthsPerRun);
        $day = min($schedule->starts_on->day, $nextMonth->daysInMonth);

        return $nextMonth->day($day);
    }
}
