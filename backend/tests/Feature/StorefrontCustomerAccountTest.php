<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use App\Services\GoogleIdentityTokenVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StorefrontCustomerAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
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
