<?php

namespace Tests\Feature;

use App\Models\AccountingPostingEvent;
use App\Models\BankStatementImport;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\StoreLocation;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountingCompletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
    }

    public function test_stock_adjustments_and_transfer_shortages_post_at_snapshotted_cost(): void
    {
        $inventory = $this->account('COMP-1200', 'Inventory', 'asset');
        $gain = $this->account('COMP-4900', 'Inventory adjustment gain', 'income');
        $loss = $this->account('COMP-6900', 'Inventory shrinkage', 'expense');
        $this->createPeriod('Stock accounting period');
        $this->postingRule('stock_adjustment_gain', 'inventory_asset', 'debit', $inventory);
        $this->postingRule('stock_adjustment_gain', 'inventory_adjustment_gain', 'credit', $gain);
        $this->postingRule('stock_adjustment_loss', 'inventory_asset', 'credit', $inventory);
        $this->postingRule('stock_adjustment_loss', 'inventory_shrinkage_expense', 'debit', $loss);
        $this->postingRule('inventory_transfer_variance', 'inventory_asset', 'credit', $inventory);
        $this->postingRule('inventory_transfer_variance', 'inventory_shrinkage_expense', 'debit', $loss);

        $product = $this->product('5.00', 10);
        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'quantity_change' => '2.000',
            'type' => 'adjustment',
            'note' => 'Count surplus',
        ])->assertCreated();
        $gainEvent = AccountingPostingEvent::query()->where('event_key', 'stock_adjustment_gain')->firstOrFail();
        $this->assertSame('posted', $gainEvent->status);
        $this->assertSame('10.00', $gainEvent->amounts['inventory_asset']);

        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'quantity_change' => '-1.000',
            'type' => 'adjustment',
            'note' => 'Count shortage',
        ])->assertCreated();
        $lossEvent = AccountingPostingEvent::query()->where('event_key', 'stock_adjustment_loss')->firstOrFail();
        $this->assertSame('posted', $lossEvent->status);
        $this->assertSame('5.00', $lossEvent->amounts['inventory_asset']);

        $source = StoreLocation::create([
            'code' => 'SRC-'.fake()->unique()->numerify('###'),
            'name' => 'Warehouse',
            'location_type' => 'warehouse',
        ]);
        $destination = StoreLocation::create([
            'code' => 'DST-'.fake()->unique()->numerify('###'),
            'name' => 'Shop',
            'location_type' => 'store',
        ]);
        $transferProduct = $this->product('3.00', 0);
        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $transferProduct->id,
            'store_location_id' => $source->id,
            'quantity_change' => '8.000',
            'type' => 'purchase',
            'note' => 'Warehouse receipt',
        ])->assertCreated();
        $transfer = $this->postJson('/api/inventory/transfers', [
            'from_location_id' => $source->id,
            'to_location_id' => $destination->id,
            'items' => [['product_id' => $transferProduct->id, 'quantity' => '2.000']],
        ])->assertCreated()->json('data');
        $this->postJson("/api/inventory/transfers/{$transfer['id']}/approve", [])->assertOk();
        $this->postJson("/api/inventory/transfers/{$transfer['id']}/dispatch", [
            'items' => [[
                'inventory_transfer_item_id' => $transfer['items'][0]['id'],
                'quantity' => '1.500',
            ]],
        ])->assertOk();
        $this->postJson("/api/inventory/transfers/{$transfer['id']}/receive", [
            'items' => [[
                'inventory_transfer_item_id' => $transfer['items'][0]['id'],
                'quantity' => '1.000',
            ]],
            'finalize' => true,
            'discrepancy_notes' => 'One item was damaged in transit.',
        ])->assertOk()->assertJsonPath('data.status', 'received');

        $variance = AccountingPostingEvent::query()->where('event_key', 'inventory_transfer_variance')->firstOrFail();
        $this->assertSame('posted', $variance->status);
        $this->assertSame('1.50', $variance->amounts['inventory_asset']);
    }

    public function test_stock_adjustment_without_cost_snapshot_remains_pending_with_a_clear_reason(): void
    {
        $this->createPeriod('Unpriced stock adjustment period');
        $product = $this->product('0.00', 0);

        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'quantity_change' => '1.000',
            'type' => 'adjustment',
            'note' => 'Unpriced count surplus',
        ])->assertCreated();

        $event = AccountingPostingEvent::query()->where('event_key', 'stock_adjustment_gain')->firstOrFail();
        $this->assertSame('pending', $event->status);
        $this->assertStringContainsString('unit-cost snapshot', $event->last_error);
    }

    public function test_currency_revaluation_creates_balanced_independently_approved_draft(): void
    {
        $usd = Currency::create([
            'code' => 'USD',
            'name' => 'US Dollar',
            'symbol' => '$',
            'decimal_places' => 2,
            'exchange_rate' => 1,
            'is_base' => false,
            'is_active' => true,
        ]);
        ExchangeRate::create([
            'currency_code' => $usd->code,
            'rate_to_base' => '12.00000000',
            'effective_at' => today()->endOfDay(),
            'source' => 'manual',
        ]);
        $asset = $this->account('COMP-USD-ASSET', 'USD cash', 'asset', 'USD');
        $liability = $this->account('COMP-USD-LIAB', 'USD payable', 'liability', 'USD');
        $equity = $this->account('COMP-3000', 'Opening equity', 'equity');
        $gain = $this->account('COMP-FX-GAIN', 'FX gain', 'income');
        $loss = $this->account('COMP-FX-LOSS', 'FX loss', 'expense');
        $period = $this->createPeriod('Currency revaluation period');
        $journal = $this->postJson('/api/accounting/journals', [
            'fiscal_period_id' => $period['id'],
            'entry_date' => today()->toDateString(),
            'description' => 'Opening foreign balances',
            'lines' => [
                ['ledger_account_id' => $asset['id'], 'currency_code' => 'USD', 'exchange_rate' => '10', 'debit' => '100.00'],
                ['ledger_account_id' => $liability['id'], 'currency_code' => 'USD', 'exchange_rate' => '10', 'credit' => '50.00'],
                ['ledger_account_id' => $equity['id'], 'currency_code' => 'GHS', 'credit' => '500.00'],
            ],
        ])->assertCreated()->json('data');
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/journals/{$journal['id']}/post", [])->assertOk();

        $run = $this->postJson('/api/accounting/currency-revaluations', [
            'as_of' => today()->toDateString(),
            'fx_gain_account_id' => $gain['id'],
            'fx_loss_account_id' => $loss['id'],
        ])->assertCreated()
            ->assertJsonPath('data.journal_entry.status', 'draft')
            ->json('data');
        $this->assertSame('200.00', $run['items'][0]['difference_base']);
        $this->assertSame(2, count($run['items']));
        $this->assertSame('300.00', $this->sumJournal($run['journal_entry']['lines'], 'debit_base'));
        $this->assertSame('300.00', $this->sumJournal($run['journal_entry']['lines'], 'credit_base'));

        $this->postJson("/api/accounting/journals/{$run['journal_entry_id']}/post", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('journal_entry');
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/journals/{$run['journal_entry_id']}/post", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'posted');
        $this->postJson('/api/accounting/currency-revaluations', [
            'as_of' => today()->toDateString(),
            'fx_gain_account_id' => $gain['id'],
            'fx_loss_account_id' => $loss['id'],
        ])->assertUnprocessable()->assertJsonValidationErrors('as_of');
    }

    public function test_inventory_valuation_reconciliation_reports_gl_variance(): void
    {
        $inventory = $this->account('COMP-INV-GL', 'Inventory GL', 'asset');
        $equity = $this->account('COMP-INV-EQ', 'Inventory opening equity', 'equity');
        $period = $this->createPeriod('Inventory valuation period');
        $journal = $this->postJson('/api/accounting/journals', [
            'fiscal_period_id' => $period['id'],
            'entry_date' => today()->toDateString(),
            'description' => 'Opening inventory value',
            'lines' => [
                ['ledger_account_id' => $inventory['id'], 'debit' => '10.00'],
                ['ledger_account_id' => $equity['id'], 'credit' => '10.00'],
            ],
        ])->assertCreated()->json('data');
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/journals/{$journal['id']}/post", [])->assertOk();

        $product = $this->product('2.50', 0);
        $location = StoreLocation::where('is_primary', true)->firstOrFail();
        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'store_location_id' => $location->id,
            'quantity_change' => '4.000',
            'type' => 'purchase',
            'note' => 'Opening inventory',
        ])->assertCreated();
        $this->putJson('/api/accounting/inventory-valuation/settings', [
            'ledger_account_ids' => [$inventory['id']],
        ])->assertOk();
        $url = '/api/accounting/reports/inventory-valuation';
        $this->getJson($url)
            ->assertOk()
            ->assertJsonPath('data.status', 'reconciled')
            ->assertJsonPath('data.inventory_value', '10.00')
            ->assertJsonPath('data.variance', '0.00');

        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'store_location_id' => $location->id,
            'quantity_change' => '1.000',
            'type' => 'purchase',
            'note' => 'Additional unposted inventory',
        ])->assertCreated();
        $this->getJson($url)
            ->assertOk()
            ->assertJsonPath('data.status', 'variance')
            ->assertJsonPath('data.alert', true)
            ->assertJsonPath('data.variance', '2.50');
        $this->artisan('accounting:reconcile-inventory-valuation')->assertExitCode(0);
        $this->getJson('/api/accounting/reports/inventory-valuation/reconciliations')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'variance')
            ->assertJsonPath('data.0.variance', '2.50');
    }

    public function test_tax_return_report_aggregates_sales_and_completed_return_snapshots_without_gra_submission(): void
    {
        $product = $this->product('5.00', 1);
        $sale = Sale::forceCreate([
            'sale_number' => 'TAX-'.fake()->unique()->numerify('######'),
            'subtotal' => '1000.00',
            'tax_total' => '150.00',
            'total' => '1150.00',
            'payment_method' => 'cash',
            'status' => 'paid',
            'currency' => 'GHS',
            'exchange_rate' => '1.00000000',
            'created_at' => today()->startOfMonth(),
            'updated_at' => today()->startOfMonth(),
        ]);
        $saleItem = SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => '10.000',
            'unit_price' => '100.00',
            'line_total' => '1000.00',
            'tax_total' => '150.00',
            'tax_breakdown' => [[
                'name' => 'VAT',
                'code' => 'VAT',
                'rate' => '15.000',
                'taxable_base' => '1000.00',
                'amount' => '150.00',
            ]],
        ]);
        $return = SaleReturn::create([
            'return_number' => 'TAX-RET-'.fake()->unique()->numerify('###'),
            'sale_id' => $sale->id,
            'reason' => 'customer_return',
            'status' => 'completed',
            'completed_at' => today()->toDateTimeString(),
            'subtotal' => '100.00',
            'tax_total' => '15.00',
            'total' => '115.00',
        ]);
        $return->items()->create([
            'sale_item_id' => $saleItem->id,
            'product_id' => $product->id,
            'quantity' => '1.000',
            'unit_price' => '100.00',
            'tax_total' => '15.00',
            'line_total' => '100.00',
        ]);

        $this->getJson('/api/accounting/reports/tax-return?period_start='.today()->startOfMonth()->toDateString().'&period_end='.today()->toDateString())
            ->assertOk()
            ->assertJsonPath('data.rates.0.code', 'VAT')
            ->assertJsonPath('data.rates.0.sales_tax', '150.00')
            ->assertJsonPath('data.rates.0.returns_tax', '15.00')
            ->assertJsonPath('data.rates.0.tax_due', '135.00')
            ->assertJsonPath('data.net_tax_due', '135.00')
            ->assertJsonPath('data.gra_submission', 'not_submitted');
    }

    public function test_bank_statement_export_is_csv_and_escapes_spreadsheet_formulas(): void
    {
        $ledger = $this->account('COMP-BANK', 'Export bank ledger', 'asset');
        $bank = $this->postJson('/api/accounting/bank-accounts', [
            'name' => 'Export account',
            'bank_name' => 'Test Bank',
            'account_name' => 'Retail',
            'currency' => 'GHS',
            'ledger_account_id' => $ledger['id'],
        ])->assertCreated()->json('data');
        $statement = BankStatementImport::create([
            'bank_account_id' => $bank['id'],
            'statement_reference' => 'EXPORT-TEST',
            'period_start' => today()->toDateString(),
            'period_end' => today()->toDateString(),
            'opening_balance' => '0.00',
            'closing_balance' => '-12.00',
            'source_file_name' => 'statement.csv',
            'imported_by' => auth('sanctum')->id(),
        ]);
        $statement->lines()->create([
            'transaction_date' => today()->toDateString(),
            'amount' => '-12.00',
            'reference' => '=HYPERLINK("https://example.test")',
            'description' => '@SUM(A1:A2)',
        ]);

        $response = $this->get("/api/accounting/bank-statements/{$statement->id}/export")
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'@SUM", $csv);
        $this->assertStringContainsString('-12.00', $csv);
    }

    public function test_year_end_close_uses_base_currency_balances_for_foreign_currency_income_accounts(): void
    {
        Currency::create([
            'code' => 'EUR',
            'name' => 'Euro',
            'symbol' => '€',
            'decimal_places' => 2,
            'exchange_rate' => 1,
            'is_base' => false,
            'is_active' => true,
        ]);
        $cash = $this->account('COMP-FY-CASH', 'Foreign income settlement cash', 'asset');
        $income = $this->account('COMP-FY-EUR', 'Foreign currency income', 'income', 'EUR');
        $retained = $this->account('COMP-FY-RE', 'Foreign close retained earnings', 'equity');
        $period = $this->postJson('/api/accounting/periods', [
            'name' => 'Foreign income fiscal year',
            'starts_on' => '2025-01-01',
            'ends_on' => '2025-12-31',
        ])->assertCreated()->json('data');
        $activity = $this->postJson('/api/accounting/journals', [
            'fiscal_period_id' => $period['id'],
            'entry_date' => '2025-06-30',
            'description' => 'Foreign-currency revenue',
            'lines' => [
                ['ledger_account_id' => $cash['id'], 'debit' => '1000.00'],
                ['ledger_account_id' => $income['id'], 'currency_code' => 'EUR', 'exchange_rate' => '10', 'credit' => '100.00'],
            ],
        ])->assertCreated()->json('data');
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/journals/{$activity['id']}/post", [])->assertOk();

        $close = $this->postJson("/api/accounting/periods/{$period['id']}/year-end-close", [
            'retained_earnings_account_id' => $retained['id'],
        ])->assertCreated()->json('data');
        $this->assertSame('1000.00', $close['lines'][0]['debit_base']);
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/journals/{$close['id']}/post", [])->assertOk();
        $this->postJson("/api/accounting/periods/{$period['id']}/close", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');
    }

    private function account(string $code, string $name, string $type, string $currency = 'GHS'): array
    {
        return $this->postJson('/api/accounting/accounts', [
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'currency' => $currency,
        ])->assertCreated()->json('data');
    }

    private function createPeriod(string $name): array
    {
        return $this->postJson('/api/accounting/periods', [
            'name' => $name,
            'starts_on' => today()->startOfYear()->toDateString(),
            'ends_on' => today()->endOfYear()->toDateString(),
        ])->assertCreated()->json('data');
    }

    private function postingRule(string $event, string $amount, string $side, array $account): void
    {
        $this->postJson('/api/accounting/posting-rules', [
            'event_key' => $event,
            'amount_key' => $amount,
            'side' => $side,
            'ledger_account_id' => $account['id'],
        ])->assertCreated();
    }

    private function product(string $cost, float $stock): Product
    {
        return Product::create([
            'name' => 'Accounting provisions',
            'sku' => 'ACC-'.fake()->unique()->numerify('######'),
            'unit' => 'each',
            'price' => '10.00',
            'cost_price' => $cost,
            'stock' => $stock,
            'reorder_level' => 1,
            'is_active' => true,
        ]);
    }

    private function sumJournal(array $lines, string $key): string
    {
        return number_format(array_sum(array_map(fn ($line) => (float) $line[$key], $lines)), 2, '.', '');
    }
}
