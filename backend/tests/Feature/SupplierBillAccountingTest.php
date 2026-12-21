<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierBillAccountingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
    }

    public function test_supplier_bill_matches_received_goods_requires_independent_approval_and_posts_settlements(): void
    {
        $grni = $this->createAccount('2100-GRNI', 'Goods received not invoiced', 'liability');
        $inputTax = $this->createAccount('1300-INPUT-TAX', 'Recoverable purchase tax', 'asset');
        $payables = $this->createAccount('2200-AP', 'Accounts payable', 'liability');
        $inventory = $this->createAccount('1200-INVENTORY', 'Inventory', 'asset');
        $bank = $this->createAccount('1000-BANK', 'Operating bank', 'asset', true);

        $this->createRule('supplier_bill_approved', 'goods_received_not_invoiced', 'debit', $grni['id']);
        $this->createRule('supplier_bill_approved', 'recoverable_purchase_tax', 'debit', $inputTax['id']);
        $this->createRule('supplier_bill_approved', 'accounts_payable', 'credit', $payables['id']);
        $this->createRule('supplier_bill_settled', 'accounts_payable', 'debit', $payables['id']);
        $this->createRule('supplier_bill_settled', 'supplier_payment', 'credit', $bank['id']);
        $this->createRule('supplier_debit_note_approved', 'accounts_payable', 'debit', $payables['id']);
        $this->createRule('supplier_debit_note_approved', 'supplier_debit_note_credit', 'credit', $inventory['id']);

        $this->postJson('/api/accounting/periods', [
            'name' => 'AP test '.today()->format('Ymd'),
            'starts_on' => today()->startOfYear()->toDateString(),
            'ends_on' => today()->endOfYear()->toDateString(),
        ])->assertCreated();

        $product = Product::create([
            'name' => 'Sugar',
            'sku' => 'AP-'.fake()->unique()->numerify('######'),
            'unit' => 'bag',
            'price' => '10.00',
            'cost_price' => '5.00',
            'stock' => 0,
            'reorder_level' => 1,
            'is_active' => true,
        ]);
        $supplier = Supplier::create(['name' => 'Provisions supplier']);
        $order = $this->postJson('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => '5.00']],
        ])->assertCreated()->json('data');
        $this->postJson("/api/purchase-orders/{$order['id']}/send", [])->assertOk();
        $receipt = $this->postJson("/api/purchase-orders/{$order['id']}/receive", [
            'items' => [['purchase_order_item_id' => $order['items'][0]['id'], 'quantity' => 2]],
        ])->assertOk()->json('receipt');
        $receiptItemId = $receipt['items'][0]['id'];

        $bill = $this->postJson('/api/accounting/supplier-bills', [
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $order['id'],
            'supplier_invoice_number' => 'SUP-INV-1001',
            'bill_date' => today()->toDateString(),
            'due_date' => today()->addDays(15)->toDateString(),
            'tax_total' => '2.00',
            'lines' => [['purchase_receipt_item_id' => $receiptItemId, 'quantity' => '2.000']],
        ])->assertCreated()
            ->assertJsonPath('data.subtotal', '10.00')
            ->assertJsonPath('data.total', '12.00')
            ->assertJsonPath('data.status', 'draft')
            ->json('data');
        $this->postJson('/api/accounting/supplier-bills', [
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $order['id'],
            'supplier_invoice_number' => 'SUP-INV-1002',
            'bill_date' => today()->toDateString(),
            'due_date' => today()->addDays(15)->toDateString(),
            'lines' => [['purchase_receipt_item_id' => $receiptItemId, 'quantity' => '0.001']],
        ])->assertUnprocessable()->assertJsonValidationErrors('lines');

        $this->postJson("/api/accounting/supplier-bills/{$bill['id']}/approve", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('supplier_bill');
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/supplier-bills/{$bill['id']}/approve", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.posting_event.status', 'posted');

        $debitNote = $this->postJson("/api/accounting/supplier-bills/{$bill['id']}/debit-notes", [
            'supplier_reference' => 'SUP-DN-1001',
            'counter_account_id' => $inventory['id'],
            'issued_on' => today()->toDateString(),
            'amount' => '2.00',
            'reason' => 'Damaged packaging allowance',
        ])->assertCreated()->json('data');
        $this->postJson("/api/accounting/supplier-bills/{$bill['id']}/debit-notes/{$debitNote['id']}/approve", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('debit_note');
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/supplier-bills/{$bill['id']}/debit-notes/{$debitNote['id']}/approve", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.posting_event.status', 'posted');

        $this->postJson("/api/accounting/supplier-bills/{$bill['id']}/settlements", [
            'settled_on' => today()->toDateString(),
            'method' => 'bank_transfer',
            'reference' => 'BANK-AP-1001',
            'amount' => '11.00',
            'ledger_account_id' => $bank['id'],
        ])->assertUnprocessable()->assertJsonValidationErrors('amount');

        $this->postJson("/api/accounting/supplier-bills/{$bill['id']}/settlements", [
            'settled_on' => today()->toDateString(),
            'method' => 'bank_transfer',
            'reference' => 'BANK-AP-1001',
            'amount' => '5.00',
            'ledger_account_id' => $bank['id'],
        ])->assertCreated()
            ->assertJsonPath('data.amount', '5.00')
            ->assertJsonPath('meta.posting_event.status', 'posted');
        $this->getJson('/api/accounting/reports/payables-aging')
            ->assertOk()
            ->assertJsonPath('data.bills.0.outstanding', '5.00')
            ->assertJsonPath('data.bills.0.bucket', 'current')
            ->assertJsonPath('data.totals.0.total', '5.00');

        $this->postJson("/api/accounting/supplier-bills/{$bill['id']}/settlements", [
            'settled_on' => today()->toDateString(),
            'method' => 'bank_transfer',
            'reference' => 'BANK-AP-1002',
            'amount' => '5.00',
            'ledger_account_id' => $bank['id'],
        ])->assertCreated();
        $this->getJson('/api/accounting/supplier-bills/'.$bill['id'])
            ->assertOk()
            ->assertJsonPath('data.status', 'settled')
            ->assertJsonPath('data.amount_credited', '2.00')
            ->assertJsonPath('data.amount_due', '0.00');
        $this->getJson('/api/accounting/reports/payables-aging')
            ->assertOk()
            ->assertJsonCount(0, 'data.bills');
    }

    public function test_purchase_order_locks_the_active_foreign_exchange_rate_for_later_bills(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'sanctum');
        $currency = $this->postJson('/api/currencies', [
            'code' => 'USD',
            'name' => 'United States Dollar',
            'symbol' => '$',
        ])->assertCreated()->json('data');
        $this->postJson("/api/currencies/{$currency['id']}/rates", [
            'rate_to_base' => '15.25000000',
            'effective_at' => now()->subMinute()->toIso8601String(),
        ])->assertCreated();
        $product = Product::create([
            'name' => 'Imported goods',
            'sku' => 'USD-'.fake()->unique()->numerify('######'),
            'unit' => 'case',
            'price' => '10.00',
            'cost_price' => '2.00',
            'stock' => 0,
            'reorder_level' => 1,
            'is_active' => true,
        ]);
        $supplier = Supplier::create(['name' => 'Foreign supplier']);

        $this->postJson('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => '2.00']],
        ])->assertCreated()
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.exchange_rate', '15.25000000');
    }

    private function createAccount(string $code, string $name, string $type, bool $cashEquivalent = false): array
    {
        return $this->postJson('/api/accounting/accounts', [
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'is_cash_equivalent' => $cashEquivalent,
        ])->assertCreated()->json('data');
    }

    private function createRule(string $event, string $amount, string $side, int $accountId): void
    {
        $this->postJson('/api/accounting/posting-rules', [
            'event_key' => $event,
            'amount_key' => $amount,
            'side' => $side,
            'ledger_account_id' => $accountId,
        ])->assertCreated();
    }
}
