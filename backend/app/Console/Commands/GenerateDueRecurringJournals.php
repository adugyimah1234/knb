<?php

namespace App\Console\Commands;

use App\Models\RecurringJournal;
use App\Services\RecurringJournalService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class GenerateDueRecurringJournals extends Command
{
    protected $signature = 'accounting:generate-recurring-journals';

    protected $description = 'Create approval-required drafts for due recurring journals';

    public function handle(RecurringJournalService $recurringJournalService): int
    {
        $schedules = RecurringJournal::query()
            ->where('is_active', true)
            ->whereDate('next_run_on', '<=', today())
            ->with('creator')
            ->orderBy('next_run_on')
            ->get();
        $failed = false;

        foreach ($schedules as $schedule) {
            if (! $schedule->creator) {
                $this->error("Recurring journal {$schedule->id} has no creator account.");
                $failed = true;
                continue;
            }

            try {
                $current = $schedule;
                for ($generated = 0; $generated < 24 && $current->is_active && $current->next_run_on->lte(today()); $generated++) {
                    $entry = $recurringJournalService->generateNext($current, $schedule->creator);
                    $this->info("Created draft {$entry->entry_number} for recurring journal {$schedule->id}.");
                    $current->refresh();
                }
            } catch (ValidationException $exception) {
                $this->error("Recurring journal {$schedule->id}: ".implode(' ', collect($exception->errors())->flatten()->all()));
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
