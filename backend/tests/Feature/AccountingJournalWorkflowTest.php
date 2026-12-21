<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AccountingJournalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
    }

    public function test_recurring_journal_generates_approval_required_drafts_on_schedule(): void
    {
        $accounts = $this->createAccounts();
        $today = today()->toDateString();
        $this->createPeriod($today);

        $this->postJson('/api/accounting/recurring-journals', [
            'name' => 'Monthly rent',
            'description' => 'Monthly shop rent',
            'frequency' => 'monthly',
            'starts_on' => $today,
            'lines' => [
                ['ledger_account_id' => $accounts['expense']['id'], 'debit' => '500.00'],
                ['ledger_account_id' => $accounts['bank']['id'], 'credit' => '500.00'],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.next_run_on', today()->startOfDay()->toJSON())
            ->assertJsonPath('data.frequency', 'monthly');

        $schedule = $this->getJson('/api/accounting/recurring-journals')
            ->assertOk()
            ->json('data.data.0');
        $entry = $this->postJson("/api/accounting/recurring-journals/{$schedule['id']}/generate", [])
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.source_type', \App\Models\RecurringJournal::class)
            ->json('data');
        $scheduled = $this->postJson('/api/accounting/recurring-journals', [
            'name' => 'Quarterly rent review',
            'description' => 'Quarterly rent review accrual',
            'frequency' => 'quarterly',
            'starts_on' => $today,
            'lines' => [
                ['ledger_account_id' => $accounts['expense']['id'], 'debit' => '500.00'],
                ['ledger_account_id' => $accounts['bank']['id'], 'credit' => '500.00'],
            ],
        ])->assertCreated()->json('data');
        $this->artisan('accounting:generate-recurring-journals')->assertExitCode(0);
        $this->assertDatabaseHas('journal_entries', [
            'source_type' => \App\Models\RecurringJournal::class,
            'source_id' => $scheduled['id'],
            'status' => 'draft',
        ]);

        $this->postJson("/api/accounting/journals/{$entry['id']}/post", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('journal_entry');
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/journals/{$entry['id']}/post", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'posted');

        $expectedNextRun = today()->copy()->startOfMonth()->addMonthsNoOverflow(1);
        $expectedNextRun->day(min(today()->day, $expectedNextRun->daysInMonth));
        $this->getJson('/api/accounting/recurring-journals')
            ->assertOk()
            ->assertJsonPath('data.data.0.next_run_on', $expectedNextRun->toJSON());
    }

    public function test_journal_attachments_are_private_and_restricted_to_the_parent_entry(): void
    {
        Storage::fake('private');
        $accounts = $this->createAccounts();
        $today = today()->toDateString();
        $period = $this->createPeriod($today);
        $entry = $this->postJson('/api/accounting/journals', [
            'fiscal_period_id' => $period['id'],
            'entry_date' => $today,
            'description' => 'Utility bill',
            'lines' => [
                ['ledger_account_id' => $accounts['expense']['id'], 'debit' => '25.00'],
                ['ledger_account_id' => $accounts['bank']['id'], 'credit' => '25.00'],
            ],
        ])->assertCreated()->json('data');
        $otherEntry = $this->postJson('/api/accounting/journals', [
            'fiscal_period_id' => $period['id'],
            'entry_date' => $today,
            'description' => 'Other bill',
            'lines' => [
                ['ledger_account_id' => $accounts['expense']['id'], 'debit' => '10.00'],
                ['ledger_account_id' => $accounts['bank']['id'], 'credit' => '10.00'],
            ],
        ])->assertCreated()->json('data');

        $attachment = $this->post("/api/accounting/journals/{$entry['id']}/attachments", [
            'file' => UploadedFile::fake()->createWithContent('utility-invoice.pdf', "%PDF-1.4\ninvoice"),
        ])->assertCreated()
            ->assertJsonPath('data.original_name', 'utility-invoice.pdf')
            ->assertJsonMissingPath('data.storage_path')
            ->json('data');
        $this->getJson("/api/accounting/journals/{$entry['id']}/attachments")
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $attachment['id']);
        $this->get("/api/accounting/journals/{$otherEntry['id']}/attachments/{$attachment['id']}/download")
            ->assertNotFound();
        $download = $this->get("/api/accounting/journals/{$entry['id']}/attachments/{$attachment['id']}/download")
            ->assertOk();
        $this->assertStringContainsString('invoice', $download->streamedContent());
    }

    private function createAccounts(): array
    {
        return [
            'bank' => $this->createAccount('JWF-1000', 'Journal workflow bank', 'asset'),
            'expense' => $this->createAccount('JWF-6000', 'Journal workflow expense', 'expense'),
        ];
    }

    private function createAccount(string $code, string $name, string $type): array
    {
        return $this->postJson('/api/accounting/accounts', [
            'code' => $code,
            'name' => $name,
            'type' => $type,
        ])->assertCreated()->json('data');
    }

    private function createPeriod(string $date): array
    {
        $date = \Illuminate\Support\Carbon::parse($date);

        return $this->postJson('/api/accounting/periods', [
            'name' => 'Journal workflow '.$date->format('Y-m-d'),
            'starts_on' => $date->copy()->startOfYear()->toDateString(),
            'ends_on' => $date->copy()->endOfYear()->toDateString(),
        ])->assertCreated()->json('data');
    }
}
