<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FiscalYearAccountingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
    }

    public function test_opening_balances_are_first_period_only_and_require_independent_approval(): void
    {
        $cash = $this->createAccount('FY-1000', 'Opening cash', 'asset');
        $payables = $this->createAccount('FY-2000', 'Opening payables', 'liability');
        $equity = $this->createAccount('FY-3000', 'Opening retained earnings', 'equity');
        $period = $this->createPeriod('Opening period', '2025-01-01', '2025-12-31');

        $entry = $this->postJson("/api/accounting/periods/{$period['id']}/opening-balances", [
            'lines' => [
                ['ledger_account_id' => $cash['id'], 'debit' => '1000.00'],
                ['ledger_account_id' => $payables['id'], 'credit' => '300.00'],
                ['ledger_account_id' => $equity['id'], 'credit' => '700.00'],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.source_type', 'opening_balance')
            ->assertJsonPath('data.entry_date', '2025-01-01T00:00:00.000000Z')
            ->json('data');

        $this->postJson("/api/accounting/journals/{$entry['id']}/post", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('journal_entry');
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/journals/{$entry['id']}/post", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'posted');

        $this->postJson("/api/accounting/periods/{$period['id']}/opening-balances", [
            'lines' => [
                ['ledger_account_id' => $cash['id'], 'debit' => '1000.00'],
                ['ledger_account_id' => $payables['id'], 'credit' => '300.00'],
                ['ledger_account_id' => $equity['id'], 'credit' => '700.00'],
            ],
        ])->assertOk()->assertJsonPath('data.id', $entry['id']);
        $this->getJson('/api/accounting/reports/balance-sheet?as_of=2025-01-01')
            ->assertOk()
            ->assertJsonPath('data.assets', '1000.00')
            ->assertJsonPath('data.liabilities_and_equity', '1000.00');
    }

    public function test_year_end_close_posts_profit_to_retained_earnings_and_rolls_forward_period(): void
    {
        $cash = $this->createAccount('FY2-1000', 'Operating cash', 'asset');
        $revenue = $this->createAccount('FY2-4000', 'Sales revenue', 'income');
        $expense = $this->createAccount('FY2-6000', 'Operating expense', 'expense');
        $retained = $this->createAccount('FY2-3000', 'Retained earnings', 'equity');
        $period = $this->createPeriod('Fiscal 2025', '2025-01-01', '2025-12-31');

        $this->postJson('/api/accounting/budgets', [
            'fiscal_period_id' => $period['id'],
            'ledger_account_id' => $revenue['id'],
            'amount' => '1200.00',
        ])->assertCreated();
        $activity = $this->postJson('/api/accounting/journals', [
            'fiscal_period_id' => $period['id'],
            'entry_date' => '2025-03-01',
            'description' => 'Year activity',
            'lines' => [
                ['ledger_account_id' => $cash['id'], 'debit' => '700.00'],
                ['ledger_account_id' => $revenue['id'], 'credit' => '1000.00'],
                ['ledger_account_id' => $expense['id'], 'debit' => '300.00'],
            ],
        ])->assertCreated()->json('data');
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/journals/{$activity['id']}/post", [])->assertOk();

        $this->postJson("/api/accounting/periods/{$period['id']}/close", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('year_end_close');
        $closing = $this->postJson("/api/accounting/periods/{$period['id']}/year-end-close", [
            'retained_earnings_account_id' => $retained['id'],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.lines.2.credit', '700.00')
            ->json('data');
        $this->postJson('/api/accounting/journals', [
            'fiscal_period_id' => $period['id'],
            'entry_date' => '2025-11-01',
            'description' => 'Late year adjustment',
            'lines' => [
                ['ledger_account_id' => $cash['id'], 'debit' => '10.00'],
                ['ledger_account_id' => $revenue['id'], 'credit' => '10.00'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('fiscal_period_id');

        $this->postJson("/api/accounting/journals/{$closing['id']}/post", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('journal_entry');
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/journals/{$closing['id']}/post", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'posted');

        $this->getJson('/api/accounting/reports/income-statement?from=2025-01-01&to=2025-12-31')
            ->assertOk()
            ->assertJsonPath('data.net_income', '700.00');
        $this->getJson('/api/accounting/reports/budget-vs-actual?fiscal_period_id='.$period['id'])
            ->assertOk()
            ->assertJsonPath('data.accounts.0.actual', '1000.00');

        $this->postJson("/api/accounting/periods/{$period['id']}/close", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('next_period.starts_on', '2026-01-01T00:00:00.000000Z')
            ->assertJsonPath('next_period.ends_on', '2026-12-31T00:00:00.000000Z');
        $this->getJson('/api/accounting/reports/trial-balance?as_of=2025-12-31')
            ->assertOk()
            ->assertJsonPath('data.accounts.2.balance', '0.00')
            ->assertJsonPath('data.accounts.3.balance', '0.00');
    }

    public function test_opening_balances_are_rejected_after_earlier_posted_ledger_history(): void
    {
        $cash = $this->createAccount('FY3-1000', 'Prior-year cash', 'asset');
        $equity = $this->createAccount('FY3-3000', 'Prior-year equity', 'equity');
        $priorPeriod = $this->createPeriod('Prior fiscal year', '2024-01-01', '2024-12-31');
        $nextPeriod = $this->createPeriod('Next fiscal year', '2025-01-01', '2025-12-31');
        $entry = $this->postJson('/api/accounting/journals', [
            'fiscal_period_id' => $priorPeriod['id'],
            'entry_date' => '2024-12-31',
            'description' => 'Prior ledger history',
            'lines' => [
                ['ledger_account_id' => $cash['id'], 'debit' => '10.00'],
                ['ledger_account_id' => $equity['id'], 'credit' => '10.00'],
            ],
        ])->assertCreated()->json('data');
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/journals/{$entry['id']}/post", [])->assertOk();

        $this->postJson("/api/accounting/periods/{$nextPeriod['id']}/opening-balances", [
            'lines' => [
                ['ledger_account_id' => $cash['id'], 'debit' => '10.00'],
                ['ledger_account_id' => $equity['id'], 'credit' => '10.00'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('fiscal_period');
    }

    private function createAccount(string $code, string $name, string $type): array
    {
        return $this->postJson('/api/accounting/accounts', [
            'code' => $code,
            'name' => $name,
            'type' => $type,
        ])->assertCreated()->json('data');
    }

    private function createPeriod(string $name, string $startsOn, string $endsOn): array
    {
        return $this->postJson('/api/accounting/periods', [
            'name' => $name,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
        ])->assertCreated()->json('data');
    }
}
