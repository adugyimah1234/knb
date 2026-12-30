<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerPaymentMethod;
use App\Models\Product;
use App\Models\ProviderIntegration;
use App\Models\Sale;
use App\Models\User;
use App\Services\GoogleIdentityTokenVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class StorefrontCustomerAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    public function test_registration_reuses_existing_customer_and_links_historical_marketplace_sale(): void
    {
        $legacy = Customer::create([
            'name' => 'Morrison Adu',
            'email' => 'morrison@example.com',
            'phone' => '+233558477190',
            'is_active' => true,
        ]);

        Sale::create([
            'sale_number' => 'SL-HISTORICAL-001',
            'customer_id' => $legacy->id,
            'customer_name' => 'Morrison Adu',
            'customer_email' => 'morrison@example.com',
            'currency' => 'GHS',
            'subtotal' => '100.00',
            'tax_total' => '20.00',
            'total' => '120.00',
            'payment_method' => 'online',
            'status' => 'pending',
            'source' => 'marketplace',
            'delivery_status' => 'pending',
            'tracking_token' => (string) Str::uuid(),
        ]);

        $registration = $this->postJson('/api/store/v1/customer/register', [
            'name' => 'Morrison Adu',
            'email' => 'morrison@example.com',
            'phone' => '+233558477190',
            'password' => 'a-safe-password-123',
            'password_confirmation' => 'a-safe-password-123',
        ])->assertCreated();

        $token = $registration->json('data.token');
        $customer = Customer::query()->where('account_email', 'morrison@example.com')->firstOrFail();

        $this->assertDatabaseHas('customers', [
            'id' => $legacy->id,
            'account_email' => 'morrison@example.com',
        ]);
        $this->assertDatabaseHas('sales', [
            'sale_number' => 'SL-HISTORICAL-001',
            'customer_id' => $customer->id,
        ]);

        $this->withToken($token)
            ->getJson('/api/store/v1/customer/orders')
            ->assertOk()
            ->assertJsonFragment(['sale_number' => 'SL-HISTORICAL-001']);
    }

    public function test_customer_can_register_sign_in_and_sign_out_without_receiving_password_data(): void
    {
        $registration = $this->postJson('/api/store/v1/customer/register', [
            'name' => 'Ama Mensah',
            'email' => 'Ama@example.com',
            'phone' => '+233200000001',
            'password' => 'a-safe-password-123',
            'password_confirmation' => 'a-safe-password-123',
        ]);

        $registration
            ->assertCreated()
            ->assertJsonPath('data.customer.email', 'ama@example.com')
            ->assertJsonMissingPath('data.customer.password');

        $customer = Customer::query()->where('account_email', 'ama@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('a-safe-password-123', $customer->password));

        $login = $this->postJson('/api/store/v1/customer/login', [
            'email' => 'AMA@example.com',
            'password' => 'a-safe-password-123',
        ])->assertOk();

        $token = $login->json('data.token');
        $this->withToken($token)
            ->getJson('/api/store/v1/customer')
            ->assertOk()
            ->assertJsonPath('data.id', $customer->id);

        $this->withToken($token)->postJson('/api/store/v1/customer/logout')->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => (int) explode('|', $token, 2)[0],
        ]);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/store/v1/customer')->assertUnauthorized();
    }

    public function test_registration_rejects_duplicate_account_emails_and_mismatched_passwords(): void
    {
        $payload = [
            'name' => 'Ama Mensah',
            'email' => 'ama@example.com',
            'phone' => '+233200000001',
            'password' => 'a-safe-password-123',
            'password_confirmation' => 'a-safe-password-123',
        ];
        $this->postJson('/api/store/v1/customer/register', $payload)->assertCreated();
        $this->postJson('/api/store/v1/customer/register', $payload)->assertUnprocessable();

        $payload['email'] = 'another@example.com';
        $payload['password_confirmation'] = 'different-password';
        $this->postJson('/api/store/v1/customer/register', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    public function test_customer_can_update_profile_and_rotate_password(): void
    {
        $registration = $this->postJson('/api/store/v1/customer/register', [
            'name' => 'Ama Mensah',
            'email' => 'ama@example.com',
            'phone' => '+233200000001',
            'password' => 'a-safe-password-123',
            'password_confirmation' => 'a-safe-password-123',
        ])->assertCreated();
        $token = $registration->json('data.token');
        $customer = Customer::query()->where('account_email', 'ama@example.com')->firstOrFail();

        $this->withToken($token)->putJson('/api/store/v1/customer', [
            'name' => 'Ama Boateng',
            'phone' => '+233200000002',
        ])->assertOk()->assertJsonPath('data.name', 'Ama Boateng');

        $this->withToken($token)->putJson('/api/store/v1/customer/password', [
            'current_password' => 'a-safe-password-123',
            'password' => 'an-even-safer-password-456',
            'password_confirmation' => 'an-even-safer-password-456',
        ])->assertOk();

        $this->assertTrue(Hash::check('an-even-safer-password-456', $customer->fresh()->password));
        $this->postJson('/api/store/v1/customer/login', [
            'email' => 'ama@example.com',
            'password' => 'a-safe-password-123',
        ])->assertUnprocessable();
        $this->postJson('/api/store/v1/customer/login', [
            'email' => 'ama@example.com',
            'password' => 'an-even-safer-password-456',
        ])->assertOk();
    }

    public function test_customer_can_change_email_and_delete_account(): void
    {
        $registration = $this->postJson('/api/store/v1/customer/register', [
            'name' => 'Ama Mensah',
            'email' => 'ama@example.com',
            'phone' => '+233200000001',
            'password' => 'a-safe-password-123',
            'password_confirmation' => 'a-safe-password-123',
        ])->assertCreated();
        $token = $registration->json('data.token');
        $customer = Customer::query()->where('account_email', 'ama@example.com')->firstOrFail();

        $this->withToken($token)->putJson('/api/store/v1/customer', [
            'name' => 'Ama Mensah',
            'phone' => '+233200000001',
            'email' => 'new@example.com',
        ])->assertOk()->assertJsonPath('data.email', 'new@example.com');

        $this->assertDatabaseHas('customers', [
            'id' => $customer->id,
            'account_email' => 'new@example.com',
        ]);

        $this->withToken($token)->deleteJson('/api/store/v1/customer')->assertOk();
        $this->assertDatabaseMissing('customers', ['id' => $customer->id]);
    }

    public function test_customer_can_manage_saved_addresses_and_only_one_default(): void
    {
        $registration = $this->postJson('/api/store/v1/customer/register', [
            'name' => 'Ama Mensah',
            'email' => 'ama@example.com',
            'phone' => '+233200000001',
            'password' => 'a-safe-password-123',
            'password_confirmation' => 'a-safe-password-123',
        ])->assertCreated();
        $token = $registration->json('data.token');

        $first = $this->withToken($token)->postJson('/api/store/v1/customer/addresses', [
            'label' => 'Home',
            'recipient_name' => 'Ama Mensah',
            'phone' => '+233200000001',
            'address_line_1' => '12 Market Street',
            'city' => 'Accra',
            'region' => 'Greater Accra',
            'postal_code' => 'GA-123',
            'country' => 'gh',
            'is_default' => true,
        ])->assertCreated()->assertJsonPath('data.is_default', true);

        $second = $this->withToken($token)->postJson('/api/store/v1/customer/addresses', [
            'label' => 'Work',
            'recipient_name' => 'Ama Mensah',
            'phone' => '+233200000002',
            'address_line_1' => '5 Office Road',
            'city' => 'Tema',
            'region' => 'Greater Accra',
            'country' => 'GH',
            'is_default' => true,
        ])->assertCreated()->assertJsonPath('data.is_default', true);

        $this->assertDatabaseHas('customer_addresses', [
            'id' => $first->json('data.id'),
            'is_default' => false,
        ]);
        $this->assertDatabaseHas('customer_addresses', [
            'id' => $second->json('data.id'),
            'is_default' => true,
        ]);

        $this->withToken($token)->postJson('/api/store/v1/customer/addresses/'.$first->json('data.id').'/default')
            ->assertOk()
            ->assertJsonPath('data.is_default', true);

        $this->withToken($token)->getJson('/api/store/v1/customer/addresses')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first->json('data.id'));

        $this->withToken($token)->deleteJson('/api/store/v1/customer/addresses/'.$second->json('data.id'))
            ->assertOk();
        $this->assertDatabaseMissing('customer_addresses', ['id' => $second->json('data.id')]);
    }

    public function test_customer_can_manage_wishlist(): void
    {
        $registration = $this->postJson('/api/store/v1/customer/register', [
            'name' => 'Ama Mensah',
            'email' => 'ama@example.com',
            'phone' => '+233200000001',
            'password' => 'a-safe-password-123',
            'password_confirmation' => 'a-safe-password-123',
        ])->assertCreated();
        $token = $registration->json('data.token');
        $product = Product::create([
            'name' => 'Rice',
            'sku' => 'RICE-001',
            'slug' => 'rice',
            'price' => '25.00',
            'status' => 'publish',
            'is_active' => true,
            'is_web_visible' => true,
        ]);

        $this->withToken($token)->postJson('/api/store/v1/customer/wishlist', [
            'product_id' => $product->id,
        ])->assertCreated()->assertJsonPath('data.product_id', $product->id);

        $this->withToken($token)->getJson('/api/store/v1/customer/wishlist')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'rice');

        $this->withToken($token)->deleteJson('/api/store/v1/customer/wishlist/'.$product->id)->assertOk();
        $this->assertDatabaseCount('wishlists', 0);
    }

    public function test_storefront_can_request_back_in_stock_notification(): void
    {
        $product = Product::create([
            'name' => 'Rice',
            'sku' => 'RICE-001',
            'slug' => 'rice',
            'price' => '25.00',
            'status' => 'publish',
            'is_active' => true,
            'is_web_visible' => true,
        ]);

        $this->postJson('/api/store/v1/stock-notifications', [
            'product_id' => $product->id,
            'email' => 'Ama@example.com',
        ])->assertCreated()->assertJsonPath('data.message', 'We will email you when this product is back in stock.');

        $this->assertDatabaseHas('stock_notifications', [
            'product_id' => $product->id,
            'email' => 'ama@example.com',
            'status' => 'pending',
        ]);
    }

    public function test_customer_can_manage_saved_payment_methods(): void
    {
        $registration = $this->postJson('/api/store/v1/customer/register', [
            'name' => 'Ama Mensah',
            'email' => 'ama@example.com',
            'phone' => '+233200000001',
            'password' => 'a-safe-password-123',
            'password_confirmation' => 'a-safe-password-123',
        ])->assertCreated();
        $token = $registration->json('data.token');
        $customer = Customer::query()->where('account_email', 'ama@example.com')->firstOrFail();
        $method = CustomerPaymentMethod::create([
            'customer_id' => $customer->id,
            'provider' => 'paystack',
            'provider_reference' => 'AUTH-test',
            'brand' => 'visa',
            'last4' => '1234',
            'exp_month' => 12,
            'exp_year' => 2030,
            'is_default' => true,
        ]);

        $this->withToken($token)->getJson('/api/store/v1/customer/payment-methods')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.last4', '1234');

        $this->withToken($token)->deleteJson('/api/store/v1/customer/payment-methods/'.$method->id)->assertOk();
        $this->assertDatabaseMissing('customer_payment_methods', ['id' => $method->id]);
    }

    public function test_staff_tokens_cannot_read_customer_account_data(): void
    {
        $staff = User::factory()->create();
        $token = $staff->createToken('test-staff')->plainTextToken;

        $this->withToken($token)->getJson('/api/store/v1/customer')->assertForbidden();
    }

    public function test_google_sign_in_creates_and_reuses_a_customer_account(): void
    {
        $identity = [
            'sub' => 'google-sub-123',
            'email' => 'ama@gmail.com',
            'name' => 'Ama Mensah',
            'email_is_trusted' => true,
        ];
        $verifier = \Mockery::mock(GoogleIdentityTokenVerifier::class);
        $verifier->shouldReceive('verify')->twice()->with('valid-google-credential')->andReturn($identity);
        $this->app->instance(GoogleIdentityTokenVerifier::class, $verifier);

        $first = $this->postJson('/api/store/v1/customer/google', [
            'credential' => 'valid-google-credential',
        ])->assertCreated()
            ->assertJsonPath('data.customer.email', 'ama@gmail.com')
            ->assertJsonMissingPath('data.customer.password');

        $customer = Customer::query()->where('google_id', 'google-sub-123')->firstOrFail();
        $this->assertNull($customer->password);
        $this->assertSame($customer->id, $first->json('data.customer.id'));

        $this->postJson('/api/store/v1/customer/google', [
            'credential' => 'valid-google-credential',
        ])->assertOk()->assertJsonPath('data.customer.id', $customer->id);

        $this->assertSame(1, Customer::query()->where('google_id', 'google-sub-123')->count());
    }

    public function test_google_sign_in_links_only_authoritative_verified_emails_to_existing_accounts(): void
    {
        $customer = Customer::create([
            'name' => 'Ama Mensah',
            'email' => 'ama@gmail.com',
            'account_email' => 'ama@gmail.com',
            'password' => 'a-safe-password-123',
            'is_active' => true,
        ]);
        $verifier = \Mockery::mock(GoogleIdentityTokenVerifier::class);
        $verifier->shouldReceive('verify')->once()->andReturn([
            'sub' => 'google-sub-456',
            'email' => 'ama@gmail.com',
            'name' => 'Ama Mensah',
            'email_is_trusted' => true,
        ]);
        $this->app->instance(GoogleIdentityTokenVerifier::class, $verifier);

        $this->postJson('/api/store/v1/customer/google', [
            'credential' => 'valid-google-credential',
        ])->assertOk()->assertJsonPath('data.customer.id', $customer->id);

        $this->assertSame('google-sub-456', $customer->fresh()->google_id);
    }

    public function test_google_sign_in_does_not_claim_a_guest_customer_by_matching_email(): void
    {
        $guest = Customer::create([
            'name' => 'Ama Mensah',
            'email' => 'ama@gmail.com',
            'is_active' => true,
        ]);
        $verifier = \Mockery::mock(GoogleIdentityTokenVerifier::class);
        $verifier->shouldReceive('verify')->once()->andReturn([
            'sub' => 'google-sub-guest',
            'email' => 'ama@gmail.com',
            'name' => 'Ama Mensah',
            'email_is_trusted' => true,
        ]);
        $this->app->instance(GoogleIdentityTokenVerifier::class, $verifier);

        $response = $this->postJson('/api/store/v1/customer/google', [
            'credential' => 'valid-google-credential',
        ])->assertCreated();

        $this->assertNotSame($guest->id, $response->json('data.customer.id'));
        $this->assertNull($guest->fresh()->google_id);
        $this->assertSame('ama@gmail.com', Customer::query()->where('google_id', 'google-sub-guest')->firstOrFail()->account_email);
    }

    public function test_google_sign_in_does_not_link_an_untrusted_email_to_a_password_account(): void
    {
        $existing = Customer::create([
            'name' => 'Ama Mensah',
            'email' => 'ama@example.com',
            'account_email' => 'ama@example.com',
            'password' => 'a-safe-password-123',
            'is_active' => true,
        ]);
        $verifier = \Mockery::mock(GoogleIdentityTokenVerifier::class);
        $verifier->shouldReceive('verify')->once()->andReturn([
            'sub' => 'google-sub-789',
            'email' => 'ama@example.com',
            'name' => 'Ama Mensah',
            'email_is_trusted' => false,
        ]);
        $this->app->instance(GoogleIdentityTokenVerifier::class, $verifier);

        $response = $this->postJson('/api/store/v1/customer/google', [
            'credential' => 'valid-google-credential',
        ])->assertCreated();

        $this->assertNotSame($existing->id, $response->json('data.customer.id'));
        $this->assertNull($existing->fresh()->google_id);
        $this->assertNull(Customer::query()->where('google_id', 'google-sub-789')->firstOrFail()->account_email);
    }

    public function test_public_google_sign_in_config_returns_enabled_managed_client_id(): void
    {
        ProviderIntegration::create([
            'code' => 'google-primary',
            'name' => 'Google customer sign-in',
            'category' => 'auth',
            'driver' => 'google',
            'credentials' => [
                'client_id' => '527091857861-4c155furmer9bil0h62l5os79qb055hu.apps.googleusercontent.com',
            ],
            'is_enabled' => true,
            'is_default' => true,
            'connection_status' => 'not_tested',
        ]);

        $this->getJson('/api/store/v1/auth/google/config')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.client_id', '527091857861-4c155furmer9bil0h62l5os79qb055hu.apps.googleusercontent.com');
    }

    public function test_google_sign_in_rejects_an_unverified_credential(): void
    {
        $verifier = \Mockery::mock(GoogleIdentityTokenVerifier::class);
        $verifier->shouldReceive('verify')->once()->andReturnNull();
        $this->app->instance(GoogleIdentityTokenVerifier::class, $verifier);

        $this->postJson('/api/store/v1/customer/google', [
            'credential' => 'invalid-google-credential',
        ])->assertUnprocessable()->assertJsonValidationErrors('credential');

        $this->assertDatabaseCount('customers', 0);
    }
}
