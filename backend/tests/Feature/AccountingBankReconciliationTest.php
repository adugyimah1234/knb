<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Product;
use App\Models\Supplier;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class AccountingBankReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
    }

    public function test_csv_bank_statement_auto_matches_and_reconciles_against_posted_ledger_lines(): void
    {
        $cash = $this->postJson('/api/accounting/accounts', [
            'code' => '1000-BANK',
            'name' => 'Operating bank',
            'type' => 'asset',
            'currency' => 'GHS',
            'is_cash_equivalent' => true,
        ])->assertCreated()->json('data');
        $revenue = $this->postJson('/api/accounting/accounts', [
            'code' => '4000-SALES',
            'name' => 'Sales',
            'type' => 'income',
            'cash_flow_category' => 'operating',
        ])->assertCreated()->json('data');
        $bank = $this->postJson('/api/accounting/bank-accounts', [
            'name' => 'Operating account',
            'bank_name' => 'Example Bank',
            'account_name' => 'KNB Retail',
            'account_number' => '1234567890',
            'currency' => 'GHS',
            'ledger_account_id' => $cash['id'],
        ])->assertCreated()
            ->assertJsonPath('data.account_number_masked', '****7890')
            ->json('data');
        $period = $this->postJson('/api/accounting/periods', [
            'name' => 'Bank test '.today()->format('Ymd'),
            'starts_on' => today()->startOfYear()->toDateString(),
            'ends_on' => today()->endOfYear()->toDateString(),
        ])->assertCreated()->json('data');
        $journal = $this->postJson('/api/accounting/journals', [
            'fiscal_period_id' => $period['id'],
            'entry_date' => today()->toDateString(),
            'description' => 'Bank deposit',
            'lines' => [
                ['ledger_account_id' => $cash['id'], 'debit' => '100.00', 'credit' => '0.00'],
                ['ledger_account_id' => $revenue['id'], 'debit' => '0.00', 'credit' => '100.00'],
            ],
        ])->assertCreated()->json('data');
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/journals/{$journal['id']}/post", [])
            ->assertOk();

        $csv = UploadedFile::fake()->createWithContent(
            'statement.csv',
            "transaction_date,amount,reference,description\n".today()->toDateString().",100.00,DEP-1,Deposit\n",
        );
        $statement = $this->post("/api/accounting/bank-accounts/{$bank['id']}/statements/import", [
            'statement_reference' => 'STMT-2026-01',
            'period_start' => today()->toDateString(),
            'period_end' => today()->toDateString(),
            'opening_balance' => '0.00',
            'closing_balance' => '100.00',
            'statement_file' => $csv,
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.lines.0.journal_entry_line_id', $journal['lines'][0]['id'])
            ->json('data');

        $this->postJson("/api/accounting/bank-statements/{$statement['id']}/reconcile", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'reconciled');
        $this->getJson('/api/accounting/reports/cash-flow?from='.today()->toDateString().'&to='.today()->toDateString())
            ->assertOk()
            ->assertJsonPath('data.operating', '100.00')
            ->assertJsonPath('data.opening_cash', '0.00')
            ->assertJsonPath('data.closing_cash', '100.00')
            ->assertJsonPath('data.unclassified', '0.00');
    }

    public function test_cash_flow_reports_unclassified_movements_and_cannot_reconcile_unmatched_lines(): void
    {
        $cash = $this->postJson('/api/accounting/accounts', [
            'code' => '1001-CASH',
            'name' => 'Till',
            'type' => 'asset',
            'is_cash_equivalent' => true,
        ])->assertCreated()->json('data');
        $equity = $this->postJson('/api/accounting/accounts', [
            'code' => '3001-OPEN',
            'name' => 'Opening equity',
            'type' => 'equity',
        ])->assertCreated()->json('data');
        $period = $this->postJson('/api/accounting/periods', [
            'name' => 'Cash flow test '.today()->format('Ymd'),
            'starts_on' => today()->startOfYear()->toDateString(),
            'ends_on' => today()->endOfYear()->toDateString(),
        ])->assertCreated()->json('data');
        $journal = $this->postJson('/api/accounting/journals', [
            'fiscal_period_id' => $period['id'],
            'entry_date' => today()->toDateString(),
            'description' => 'Unclassified opening cash',
            'lines' => [
                ['ledger_account_id' => $cash['id'], 'debit' => '75.00', 'credit' => '0.00'],
                ['ledger_account_id' => $equity['id'], 'debit' => '0.00', 'credit' => '75.00'],
            ],
        ])->assertCreated()->json('data');
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/journals/{$journal['id']}/post", [])
            ->assertOk();

        $this->getJson('/api/accounting/reports/cash-flow?from='.today()->toDateString().'&to='.today()->toDateString())
            ->assertOk()
            ->assertJsonPath('data.unclassified', '75.00')
            ->assertJsonPath('data.unclassified_entries', 1)
            ->assertJsonPath('data.closing_cash', '75.00');

        $secondaryCash = $this->postJson('/api/accounting/accounts', [
            'code' => '1002-SECONDARY',
            'name' => 'Secondary bank',
            'type' => 'asset',
            'is_cash_equivalent' => true,
        ])->assertCreated()->json('data');
        $bank = $this->postJson('/api/accounting/bank-accounts', [
            'name' => 'Secondary account',
            'bank_name' => 'Example Bank',
            'account_name' => 'KNB Retail',
            'currency' => 'GHS',
            'ledger_account_id' => $secondaryCash['id'],
        ])->assertCreated()->json('data');
        $csv = UploadedFile::fake()->createWithContent(
            'unmatched.csv',
            "transaction_date,amount\n".today()->toDateString().",5.00\n",
        );
        $statement = $this->post("/api/accounting/bank-accounts/{$bank['id']}/statements/import", [
            'statement_reference' => 'STMT-UNMATCHED',
            'period_start' => today()->toDateString(),
            'period_end' => today()->toDateString(),
            'opening_balance' => '0.00',
            'closing_balance' => '5.00',
            'statement_file' => $csv,
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data');

        $this->postJson("/api/accounting/bank-statements/{$statement['id']}/reconcile", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('lines');
    }

    public function test_received_purchase_posts_inventory_and_payable_when_rules_are_configured(): void
    {
        $inventory = $this->postJson('/api/accounting/accounts', [
            'code' => '1200-INVENTORY',
            'name' => 'Inventory',
            'type' => 'asset',
        ])->assertCreated()->json('data');
        $payable = $this->postJson('/api/accounting/accounts', [
            'code' => '2100-GRNI',
            'name' => 'Goods received not invoiced',
            'type' => 'liability',
        ])->assertCreated()->json('data');
        $this->postJson('/api/accounting/posting-rules', [
            'event_key' => 'purchase_receipt',
            'amount_key' => 'inventory_asset',
            'side' => 'debit',
            'ledger_account_id' => $inventory['id'],
        ])->assertCreated();
        $this->postJson('/api/accounting/posting-rules', [
            'event_key' => 'purchase_receipt',
            'amount_key' => 'goods_received_not_invoiced',
            'side' => 'credit',
            'ledger_account_id' => $payable['id'],
        ])->assertCreated();
        $this->postJson('/api/accounting/periods', [
            'name' => 'Purchase posting '.today()->format('Ymd'),
            'starts_on' => today()->startOfYear()->toDateString(),
            'ends_on' => today()->endOfYear()->toDateString(),
        ])->assertCreated();
        $product = Product::create([
            'name' => 'Stock item',
            'sku' => 'PURCHASE-'.fake()->unique()->numerify('######'),
            'unit' => 'each',
            'price' => '10.00',
            'cost_price' => '5.00',
            'stock' => 0,
            'reorder_level' => 1,
            'is_active' => true,
        ]);
        $supplier = Supplier::create(['name' => 'Supplier']);
        $order = $this->postJson('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => '5.00']],
        ])->assertCreated()->json('data');
        $this->postJson("/api/purchase-orders/{$order['id']}/send", [])
            ->assertOk();
        $this->postJson("/api/purchase-orders/{$order['id']}/receive", [
            'items' => [['purchase_order_item_id' => $order['items'][0]['id'], 'quantity' => 2]],
        ])->assertOk();

        $event = \App\Models\AccountingPostingEvent::query()
            ->where('event_key', 'purchase_receipt')
            ->firstOrFail();
        $this->assertSame('posted', $event->status);
        $this->assertSame('10.00', $event->journalEntry->lines()->where('ledger_account_id', $inventory['id'])->value('debit'));
        $this->assertSame('10.00', $event->journalEntry->lines()->where('ledger_account_id', $payable['id'])->value('credit'));
    }

    public function test_completed_restocked_sale_return_creates_an_accounting_event(): void
    {
        $product = Product::create([
            'name' => 'Return item',
            'sku' => 'RETURN-'.fake()->unique()->numerify('######'),
            'unit' => 'each',
            'price' => '10.00',
            'cost_price' => '4.00',
            'stock' => 2,
            'reorder_level' => 1,
            'is_active' => true,
        ]);
        $sale = $this->postJson('/api/sales', [
            'payment_method' => 'cash',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated()->json('data');
        $saleReturn = $this->postJson("/api/sales/{$sale['id']}/returns", [
            'reason' => 'customer_changed_mind',
            'refund_method' => 'cash',
            'items' => [[
                'sale_item_id' => $sale['items'][0]['id'],
                'quantity' => 1,
                'restock' => true,
            ]],
        ])->assertCreated()->json('data');
        $this->postJson("/api/refunds/{$saleReturn['refunds'][0]['id']}/complete", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $event = \App\Models\AccountingPostingEvent::query()
            ->where('event_key', 'sale_return_completed')
            ->firstOrFail();
        $this->assertSame('pending', $event->status);
        $this->assertSame('10.00', $event->amounts['sales_returns']);
        $this->assertSame('4.00', $event->amounts['inventory_asset']);
        $this->assertSame('4.00', $event->amounts['cost_of_goods_sold']);
    }
}
