<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FixedAssetAccountingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
    }

    public function test_fixed_asset_requires_independent_approval_and_posts_acquisition_depreciation_and_disposal(): void
    {
        $assetAccount = $this->createAccount('FA-1600', 'Equipment', 'asset');
        $accumulatedAccount = $this->createAccount('FA-1690', 'Accumulated depreciation', 'asset');
        $expenseAccount = $this->createAccount('FA-6100', 'Depreciation expense', 'expense');
        $bankAccount = $this->createAccount('FA-1000', 'Asset bank', 'asset');
        $gainAccount = $this->createAccount('FA-4900', 'Gain on disposal', 'income');
        $lossAccount = $this->createAccount('FA-6900', 'Loss on disposal', 'expense');

        $this->postJson('/api/accounting/periods', [
            'name' => 'Fixed assets 2025',
            'starts_on' => '2025-01-01',
            'ends_on' => '2025-12-31',
        ])->assertCreated();

        $asset = $this->postJson('/api/accounting/fixed-assets', [
            'name' => 'Shop delivery van',
            'category' => 'Vehicles',
            'acquisition_date' => '2025-01-15',
            'cost' => '1200.00',
            'residual_value' => '0.00',
            'useful_life_months' => 120,
            'depreciation_method' => 'straight_line',
            'currency_code' => 'GHS',
            'fixed_asset_account_id' => $assetAccount['id'],
            'accumulated_depreciation_account_id' => $accumulatedAccount['id'],
            'depreciation_expense_account_id' => $expenseAccount['id'],
            'funding_account_id' => $bankAccount['id'],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->json('data');

        $this->postJson("/api/accounting/fixed-assets/{$asset['id']}/approve", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fixed_asset');

        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/fixed-assets/{$asset['id']}/approve", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->postJson('/api/accounting/fixed-assets/depreciation-runs', ['period_end' => '2025-02-28'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.items.0.depreciation_amount', '10.00')
            ->assertJsonPath('data.items.0.accumulated_after', '10.00');
        $this->assertSame(2, JournalEntry::query()->where('status', 'posted')->count());

        $this->postJson("/api/accounting/fixed-assets/{$asset['id']}/dispose", [
            'disposed_on' => '2025-03-15',
            'proceeds' => '1200.00',
            'proceeds_account_id' => $bankAccount['id'],
            'gain_account_id' => $gainAccount['id'],
            'loss_account_id' => $lossAccount['id'],
        ])->assertOk()
            ->assertJsonPath('data.status', 'disposed')
            ->assertJsonPath('data.disposal_proceeds', '1200.00');

        $this->getJson("/api/accounting/fixed-assets/{$asset['id']}")
            ->assertOk()
            ->assertJsonPath('data.accumulated_depreciation', '10.00')
            ->assertJsonPath('data.disposal_journal.status', 'posted');
        $this->assertSame(3, JournalEntry::query()->where('status', 'posted')->count());
    }

    public function test_depreciation_run_rejects_non_month_end_dates_and_duplicate_months(): void
    {
        $assetAccount = $this->createAccount('FA2-1600', 'Equipment two', 'asset');
        $accumulatedAccount = $this->createAccount('FA2-1690', 'Accumulated depreciation two', 'asset');
        $expenseAccount = $this->createAccount('FA2-6100', 'Depreciation expense two', 'expense');
        $bankAccount = $this->createAccount('FA2-1000', 'Asset bank two', 'asset');
        $this->postJson('/api/accounting/periods', [
            'name' => 'Fixed assets duplicate test',
            'starts_on' => '2025-01-01',
            'ends_on' => '2025-12-31',
        ])->assertCreated();

        $asset = $this->postJson('/api/accounting/fixed-assets', [
            'name' => 'Display freezer',
            'acquisition_date' => '2025-01-15',
            'cost' => '600.00',
            'useful_life_months' => 60,
            'depreciation_method' => 'reducing_balance',
            'reducing_balance_rate' => '0.20000000',
            'currency_code' => 'GHS',
            'fixed_asset_account_id' => $assetAccount['id'],
            'accumulated_depreciation_account_id' => $accumulatedAccount['id'],
            'depreciation_expense_account_id' => $expenseAccount['id'],
            'funding_account_id' => $bankAccount['id'],
        ])->assertCreated()->json('data');
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/fixed-assets/{$asset['id']}/approve", [])->assertOk();

        $this->postJson('/api/accounting/fixed-assets/depreciation-runs', ['period_end' => '2025-02-27'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period_end');
        $this->postJson('/api/accounting/fixed-assets/depreciation-runs', ['period_end' => '2025-02-28'])
            ->assertCreated()
            ->assertJsonPath('data.items.0.depreciation_amount', '10.00');
        $this->postJson('/api/accounting/fixed-assets/depreciation-runs', ['period_end' => '2025-02-28'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period_end');
        $this->postJson('/api/accounting/fixed-assets/depreciation-runs', ['period_end' => '2025-03-31'])
            ->assertCreated()
            ->assertJsonPath('data.items.0.depreciation_amount', '9.83');
    }

    private function createAccount(string $code, string $name, string $type): array
    {
        return $this->postJson('/api/accounting/accounts', [
            'code' => $code,
            'name' => $name,
            'type' => $type,
        ])->assertCreated()->json('data');
    }
}
