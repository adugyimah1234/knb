<?php

namespace Tests\Feature;

use App\Mail\CustomerNotificationMail;
use App\Models\Product;
use App\Models\ProviderIntegration;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierPortalAccount;
use App\Models\SupplierProduct;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SupplierPortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
    }

    public function test_supplier_can_only_view_and_update_its_own_purchase_orders(): void
    {
        [$supplier, $account] = $this->supplierAccount('supplier@example.com');
        $otherSupplier = Supplier::create(['name' => 'Other supplier']);
        $order = $this->purchaseOrder($supplier, 'PO-SUPPLIER-001');
        $draftOrder = $this->purchaseOrder($supplier, 'PO-SUPPLIER-DRAFT');
        $draftOrder->update(['status' => 'draft']);
        $otherOrder = $this->purchaseOrder($otherSupplier, 'PO-SUPPLIER-002');
        $token = $this->login($account);

        $this->withToken($token)->getJson('/api/supplier-portal/orders')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $order->id);

        $this->withToken($token)->getJson("/api/supplier-portal/orders/{$otherOrder->id}")
            ->assertNotFound();
        $this->withToken($token)->getJson("/api/supplier-portal/orders/{$draftOrder->id}")
            ->assertNotFound();

        $this->withToken($token)->postJson("/api/supplier-portal/orders/{$order->id}/response", [
            'response' => 'accepted',
            'expected_at' => now()->addDays(4)->toDateString(),
            'note' => 'We can supply the full quantity.',
        ])->assertOk()
            ->assertJsonPath('data.supplier_response_status', 'accepted');

        $this->withToken($token)->postJson("/api/supplier-portal/orders/{$order->id}/response", [
            'response' => 'declined',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('response');

        $this->withToken($token)->postJson("/api/supplier-portal/orders/{$order->id}/shipment", [
            'tracking_reference' => 'TRACK-123',
            'expected_at' => now()->addDays(3)->toDateString(),
        ])->assertOk()
            ->assertJsonPath('data.supplier_response_status', 'shipped')
            ->assertJsonPath('data.supplier_tracking_reference', 'TRACK-123');

        $this->assertDatabaseHas('purchase_orders', [
            'id' => $order->id,
            'supplier_response_status' => 'shipped',
        ]);
    }

    public function test_supplier_can_update_only_its_own_supply_availability(): void
    {
        [$supplier, $account] = $this->supplierAccount('catalog-supplier@example.com');
        $otherSupplier = Supplier::create(['name' => 'Different supplier']);
        $product = Product::create([
            'name' => 'Portal Supply Item',
            'sku' => 'PORTAL-SUPPLY-001',
            'price' => '10.00',
        ]);
        $supply = $this->supplierProduct($supplier, $product);
        $otherSupply = $this->supplierProduct($otherSupplier, $product);
        $token = $this->login($account);

        $this->withToken($token)->getJson('/api/supplier-portal/supplies')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $supply->id);

        $this->withToken($token)->patchJson("/api/supplier-portal/supplies/{$supply->id}", [
            'is_available' => false,
            'lead_time_days' => 12,
        ])->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.lead_time_days', 12);

        $this->withToken($token)->patchJson("/api/supplier-portal/supplies/{$otherSupply->id}", [
            'is_available' => false,
        ])->assertNotFound();
    }

    public function test_purchasing_a_product_adds_it_to_the_supplier_portal_supply_list(): void
    {
        $supplier = Supplier::create(['name' => 'New supply partner']);
        $product = Product::create([
        'name' => 'Newly ordered item',
        'sku' => 'NEW-SUPPLY-001',
        'price' => '25.00',
        ]);
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');

        $this->postJson('/api/purchase-orders', [
        'supplier_id' => $supplier->id,
        'items' => [['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 12.50]],
        ])->assertCreated();

        $this->assertDatabaseHas('supplier_products', [
        'supplier_id' => $supplier->id,
        'product_id' => $product->id,
        'product_variant_id' => null,
        'unit_cost' => '12.50',
        'is_active' => true,
        ]);
    }

    public function test_sending_an_order_notifies_an_activated_supplier_when_email_is_not_configured(): void
    {
        [$supplier] = $this->supplierAccount('notify@example.com');
        $order = $this->purchaseOrder($supplier, 'PO-NOTIFY-001');
        $order->update(['status' => 'draft']);
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');

        $this->postJson("/api/purchase-orders/{$order->id}/send")
            ->assertOk()
            ->assertJsonPath('data.status', 'ordered')
            ->assertJsonPath('data.supplier_notification.sent', false)
            ->assertJsonPath(
                'data.supplier_notification.message',
                'No enabled SMTP integration is configured; the order is available in the supplier portal.',
            );

        $this->assertDatabaseHas('purchase_orders', [
            'id' => $order->id,
            'status' => 'ordered',
        ]);
    }

    public function test_sending_an_order_emails_an_activated_portal_supplier(): void
    {
        Mail::fake();
        [$supplier] = $this->supplierAccount('orders@example.com');
        $order = $this->purchaseOrder($supplier, 'PO-EMAIL-001');
        $order->update(['status' => 'draft']);
        ProviderIntegration::create([
            'code' => 'supplier-email-test',
            'name' => 'Supplier email',
            'category' => 'email',
            'driver' => 'smtp',
            'credentials' => [
                'host' => 'smtp.example.com',
                'port' => 587,
                'username' => 'retail@example.com',
                'password' => 'email-test-password',
                'encryption' => 'tls',
                'from_address' => 'retail@example.com',
                'from_name' => 'RetailPro',
            ],
            'is_enabled' => true,
            'is_default' => true,
        ]);
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');

        $this->postJson("/api/purchase-orders/{$order->id}/send")
            ->assertOk()
            ->assertJsonPath('data.supplier_notification.sent', true)
            ->assertJsonPath('data.supplier_notification.message', null);

        Mail::assertSent(CustomerNotificationMail::class, fn (CustomerNotificationMail $mail): bool => $mail->hasTo('orders@example.com')
            && str_contains($mail->messageBody, 'PO-EMAIL-001'));
    }

    public function test_staff_can_issue_one_time_supplier_invitation_and_supplier_can_activate_it(): void
    {
        $supplier = Supplier::create([
            'name' => 'Invited supplier',
            'contact_name' => 'Supplier Contact',
            'email' => 'invite@example.com',
        ]);
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');

        $invitation = $this->postJson("/api/suppliers/{$supplier->id}/portal-invitation", [])
            ->assertOk()
            ->assertJsonPath('data.email', 'invite@example.com')
            ->json('data');

        $this->assertDatabaseHas('supplier_portal_accounts', [
            'supplier_id' => $supplier->id,
            'email' => 'invite@example.com',
            'password' => null,
        ]);

        $response = $this->postJson('/api/supplier-portal/activate', [
            'email' => $invitation['email'],
            'token' => $invitation['invitation_token'],
            'password' => 'supplier-password-2026',
            'password_confirmation' => 'supplier-password-2026',
        ])->assertOk()
            ->assertJsonPath('data.account.supplier.name', 'Invited supplier')
            ->assertJsonMissing(['password' => 'supplier-password-2026']);

        $this->assertNotEmpty($response->json('data.token'));
        $this->assertDatabaseMissing('supplier_portal_accounts', [
            'supplier_id' => $supplier->id,
            'invitation_token_hash' => hash('sha256', $invitation['invitation_token']),
        ]);
        $this->postJson('/api/supplier-portal/activate', [
            'email' => $invitation['email'],
            'token' => $invitation['invitation_token'],
            'password' => 'supplier-password-2027',
            'password_confirmation' => 'supplier-password-2027',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('token');
        $this->assertTrue(Hash::check(
            'supplier-password-2026',
            SupplierPortalAccount::query()->where('supplier_id', $supplier->id)->value('password'),
        ));
    }

    public function test_supplier_portal_token_cannot_access_staff_routes(): void
    {
        [, $account] = $this->supplierAccount('isolated@example.com');
        $supplierToken = $this->login($account);

        $this->withToken($supplierToken)->getJson('/api/auth/me')->assertUnauthorized();
        $this->assertSame(1, $account->tokens()->count());
    }

    public function test_staff_token_cannot_access_supplier_portal_routes(): void
    {
        $staff = User::factory()->create(['role' => 'admin']);
        $staffToken = $staff->createToken('staff-test')->plainTextToken;

        $this->withToken($staffToken)->getJson('/api/supplier-portal/me')->assertUnauthorized();
        $this->assertSame(1, $staff->tokens()->count());
    }

    private function supplierAccount(string $email): array
    {
        $supplier = Supplier::create(['name' => 'Portal supplier', 'is_active' => true]);
        $account = SupplierPortalAccount::create([
            'supplier_id' => $supplier->id,
            'name' => 'Portal contact',
            'email' => $email,
            'password' => 'supplier-password-2026',
            'is_active' => true,
        ]);

        return [$supplier, $account];
    }

    private function purchaseOrder(Supplier $supplier, string $number): PurchaseOrder
    {
        return PurchaseOrder::create([
            'order_number' => $number,
            'supplier_id' => $supplier->id,
            'currency' => 'GHS',
            'exchange_rate' => '1.00000000',
            'status' => 'ordered',
            'subtotal' => '100.00',
            'tax_total' => '0.00',
            'total' => '100.00',
        ]);
    }

    private function supplierProduct(Supplier $supplier, Product $product): SupplierProduct
    {
        return SupplierProduct::create([
            'supplier_id' => $supplier->id,
            'product_id' => $product->id,
            'unit_cost' => '10.00',
            'minimum_order_quantity' => '1.000',
            'is_active' => true,
        ]);
    }

    private function login(SupplierPortalAccount $account): string
    {
        $response = $this->postJson('/api/supplier-portal/login', [
            'email' => $account->email,
            'password' => 'supplier-password-2026',
        ])->assertOk();

        return $response->json('data.token');
    }
}
