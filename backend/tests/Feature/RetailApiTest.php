<?php

namespace Tests\Feature;

use App\Jobs\DeliverChannelWebhook;
use App\Jobs\SendCustomerNotification;
use App\Mail\CustomerNotificationMail;
use App\Models\AccountingPostingEvent;
use App\Models\ApiClient;
use App\Models\ApplicationModule;
use App\Models\ChannelWebhookDelivery;
use App\Models\Customer;
use App\Models\EmployeeProfile;
use App\Models\InventoryMovement;
use App\Models\LeaveRequest;
use App\Models\LocationStock;
use App\Models\NotificationTemplate;
use App\Models\OfflineStockConflict;
use App\Models\OutboundNotification;
use App\Models\PaymentTransaction;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ProviderIntegration;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SalesChannel;
use App\Models\ShiftAssignment;
use App\Models\StockReservation;
use App\Models\StoreLocation;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\User;
use App\Services\ChannelWebhookUrlPolicy;
use App\Services\CurrencyService;
use App\Services\CustomerNotificationService;
use App\Services\HubtelSmsService;
use App\Services\InventoryStockService;
use App\Services\SmtpEmailService;
use Database\Seeders\GhanaStandardTaxRatesSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class RetailApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.marketplace.key' => 'marketplace-test-key']);
        $this->seed(RbacSeeder::class);
    }

    public function test_dashboard_and_checkout_require_staff_authentication(): void
    {
        $this->get('/api/dashboard')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
        $this->post('/api/sales', [])->assertUnauthorized();

        $staff = User::factory()->create(['email' => 'manager@retailpro.test']);
        $response = $this->postJson('/api/auth/login', [
            'email' => $staff->email,
            'password' => 'password',
        ])->assertOk()->assertJsonStructure(['data' => ['token', 'user' => ['id', 'name', 'email']]]);

        $this->assertContains('dashboard.overview.view', $response->json('data.user.permissions'));

        $this->withToken($response->json('data.token'))
            ->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('data.transactionsToday', 0);
    }

    public function test_authenticated_staff_can_update_their_own_profile_and_password(): void
    {
        $user = User::factory()->create([
            'name' => 'Old Name',
            'phone' => null,
            'password' => 'current-password-2026',
        ]);
        $token = $user->createToken('profile-test')->plainTextToken;

        $this->withToken($token)
            ->patchJson('/api/auth/profile', [
                'name' => 'Updated Name',
                'phone' => '+233200000000',
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Updated Name')
            ->assertJsonPath('data.phone', '+233200000000')
            ->assertJsonPath('data.email', $user->email);

        $this->withToken($token)
            ->putJson('/api/auth/password', [
                'current_password' => 'current-password-2026',
                'password' => 'new-secure-password-2026',
                'password_confirmation' => 'new-secure-password-2026',
            ])
            ->assertOk()
            ->assertJsonPath('data.message', 'Your password has been changed.');

        $this->assertTrue(Hash::check('new-secure-password-2026', $user->refresh()->password));
    }

    public function test_staff_profile_and_password_updates_validate_input_and_require_authentication(): void
    {
        $this->patchJson('/api/auth/profile', ['name' => 'Unauthenticated'])
            ->assertUnauthorized();
        $this->putJson('/api/auth/password', [])
            ->assertUnauthorized();

        $user = User::factory()->create(['password' => 'current-password-2026']);
        $token = $user->createToken('profile-validation-test')->plainTextToken;

        $this->withToken($token)
            ->patchJson('/api/auth/profile', ['name' => ''])
            ->assertUnprocessable();
        $this->withToken($token)
            ->putJson('/api/auth/password', [
                'current_password' => 'wrong-password',
                'password' => 'new-secure-password-2026',
                'password_confirmation' => 'new-secure-password-2026',
            ])
            ->assertUnprocessable();
    }

    public function test_staff_password_reset_uses_configured_smtp_and_revokes_existing_tokens(): void
    {
        config(['retailpro.frontend_url' => 'https://dashboard.example.test']);
        Mail::fake();
        $user = User::factory()->create([
            'email' => 'reset-me@example.test',
            'password' => 'old-password',
            'is_active' => true,
        ]);
        $user->createToken('existing-session');
        ProviderIntegration::create([
            'code' => 'password-reset-smtp',
            'name' => 'Password reset SMTP',
            'category' => 'email',
            'driver' => 'smtp',
            'credentials' => [
                'host' => 'smtp.example.test',
                'port' => '587',
                'username' => 'retailpro',
                'password' => 'smtp-test-secret',
                'encryption' => 'tls',
                'from_address' => 'accounts@example.test',
                'from_name' => 'RetailPro Accounts',
            ],
            'is_enabled' => true,
            'is_default' => true,
        ]);

        $this->postJson('/api/auth/forgot-password', [
            'email' => $user->email,
        ])->assertOk()
            ->assertJsonPath('data.message', 'If an active staff account exists for that email, a password reset link has been sent.');

        $resetPayload = null;
        Mail::assertSent(CustomerNotificationMail::class, function (CustomerNotificationMail $mail) use (&$resetPayload, $user): bool {
            preg_match('/reset-password\?reset=([A-Za-z0-9_-]+)/', $mail->messageBody, $matches);
            $resetPayload = $matches[1] ?? null;

            return $mail->hasTo($user->email) && is_string($resetPayload);
        });
        $this->assertNotNull($resetPayload);
        $decoded = json_decode(base64_decode(strtr($resetPayload, '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($user->email, $decoded['email']);

        $this->postJson('/api/auth/reset-password', [
            'email' => $decoded['email'],
            'token' => $decoded['token'],
            'password' => 'new-secure-password-2026',
            'password_confirmation' => 'new-secure-password-2026',
        ])->assertOk()
            ->assertJsonPath('data.message', 'Your password has been reset. You can now sign in.');

        $this->assertTrue(Hash::check('new-secure-password-2026', $user->refresh()->password));
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'old-password',
        ])->assertUnprocessable();
        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'new-secure-password-2026',
        ])->assertOk();
    }

    public function test_password_reset_request_does_not_disclose_unknown_staff_emails(): void
    {
        $this->postJson('/api/auth/forgot-password', [
            'email' => 'unknown@example.test',
        ])->assertOk()
            ->assertJsonPath('data.message', 'If an active staff account exists for that email, a password reset link has been sent.');

        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_integration_api_scopes_catalog_orders_and_stock_reservations_idempotently(): void
    {
        $product = $this->product(10, '10.00');
        $location = StoreLocation::create([
            'code' => 'web-'.fake()->unique()->numerify('###'),
            'name' => 'Web fulfilment',
            'location_type' => 'shop',
            'currency' => 'GHS',
            'is_primary' => false,
            'is_active' => true,
        ]);
        LocationStock::create([
            'store_location_id' => $location->id,
            'product_id' => $product->id,
            'stock' => '10.000',
            'reserved_stock' => '0.000',
            'reorder_level' => '1.000',
        ]);
        $channel = SalesChannel::create([
            'code' => 'web-'.fake()->unique()->numerify('###'),
            'name' => 'Online storefront',
            'channel_type' => 'storefront',
            'store_location_id' => $location->id,
            'currency' => 'GHS',
            'stock_allocation_rule' => 'single_location',
            'safety_stock' => '1.000',
            'is_sandbox' => true,
            'is_active' => true,
        ]);
        $channel->products()->attach($product->id, ['is_published' => true, 'published_at' => now()]);
        $secret = 'integration-secret';
        ApiClient::create([
            'name' => 'Storefront test client',
            'key_id' => 'test-'.fake()->unique()->lexify('????????'),
            'secret_hash' => Hash::make($secret),
            'scopes' => ['catalog:read', 'availability:read', 'orders:read', 'orders:write', 'customers:write'],
            'sales_channel_id' => $channel->id,
            'is_active' => true,
            'rate_limit_per_minute' => 60,
        ]);
        $client = ApiClient::where('sales_channel_id', $channel->id)->firstOrFail();
        $headers = [
            'X-API-Key-Id' => $client->key_id,
            'X-API-Key-Secret' => $secret,
        ];
        $payload = [
            'external_order_id' => 'WEB-1001',
            'customer' => [
                'external_id' => 'store-customer-1',
                'name' => 'Web Customer',
                'email' => 'web-customer@example.test',
            ],
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 2,
                'unit_price' => '10.00',
            ]],
            'expected_total' => '20.00',
        ];

        $this->getJson('/api/integration/v1/products', $headers)
            ->assertOk()
            ->assertJsonPath('data.data.0.sku', $product->sku);
        $this->getJson('/api/integration/v1/availability?skus[]='.$product->sku, $headers)
            ->assertOk()
            ->assertJsonPath('data.0.available', '9.000');

        $order = $this->postJson('/api/integration/v1/orders', $payload, $headers)
            ->assertCreated()
            ->assertJsonPath('data.external_order_id', 'WEB-1001')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonMissingPath('data.items.0.unit_cost')
            ->json('data');
        $this->assertSame('10.000', LocationStock::where('store_location_id', $location->id)->where('product_id', $product->id)->firstOrFail()->stock);
        $this->assertSame('2.000', LocationStock::where('store_location_id', $location->id)->where('product_id', $product->id)->firstOrFail()->reserved_stock);
        $this->assertDatabaseHas('stock_reservations', [
            'reference_type' => Sale::class,
            'reference_id' => $order['id'],
            'status' => 'reserved',
        ]);

        $this->postJson('/api/integration/v1/orders', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('data.id', $order['id']);
        $this->postJson('/api/integration/v1/orders', array_replace_recursive($payload, ['items' => [['quantity' => 3]]]), $headers)
            ->assertStatus(409)
            ->assertJsonPath('code', 'external_order_conflict');
        $this->postJson('/api/integration/v1/orders/WEB-1001/cancel', [], $headers)
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertSame('10.000', LocationStock::where('store_location_id', $location->id)->where('product_id', $product->id)->firstOrFail()->stock);
        $this->assertSame('0.000', LocationStock::where('store_location_id', $location->id)->where('product_id', $product->id)->firstOrFail()->reserved_stock);
        $this->assertSame('released', StockReservation::where('reference_id', $order['id'])->firstOrFail()->status);
    }

    public function test_channel_order_dispatch_deducts_reserved_stock_and_records_tracking(): void
    {
        $product = $this->product(10, '10.00');
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'VAR-'.fake()->unique()->numerify('######'),
            'price' => '6.00',
            'cost_price' => '3.00',
            'stock' => '3.000',
            'reorder_level' => '1.000',
            'is_active' => true,
        ]);
        $location = StoreLocation::create([
            'code' => 'ship-'.fake()->unique()->numerify('###'),
            'name' => 'Online dispatch',
            'location_type' => 'warehouse',
            'currency' => 'GHS',
            'is_primary' => false,
            'is_active' => true,
        ]);
        LocationStock::create([
            'store_location_id' => $location->id,
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'stock' => '3.000',
            'reserved_stock' => '0.000',
            'reorder_level' => '1.000',
        ]);
        $channel = SalesChannel::create([
            'code' => 'ship-'.fake()->unique()->numerify('###'),
            'name' => 'Dispatch storefront',
            'channel_type' => 'storefront',
            'store_location_id' => $location->id,
            'currency' => 'GHS',
            'stock_allocation_rule' => 'single_location',
            'safety_stock' => '0.000',
            'is_sandbox' => true,
            'is_active' => true,
        ]);
        $channel->products()->attach($product->id, ['is_published' => true, 'published_at' => now()]);
        $client = ApiClient::create([
            'name' => 'Dispatch test client',
            'key_id' => 'dispatch-'.fake()->unique()->lexify('????????'),
            'secret_hash' => Hash::make('dispatch-secret'),
            'scopes' => ['orders:write'],
            'sales_channel_id' => $channel->id,
            'is_active' => true,
            'rate_limit_per_minute' => 60,
        ]);

        $order = $this->postJson('/api/integration/v1/orders', [
            'external_order_id' => 'SHIP-1001',
            'customer' => ['external_id' => 'dispatch-customer', 'name' => 'Dispatch Customer'],
            'items' => [[
                'product_id' => $product->id,
                'product_variant_id' => $variant->id,
                'quantity' => 2,
            ]],
        ], [
            'X-API-Key-Id' => $client->key_id,
            'X-API-Key-Secret' => 'dispatch-secret',
        ])->assertCreated()->json('data');

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/sales/'.$order['id'].'/delivery', ['delivery_status' => 'packed'])
            ->assertOk()
            ->assertJsonPath('data.delivery_status', 'packed');
        $this->patchJson('/api/sales/'.$order['id'].'/delivery', [
            'delivery_status' => 'out_for_delivery',
            'carrier_name' => 'Local Courier',
            'carrier_tracking_number' => 'TRACK-1001',
        ])->assertOk()
            ->assertJsonPath('data.carrier_tracking_number', 'TRACK-1001');

        $variantBalance = LocationStock::where('store_location_id', $location->id)
            ->where('product_id', $product->id)
            ->where('product_variant_id', $variant->id)
            ->firstOrFail();
        $this->assertSame('1.000', $variantBalance->stock);
        $this->assertSame('0.000', $variantBalance->reserved_stock);
        $this->assertSame('1.000', $variant->refresh()->stock);
        $this->assertSame('shipped', StockReservation::where('reference_id', $order['id'])->firstOrFail()->status);
        $this->assertDatabaseHas('inventory_movements', [
            'store_location_id' => $location->id,
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'type' => 'website_sale',
            'quantity_change' => '-2.000',
        ]);
    }

    public function test_channel_webhook_subscription_signs_delivery_and_rejects_private_targets(): void
    {
        $product = $this->product(5, '4.00');
        $location = StoreLocation::create([
            'code' => 'hook-'.fake()->unique()->numerify('###'),
            'name' => 'Webhook shop',
            'location_type' => 'shop',
            'currency' => 'GHS',
            'is_primary' => false,
            'is_active' => true,
        ]);
        LocationStock::create([
            'store_location_id' => $location->id,
            'product_id' => $product->id,
            'stock' => '5.000',
            'reserved_stock' => '0.000',
            'reorder_level' => '1.000',
        ]);
        $channel = SalesChannel::create([
            'code' => 'hook-'.fake()->unique()->numerify('###'),
            'name' => 'Webhook storefront',
            'channel_type' => 'storefront',
            'store_location_id' => $location->id,
            'currency' => 'GHS',
            'stock_allocation_rule' => 'single_location',
            'safety_stock' => '0.000',
            'is_sandbox' => true,
            'is_active' => true,
        ]);
        $channel->products()->attach($product->id, ['is_published' => true, 'published_at' => now()]);
        $client = ApiClient::create([
            'name' => 'Webhook test client',
            'key_id' => 'hook-'.fake()->unique()->lexify('????????'),
            'secret_hash' => Hash::make('hook-secret'),
            'scopes' => ['webhooks:manage'],
            'sales_channel_id' => $channel->id,
            'is_active' => true,
            'rate_limit_per_minute' => 60,
        ]);
        $headers = [
            'X-API-Key-Id' => $client->key_id,
            'X-API-Key-Secret' => 'hook-secret',
        ];

        $this->postJson('/api/integration/v1/webhooks/subscriptions', [
            'url' => 'http://127.0.0.1/private-hook',
            'event_types' => ['availability.changed'],
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('url');

        $subscriptionResponse = $this->postJson('/api/integration/v1/webhooks/subscriptions', [
            'url' => 'https://8.8.8.8/kbms-hook',
            'event_types' => ['availability.changed'],
        ], $headers)->assertCreated();
        $subscriptionId = $subscriptionResponse->json('data.subscription.id');
        $secret = $subscriptionResponse->json('data.secret');
        $this->assertNotEmpty($secret);
        $this->getJson('/api/integration/v1/webhooks/subscriptions', $headers)
            ->assertOk()
            ->assertJsonMissingPath('data.0.secret');
        app(InventoryStockService::class)->reserve($product, $location->id, 1000);
        $availabilityDelivery = ChannelWebhookDelivery::query()
            ->where('channel_webhook_subscription_id', $subscriptionId)
            ->where('event', 'availability.changed')
            ->firstOrFail();
        $this->assertSame('4.000', $availabilityDelivery->payload['data']['available']);

        $payload = [
            'event_id' => 'e82ad2ca-2f25-4b14-a1d4-8e9a1f89caa2',
            'event' => 'availability.changed',
            'occurred_at' => now()->toISOString(),
            'data' => ['product_id' => 10, 'available' => '3.000'],
        ];
        $delivery = ChannelWebhookDelivery::create([
            'channel_webhook_subscription_id' => $subscriptionId,
            'event_id' => $payload['event_id'],
            'event' => $payload['event'],
            'payload' => $payload,
            'status' => 'pending',
            'next_attempt_at' => now(),
        ]);
        Http::fake(['https://8.8.8.8/kbms-hook' => Http::response(['accepted' => true], 200)]);
        (new DeliverChannelWebhook($delivery->id))->handle(app(ChannelWebhookUrlPolicy::class));

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        Http::assertSent(fn ($request) => $request->url() === 'https://8.8.8.8/kbms-hook'
            && $request->header('X-KBMS-Signature') === ['sha256='.hash_hmac('sha256', $body, $secret)]
            && $request->body() === $body);
        $this->assertSame('delivered', $delivery->fresh()->status);
    }

    public function test_employee_profiles_departments_and_self_service_attendance_are_managed_safely(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($admin, 'sanctum');

        $department = $this->postJson('/api/departments', [
            'name' => 'Front of House',
            'code' => 'front-of-house',
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Front of House')
            ->json('data');
        $childDepartment = $this->postJson('/api/departments', [
            'name' => 'Checkout',
            'parent_id' => $department['id'],
        ])->assertCreated()->json('data');
        $this->patchJson('/api/departments/'.$department['id'], [
            'parent_id' => $childDepartment['id'],
        ])->assertUnprocessable();

        $profile = $this->postJson('/api/employees', [
            'user_id' => $cashier->id,
            'employee_number' => 'EMP-1001',
            'job_title' => 'Sales associate',
            'department_id' => $department['id'],
            'hire_date' => '2026-01-15',
            'base_salary' => '2500.00',
        ])->assertCreated()
            ->assertJsonPath('data.employment_type', 'full_time')
            ->assertJsonPath('data.salary_currency', 'GHS')
            ->assertJsonPath('data.user.id', $cashier->id)
            ->json('data');
        $this->getJson('/api/employees?department_id='.$department['id'])
            ->assertOk()
            ->assertJsonPath('data.data.0.employee_profile.id', $profile['id']);

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/attendance/clock-in', ['latitude' => 91])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('latitude');

        $this->postJson('/api/attendance/clock-in', [])
            ->assertCreated()
            ->assertJsonPath('data.status', 'open');
        $this->postJson('/api/attendance/clock-in', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('attendance');

        $this->travel(90)->minutes();
        $clockOut = $this->postJson('/api/attendance/clock-out', ['break_minutes' => 15])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');
        $this->assertGreaterThanOrEqual(75, (float) $clockOut->json('data.worked_minutes'));
        $this->assertLessThan(75.1, (float) $clockOut->json('data.worked_minutes'));

        $this->getJson('/api/attendance?user_id='.$admin->id)
            ->assertOk()
            ->assertJsonPath('data.data.0.user_id', $cashier->id);
    }

    public function test_manager_can_schedule_staff_without_overlapping_shifts_and_staff_only_see_their_schedule(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $otherCashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($manager, 'sanctum');

        $overnightShift = $this->postJson('/api/shifts', [
            'name' => 'Overnight',
            'starts_at' => '22:00',
            'ends_at' => '06:00',
            'break_minutes' => 30,
        ])->assertCreated()
            ->assertJsonPath('data.crosses_midnight', true)
            ->json('data');
        $morningShift = $this->postJson('/api/shifts', [
            'name' => 'Morning',
            'starts_at' => '05:30',
            'ends_at' => '12:00',
        ])->assertCreated()->json('data');

        $assignmentDate = today()->addDays(1)->toDateString();
        $assignment = $this->postJson('/api/shift-assignments', [
            'user_id' => $cashier->id,
            'shift_id' => $overnightShift['id'],
            'date' => $assignmentDate,
        ])->assertCreated()
            ->assertJsonPath('data.status', 'scheduled')
            ->json('data');
        $this->postJson('/api/shift-assignments', [
            'user_id' => $cashier->id,
            'shift_id' => $morningShift['id'],
            'date' => today()->addDays(2)->toDateString(),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('shift_id');
        $this->postJson('/api/shift-assignments', [
            'user_id' => $otherCashier->id,
            'shift_id' => $morningShift['id'],
            'date' => today()->addDays(2)->toDateString(),
        ])->assertCreated();
        $todayAssignment = $this->postJson('/api/shift-assignments', [
            'user_id' => $otherCashier->id,
            'shift_id' => $morningShift['id'],
            'date' => today()->toDateString(),
        ])->assertCreated()->json('data');

        $this->actingAs($otherCashier, 'sanctum')
            ->postJson('/api/attendance/clock-in', ['shift_assignment_id' => $todayAssignment['id']])
            ->assertCreated()
            ->assertJsonPath('data.shift_assignment_id', $todayAssignment['id']);
        $this->travel(60)->minutes();
        $this->postJson('/api/attendance/clock-out', [])
            ->assertOk();
        $this->assertSame('completed', ShiftAssignment::findOrFail($todayAssignment['id'])->status);

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/shift-assignments')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $assignment['id']);
    }

    public function test_staff_can_request_leave_and_only_another_authorized_manager_can_review_it(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($manager, 'sanctum');
        $leaveType = $this->postJson('/api/leave-types', [
            'name' => 'Annual leave',
            'code' => 'annual',
            'is_paid' => true,
            'annual_days' => 20,
        ])->assertCreated()->json('data');

        $startsAt = today()->addDays(10)->toDateString();
        $endsAt = today()->addDays(12)->toDateString();
        $this->actingAs($cashier, 'sanctum');
        $leaveRequest = $this->postJson('/api/leave-requests', [
            'leave_type_id' => $leaveType['id'],
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'reason' => 'Family trip',
        ])->assertCreated()
            ->assertJsonPath('data.days', '3.00')
            ->assertJsonPath('data.status', 'pending')
            ->json('data');

        $this->postJson('/api/leave-requests', [
            'leave_type_id' => $leaveType['id'],
            'starts_at' => today()->addDays(11)->toDateString(),
            'ends_at' => today()->addDays(13)->toDateString(),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('starts_at');

        $this->getJson('/api/leave-requests?user_id='.$manager->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.user_id', $cashier->id);

        $this->postJson('/api/leave-requests/'.$leaveRequest['id'].'/review', ['decision' => 'approved'])
            ->assertForbidden();

        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/leave-requests', [
                'leave_type_id' => $leaveType['id'],
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ])->assertCreated()
            ->assertJsonPath('data.status', 'pending');
        $managerRequest = LeaveRequest::where('user_id', $manager->id)->firstOrFail();
        $this->postJson('/api/leave-requests/'.$managerRequest->id.'/review', ['decision' => 'approved'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('leave_request');

        $this->postJson('/api/leave-requests/'.$leaveRequest['id'].'/review', ['decision' => 'approved'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.approved_by', $manager->id);
    }

    public function test_gra_evat_submission_creates_an_immutable_draft_and_is_safely_blocked_without_gra_credentials(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager, 'sanctum');
        $product = $this->product(stock: 5, price: '10.00');
        $tax = TaxRate::create([
            'name' => 'VAT',
            'code' => 'VAT',
            'rate' => 12,
            'is_active' => true,
        ]);
        $product->taxRates()->attach($tax);

        $sale = $this->postJson('/api/sales', [
            'customer_name' => 'Tax customer',
            'customer_phone' => '233201234567',
            'payment_method' => 'mobile_money',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertCreated()->json('data');

        $draft = $this->postJson("/api/sales/{$sale['id']}/tax-submissions", [
            'document_type' => 'invoice',
        ])->assertCreated()
            ->assertJsonPath('data.provider', 'gra_evat')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.payload.sale_number', $sale['sale_number'])
            ->assertJsonPath('data.payload.items.0.tax_breakdown.0.code', 'VAT')
            ->json('data');

        $this->postJson("/api/sales/{$sale['id']}/tax-submissions", [
            'document_type' => 'invoice',
        ])->assertCreated()
            ->assertJsonPath('data.id', $draft['id']);

        $this->postJson("/api/tax-submissions/{$draft['id']}/submit")
            ->assertAccepted()
            ->assertJsonPath('data.status', 'blocked')
            ->assertJsonPath('data.submitted_at', null)
            ->assertJsonPath('data.document_number', null);

        $this->getJson('/api/tax-submissions?provider=gra_evat')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');
    }

    public function test_sale_applies_attached_tax_and_split_payments_atomically(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $product = $this->product(stock: 5, price: '10.00');
        $tax = TaxRate::create([
            'name' => 'Test levy',
            'code' => 'TEST-LEVY',
            'rate' => 10,
            'is_active' => true,
        ]);
        $product->taxRates()->attach($tax);
        $customer = Customer::create(['name' => 'Test customer']);

        $this->postJson('/api/sales', [
            'customer_id' => $customer->id,
            'payments' => [
                ['method' => 'cash', 'amount' => 11],
                ['method' => 'mobile_money', 'amount' => 11],
            ],
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertCreated()
            ->assertJsonPath('data.payment_method', 'split')
            ->assertJsonPath('data.subtotal', '20.00')
            ->assertJsonPath('data.tax_total', '2.00')
            ->assertJsonPath('data.total', '22.00')
            ->assertJsonPath('data.items.0.tax_breakdown.0.amount', '2.00')
            ->assertJsonCount(2, 'data.payments');

        $this->assertSame('3.000', $product->refresh()->stock);
        $this->assertSame(1, InventoryMovement::where('type', 'sale')->count());
    }

    public function test_sales_list_supports_search_source_status_and_delivery_filters(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $product = $this->product(stock: 5, price: '10.00');
        $websiteSale = $this->postJson('/api/sales', [
            'payment_method' => 'cash',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated()->json('data');
        Sale::whereKey($websiteSale['id'])->update([
            'source' => 'marketplace',
            'external_order_id' => 'WEB-ORDER-314',
            'delivery_status' => 'pending',
        ]);
        $this->postJson('/api/sales', [
            'payment_method' => 'cash',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->getJson('/api/sales?source=marketplace&status=paid&delivery_status=pending&q=WEB-ORDER-314')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $websiteSale['id'])
            ->assertJsonPath('data.data.0.external_order_id', 'WEB-ORDER-314');
    }

    public function test_delivery_rider_list_is_limited_to_active_rider_accounts(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $activeRider = User::factory()->create(['role' => 'rider', 'is_active' => true]);
        User::factory()->create(['role' => 'rider', 'is_active' => false]);

        $this->getJson('/api/delivery/riders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $activeRider->id)
            ->assertJsonPath('data.0.name', $activeRider->name)
            ->assertJsonMissingPath('data.0.email');
    }

    public function test_riders_can_only_view_and_update_shipments_assigned_to_them(): void
    {
        $riderRole = Role::where('slug', 'rider')->firstOrFail();
        $rider = User::factory()->create(['role' => 'rider']);
        $rider->roles()->sync([$riderRole->id]);
        $otherRider = User::factory()->create(['role' => 'rider']);
        $otherRider->roles()->sync([$riderRole->id]);

        $assignedShipment = Sale::create([
            'sale_number' => 'SL-RIDER-OWN',
            'subtotal' => '10.00',
            'tax_total' => '0.00',
            'total' => '10.00',
            'currency' => 'GHS',
            'payment_method' => 'online',
            'amount_paid' => '10.00',
            'balance_due' => '0.00',
            'status' => 'paid',
            'source' => 'marketplace',
            'delivery_status' => 'packed',
            'rider_id' => $rider->id,
        ]);
        $otherShipment = Sale::create([
            'sale_number' => 'SL-RIDER-OTHER',
            'subtotal' => '20.00',
            'tax_total' => '0.00',
            'total' => '20.00',
            'currency' => 'GHS',
            'payment_method' => 'online',
            'amount_paid' => '20.00',
            'balance_due' => '0.00',
            'status' => 'paid',
            'source' => 'marketplace',
            'delivery_status' => 'packed',
            'rider_id' => $otherRider->id,
        ]);

        $this->actingAs($rider, 'sanctum')
            ->getJson('/api/delivery/shipments')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $assignedShipment->id);

        $this->getJson('/api/dashboard')->assertForbidden();

        $this->patchJson("/api/sales/{$assignedShipment->id}/delivery", [
            'delivery_status' => 'out_for_delivery',
            'carrier_name' => 'Local Courier',
            'carrier_tracking_number' => 'RIDER-1001',
        ])->assertOk()->assertJsonPath('data.delivery_status', 'out_for_delivery');

        $this->patchJson("/api/sales/{$otherShipment->id}/delivery", [
            'delivery_status' => 'out_for_delivery',
            'carrier_name' => 'Local Courier',
            'carrier_tracking_number' => 'RIDER-1002',
        ])->assertForbidden();
    }

    public function test_admin_can_configure_compound_tax_rates_and_order(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');

        $taxRate = $this->postJson('/api/tax-rates', [
            'name' => 'Compound levy',
            'code' => 'COMPOUND-LEVY',
            'rate' => '2.500',
            'is_compound' => true,
            'position' => 3,
        ])->assertCreated()
            ->assertJsonPath('data.is_compound', true)
            ->assertJsonPath('data.position', 3)
            ->json('data');

        $this->patchJson("/api/tax-rates/{$taxRate['id']}", [
            'is_compound' => false,
            'position' => 8,
        ])->assertOk()
            ->assertJsonPath('data.is_compound', false)
            ->assertJsonPath('data.position', 8);
    }

    public function test_ghana_standard_tax_rates_are_seeded_and_remain_editable_after_reseeding(): void
    {
        $this->seed(GhanaStandardTaxRatesSeeder::class);

        $this->assertDatabaseCount('tax_rates', 3);
        $this->assertDatabaseHas('tax_rates', [
            'code' => 'NHIL',
            'name' => 'NHIL',
            'rate' => '2.500',
            'is_compound' => false,
            'position' => 1,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('tax_rates', [
            'code' => 'GETFUND',
            'name' => 'GETFund Levy',
            'rate' => '2.500',
            'is_compound' => false,
            'position' => 2,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('tax_rates', [
            'code' => 'VAT',
            'name' => 'VAT',
            'rate' => '15.000',
            'is_compound' => false,
            'position' => 3,
            'is_active' => true,
        ]);

        TaxRate::where('code', 'VAT')->update(['rate' => 12, 'is_active' => false]);
        $this->seed(GhanaStandardTaxRatesSeeder::class);

        $this->assertDatabaseCount('tax_rates', 3);
        $this->assertDatabaseHas('tax_rates', [
            'code' => 'VAT',
            'rate' => '12.000',
            'is_active' => false,
        ]);
    }

    public function test_ghana_standard_tax_rates_apply_independently_to_the_same_base(): void
    {
        $this->seed(GhanaStandardTaxRatesSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');

        $product = $this->product(stock: 5, price: '10.00');
        $product->taxRates()->attach(TaxRate::orderBy('position')->pluck('id'));

        $this->postJson('/api/sales', [
            'payments' => [['method' => 'cash', 'amount' => '12.00']],
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated()
            ->assertJsonPath('data.subtotal', '10.00')
            ->assertJsonPath('data.tax_total', '2.00')
            ->assertJsonPath('data.total', '12.00')
            ->assertJsonPath('data.items.0.tax_breakdown.0.amount', '0.25')
            ->assertJsonPath('data.items.0.tax_breakdown.1.amount', '0.25')
            ->assertJsonPath('data.items.0.tax_breakdown.2.amount', '1.50');
    }

    public function test_offline_sale_sync_is_idempotent_and_rejects_reuse_with_different_details(): void
    {
        $cashier = User::factory()->create(['role' => 'manager']);
        $this->actingAs($cashier, 'sanctum');
        $product = $this->product(stock: 5, price: '10.00');
        $clientOrderId = (string) Str::uuid();
        $payload = [
            'client_order_id' => $clientOrderId,
            'customer_name' => 'Offline customer',
            'payments' => [['method' => 'cash', 'amount' => '10.00']],
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ];

        $firstSale = $this->postJson('/api/sync/offline-sales', $payload)
            ->assertCreated()
            ->assertJsonPath('data.source', 'offline_pos')
            ->assertJsonPath('data.client_order_id', $clientOrderId)
            ->assertJsonPath('meta.idempotent_replay', false)
            ->json('data');

        $this->postJson('/api/sync/offline-sales', [
            'items' => [['quantity' => 1, 'product_id' => $product->id]],
            'payments' => [['amount' => '10.00', 'method' => 'cash']],
            'customer_name' => 'Offline customer',
            'client_order_id' => $clientOrderId,
        ])->assertOk()
            ->assertJsonPath('data.id', $firstSale['id'])
            ->assertJsonPath('meta.idempotent_replay', true);

        $this->assertSame('4.000', $product->refresh()->stock);
        $this->assertSame(1, Sale::where('client_order_id', $clientOrderId)->count());
        $this->assertSame(1, InventoryMovement::where('type', 'sale')->count());

        $anotherCashier = User::factory()->create(['role' => 'manager']);
        $this->actingAs($anotherCashier, 'sanctum')
            ->postJson('/api/sync/offline-sales', $payload)
            ->assertConflict()
            ->assertJsonMissingPath('data');

        $this->actingAs($cashier, 'sanctum');
        $this->postJson('/api/sync/offline-sales', [
            ...$payload,
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => '20.00']],
        ])->assertConflict()
            ->assertJsonPath('message', 'This client order ID was already used with different order details.');

        $this->assertSame('4.000', $product->refresh()->stock);
        $this->assertSame(1, Sale::where('client_order_id', $clientOrderId)->count());
    }

    public function test_offline_sale_uses_its_catalog_snapshot_and_posts_once_with_a_stock_conflict(): void
    {
        $cashier = User::factory()->create(['role' => 'manager']);
        $this->actingAs($cashier, 'sanctum');
        $location = StoreLocation::where('is_primary', true)->firstOrFail();
        $product = $this->product(stock: 1, price: '10.00');
        $tax = TaxRate::create([
            'name' => 'Snapshot levy',
            'code' => 'SNAPSHOT-LEVY',
            'rate' => 10,
            'is_active' => true,
        ]);
        $product->taxRates()->attach($tax);

        $snapshotId = $this->getJson('/api/pos/bootstrap?store_location_id='.$location->id)
            ->assertOk()
            ->assertJsonPath('data.products.0.unit_price', '10.00')
            ->json('data.catalog_snapshot_id');

        $product->update(['price' => '12.00']);
        $tax->update(['rate' => 20]);
        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'store_location_id' => $location->id,
            'quantity_change' => '-1.000',
            'type' => 'damage',
            'note' => 'Stock sold through another channel while the POS was offline.',
        ])->assertCreated();

        $payload = [
            'client_order_id' => (string) Str::uuid(),
            'catalog_snapshot_id' => $snapshotId,
            'client_completed_at' => now()->subMinutes(5)->toIso8601String(),
            'payments' => [['method' => 'cash', 'amount' => '11.00']],
            'items' => [['product_id' => $product->id, 'quantity' => '1.000']],
        ];
        $sale = $this->postJson('/api/sync/offline-sales', $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.subtotal', '10.00')
            ->assertJsonPath('data.tax_total', '1.00')
            ->assertJsonPath('data.total', '11.00')
            ->assertJsonPath('data.items.0.unit_price', '10.00')
            ->assertJsonPath('data.has_inventory_conflict', true)
            ->assertJsonPath('meta.inventory_conflicts', 1)
            ->json('data');

        $this->assertSame('-1.000', $product->refresh()->stock);
        $conflict = OfflineStockConflict::where('sale_id', $sale['id'])->firstOrFail();
        $this->assertSame('1.000', $conflict->shortfall);
        $this->assertSame('open', $conflict->status);

        $this->postJson('/api/sync/offline-sales', $payload)
            ->assertOk()
            ->assertJsonPath('data.id', $sale['id'])
            ->assertJsonPath('meta.idempotent_replay', true)
            ->assertJsonPath('meta.inventory_conflicts', 1);
        $this->assertSame(1, Sale::where('client_order_id', $payload['client_order_id'])->count());
        $this->assertSame(1, OfflineStockConflict::where('sale_id', $sale['id'])->count());

        $this->getJson('/api/inventory/offline-conflicts?status=open')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.product_id', $product->id);
        $this->postJson('/api/inventory/offline-conflicts/'.$conflict->id.'/resolve', [
            'resolution_note' => 'Reviewed against the manual till receipt and stock corrected.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'resolved');
    }

    public function test_offline_snapshot_sync_preserves_variant_price_and_location_stock(): void
    {
        $staff = User::factory()->create(['role' => 'manager']);
        $this->actingAs($staff, 'sanctum');
        $location = StoreLocation::where('is_primary', true)->firstOrFail();
        $product = $this->product(stock: 1, price: '8.00');
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'OFFLINE-VAR-'.fake()->unique()->numerify('###'),
            'price' => '5.00',
            'stock' => '0.000',
            'reorder_level' => '0.000',
            'is_active' => true,
        ]);
        $tax = TaxRate::create([
            'name' => 'Offline variant VAT',
            'code' => 'OFFLINE-VAR-VAT',
            'rate' => 10,
            'is_active' => true,
        ]);
        $product->taxRates()->attach($tax);
        $stockService = app(InventoryStockService::class);
        $stockService->add($product, $location->id, 1000, $variant->id);

        $snapshot = $this->getJson('/api/pos/bootstrap?store_location_id='.$location->id)
            ->assertOk()
            ->assertJsonPath('data.products.0.variants.0.sku', $variant->sku)
            ->assertJsonPath('data.products.0.variants.0.unit_price', '5.00')
            ->json('data.catalog_snapshot_id');

        $sale = $this->postJson('/api/sync/offline-sales', [
            'client_order_id' => (string) Str::uuid(),
            'catalog_snapshot_id' => $snapshot,
            'store_location_id' => $location->id,
            'payments' => [['method' => 'cash', 'amount' => '5.50']],
            'items' => [[
                'product_id' => $product->id,
                'product_variant_id' => $variant->id,
                'quantity' => '1.000',
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.items.0.product_variant_id', $variant->id)
            ->assertJsonPath('data.items.0.unit_price', '5.00')
            ->assertJsonPath('data.total', '5.50')
            ->json('data');

        $this->assertSame('0.000', LocationStock::where('store_location_id', $location->id)
            ->where('product_id', $product->id)
            ->where('product_variant_id', $variant->id)
            ->firstOrFail()->stock);
        $this->assertSame('0.000', $variant->refresh()->stock);
        $this->assertSame('1.000', $product->refresh()->stock);
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale['id'],
            'product_variant_id' => $variant->id,
            'unit_price' => '5.00',
        ]);
    }

    public function test_partial_returns_reserve_quantities_restock_and_complete_manual_refunds(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager, 'sanctum');
        $product = $this->product(stock: 5, price: '10.00');
        $tax = TaxRate::create([
            'name' => 'Returnable levy',
            'code' => 'RETURN-LEVY',
            'rate' => 10,
            'is_active' => true,
        ]);
        $product->taxRates()->attach($tax);
        $sale = $this->postJson('/api/sales', [
            'payment_method' => 'cash',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertCreated()->json('data');
        $saleItemId = $sale['items'][0]['id'];
        $this->assertSame('3.000', $product->refresh()->stock);

        $firstReturn = $this->postJson("/api/sales/{$sale['id']}/returns", [
            'reason' => 'customer_changed_mind',
            'refund_method' => 'cash',
            'items' => [[
                'sale_item_id' => $saleItemId,
                'quantity' => 1,
                'restock' => true,
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.total', '11.00')
            ->assertJsonPath('data.status', 'pending')
            ->json('data');
        $this->assertSame('4.000', $product->refresh()->stock);

        $this->getJson("/api/sales/{$sale['id']}")
            ->assertOk()
            ->assertJsonPath('data.returns.0.id', $firstReturn['id'])
            ->assertJsonPath('data.returns.0.items.0.quantity', '1.000')
            ->assertJsonPath('data.returns.0.refunds.0.status', 'pending');

        $this->postJson("/api/sales/{$sale['id']}/returns", [
            'reason' => 'over_return_attempt',
            'refund_method' => 'cash',
            'items' => [[
                'sale_item_id' => $saleItemId,
                'quantity' => 2,
                'restock' => true,
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->assertSame('4.000', $product->refresh()->stock);

        $this->postJson('/api/refunds/'.$firstReturn['refunds'][0]['id'].'/complete', [
            'reference' => 'CASH-REFUND-1',
        ])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->postJson('/api/refunds/'.$firstReturn['refunds'][0]['id'].'/complete')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('refund');
        $this->assertSame('partially_refunded', Sale::findOrFail($sale['id'])->status);
        $this->getJson('/api/reports/sales')
            ->assertOk()
            ->assertJsonPath('data.sales_total', 11)
            ->assertJsonPath('data.tax_total', 1)
            ->assertJsonPath('data.top_products.0.quantity_sold', 1)
            ->assertJsonPath('data.top_products.0.revenue', 10);

        $secondReturn = $this->postJson("/api/sales/{$sale['id']}/returns", [
            'reason' => 'damaged',
            'refund_method' => 'mobile_money',
            'items' => [[
                'sale_item_id' => $saleItemId,
                'quantity' => 1,
                'restock' => false,
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.total', '11.00')
            ->json('data');
        $this->assertSame('4.000', $product->refresh()->stock);

        $this->postJson('/api/refunds/'.$secondReturn['refunds'][0]['id'].'/complete')
            ->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame('refunded', Sale::findOrFail($sale['id'])->status);
        $this->getJson('/api/reports/sales')
            ->assertOk()
            ->assertJsonPath('data.sales_total', 0)
            ->assertJsonPath('data.transactions', 0);
        $this->assertDatabaseCount('refunds', 2);
        $this->assertDatabaseCount('inventory_movements', 2);
    }

    public function test_online_payment_returns_initiate_paystack_refunds_and_reject_cash_refunds(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $product = $this->product(stock: 2);
        $sale = Sale::create([
            'sale_number' => 'SL-ONLINE-RETURN',
            'subtotal' => '10.00',
            'tax_total' => '0.00',
            'total' => '10.00',
            'payment_method' => 'online',
            'amount_paid' => '10.00',
            'balance_due' => '0.00',
            'status' => 'paid',
            'source' => 'marketplace',
        ]);
        $integration = ProviderIntegration::create([
            'code' => 'paystack-refund',
            'name' => 'Paystack',
            'category' => 'payment',
            'driver' => 'paystack',
            'credentials' => ['secret_key' => 'sk_test_refund'],
            'is_test_mode' => true,
            'is_enabled' => true,
        ]);
        $sale->paymentTransactions()->create([
            'transaction_number' => 'PT-REFUND-TEST',
            'provider_integration_id' => $integration->id,
            'provider' => 'paystack',
            'provider_reference' => 'REF-REFUND-TEST',
            'provider_transaction_id' => '987654',
            'type' => 'charge',
            'amount' => '10.00',
            'currency' => 'GHS',
            'status' => 'paid',
            'paid_at' => now(),
        ]);
        $saleItem = $sale->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 1,
            'unit_price' => '10.00',
            'line_total' => '10.00',
            'tax_total' => '0.00',
            'tax_breakdown' => [],
        ]);

        $this->postJson("/api/sales/{$sale->id}/returns", [
            'reason' => 'customer_changed_mind',
            'refund_method' => 'cash',
            'items' => [[
                'sale_item_id' => $saleItem->id,
                'quantity' => 1,
                'restock' => true,
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors('sale');

        Http::fake([
            'https://api.paystack.co/refund' => Http::response([
                'status' => true,
                'message' => 'Refund has been queued',
                'data' => [
                    'id' => 12345,
                    'domain' => 'test',
                    'status' => 'pending',
                ],
            ]),
        ]);
        $saleReturn = $this->postJson("/api/sales/{$sale->id}/returns", [
            'reason' => 'customer_changed_mind',
            'refund_method' => 'card',
            'items' => [[
                'sale_item_id' => $saleItem->id,
                'quantity' => 1,
                'restock' => true,
            ]],
        ])->assertCreated()->json('data');

        $refund = $saleReturn['refunds'][0];
        $this->postJson("/api/refunds/{$refund['id']}/complete")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.reference', 'test/12345');
        $this->assertSame('paid', Sale::findOrFail($sale->id)->status);
        $this->assertSame('3.000', $product->refresh()->stock);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.paystack.co/refund'
            && $request->hasHeader('Authorization', 'Bearer sk_test_refund')
            && $request['transaction'] === '987654'
            && $request['amount'] === '1000');
    }

    public function test_insufficient_stock_and_unbalanced_split_payments_are_rejected_without_side_effects(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $product = $this->product(stock: 2);

        $this->postJson('/api/sales', [
            'payments' => [['method' => 'cash', 'amount' => 20]],
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('payments');

        $this->postJson('/api/sales', [
            'payment_method' => 'cash',
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->assertSame('2.000', $product->refresh()->stock);
    }

    public function test_cashiers_cannot_adjust_inventory(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'cashier']), 'sanctum');
        $product = $this->product();

        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'quantity_change' => 2,
            'type' => 'purchase',
            'note' => 'Test receipt',
        ])->assertForbidden();

        $this->assertSame('10.000', $product->refresh()->stock);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_inventory_adjustments_reject_movement_signs_that_conflict_with_type(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $product = $this->product(stock: 10);

        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'quantity_change' => -2,
            'type' => 'purchase',
            'note' => 'Invalid negative purchase',
        ])->assertUnprocessable()->assertJsonValidationErrors('quantity_change');

        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'quantity_change' => 2,
            'type' => 'damage',
            'note' => 'Invalid positive damage',
        ])->assertUnprocessable()->assertJsonValidationErrors('quantity_change');

        $this->assertSame('10.000', $product->refresh()->stock);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_inventory_transfers_reserve_dispatch_receive_and_record_shortage_discrepancies(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager, 'sanctum');
        $source = StoreLocation::create([
            'code' => 'WH-'.fake()->unique()->numerify('###'),
            'name' => 'Central Warehouse',
            'location_type' => 'warehouse',
        ]);
        $destination = StoreLocation::create([
            'code' => 'SHOP-'.fake()->unique()->numerify('###'),
            'name' => 'Retail Shop',
            'location_type' => 'store',
        ]);
        $product = $this->product(stock: 0);

        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'store_location_id' => $source->id,
            'quantity_change' => '8.000',
            'type' => 'purchase',
            'note' => 'Opening warehouse stock',
        ])->assertCreated();

        $transfer = $this->postJson('/api/inventory/transfers', [
            'from_location_id' => $source->id,
            'to_location_id' => $destination->id,
            'notes' => 'Replenish the shop',
            'items' => [['product_id' => $product->id, 'quantity' => '2.000']],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'requested')
            ->json('data');

        $this->postJson("/api/inventory/transfers/{$transfer['id']}/approve", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
        $this->assertSame('2.000', LocationStock::where('store_location_id', $source->id)->where('product_id', $product->id)->firstOrFail()->reserved_stock);

        $transferItemId = $transfer['items'][0]['id'];
        $this->postJson("/api/inventory/transfers/{$transfer['id']}/dispatch", [
            'items' => [[
                'inventory_transfer_item_id' => $transferItemId,
                'quantity' => '1.500',
            ]],
        ])->assertOk()
            ->assertJsonPath('data.status', 'in_transit');
        $this->assertSame('6.500', LocationStock::where('store_location_id', $source->id)->where('product_id', $product->id)->firstOrFail()->stock);
        $this->assertSame('0.000', LocationStock::where('store_location_id', $source->id)->where('product_id', $product->id)->firstOrFail()->reserved_stock);

        $this->postJson("/api/inventory/transfers/{$transfer['id']}/receive", [
            'items' => [[
                'inventory_transfer_item_id' => $transferItemId,
                'quantity' => '1.000',
                'discrepancy_note' => 'One package was damaged in transit.',
            ]],
            'finalize' => true,
            'discrepancy_notes' => 'Received quantity is lower than dispatched quantity.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'received')
            ->assertJsonPath('data.items.0.received_quantity', '1.000');

        $this->assertSame('1.000', LocationStock::where('store_location_id', $destination->id)->where('product_id', $product->id)->firstOrFail()->stock);
        $this->assertSame('7.500', $product->refresh()->stock);
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->id,
            'store_location_id' => $source->id,
            'type' => 'transfer_out',
            'quantity_change' => '-1.500',
        ]);
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->id,
            'store_location_id' => $destination->id,
            'type' => 'transfer_in',
            'quantity_change' => '1.000',
        ]);
    }

    public function test_inventory_transfers_reserve_and_move_variant_stock_between_locations(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $source = StoreLocation::create([
            'code' => 'WH-'.fake()->unique()->numerify('###'),
            'name' => 'Variant Warehouse',
            'location_type' => 'warehouse',
        ]);
        $destination = StoreLocation::create([
            'code' => 'SHOP-'.fake()->unique()->numerify('###'),
            'name' => 'Variant Shop',
            'location_type' => 'store',
        ]);
        $product = $this->product(stock: 0);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'TRANSFER-VAR-'.fake()->unique()->numerify('###'),
            'price' => '5.00',
            'stock' => '0.000',
            'reorder_level' => '0.000',
            'is_active' => true,
        ]);
        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'store_location_id' => $source->id,
            'quantity_change' => '5.000',
            'type' => 'purchase',
            'note' => 'Variant opening stock',
        ])->assertCreated();

        $transfer = $this->postJson('/api/inventory/transfers', [
            'from_location_id' => $source->id,
            'to_location_id' => $destination->id,
            'items' => [[
                'product_id' => $product->id,
                'product_variant_id' => $variant->id,
                'quantity' => '2.000',
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.items.0.variant.id', $variant->id)
            ->json('data');
        $itemId = $transfer['items'][0]['id'];

        $this->postJson("/api/inventory/transfers/{$transfer['id']}/approve", [])
            ->assertOk();
        $this->assertSame('2.000', LocationStock::where('store_location_id', $source->id)
            ->where('product_id', $product->id)->where('product_variant_id', $variant->id)->value('reserved_stock'));

        $this->postJson("/api/inventory/transfers/{$transfer['id']}/dispatch", [
            'items' => [['inventory_transfer_item_id' => $itemId, 'quantity' => '2.000']],
        ])->assertOk();
        $this->postJson("/api/inventory/transfers/{$transfer['id']}/receive", [
            'items' => [['inventory_transfer_item_id' => $itemId, 'quantity' => '2.000']],
        ])->assertOk()->assertJsonPath('data.items.0.variant.id', $variant->id);

        $this->assertSame('5.000', $variant->fresh()->stock);
        $this->assertSame('0.000', $product->fresh()->stock);
        $this->assertEquals(5.0, (float) LocationStock::where('product_id', $product->id)
            ->where('product_variant_id', $variant->id)->sum('stock'));
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'store_location_id' => $source->id,
            'type' => 'transfer_out',
            'quantity_change' => '-2.000',
        ]);
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'store_location_id' => $destination->id,
            'type' => 'transfer_in',
            'quantity_change' => '2.000',
        ]);
    }

    public function test_locations_keep_exactly_one_active_primary_for_inventory_defaults(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'sanctum');
        $primary = StoreLocation::where('is_primary', true)->firstOrFail();

        $warehouse = $this->postJson('/api/locations', [
            'code' => 'WH-'.fake()->unique()->numerify('###'),
            'name' => 'Central Warehouse',
            'location_type' => 'warehouse',
        ])->assertCreated()
            ->assertJsonPath('data.is_primary', false)
            ->json('data');

        $this->patchJson("/api/locations/{$warehouse['id']}", ['is_primary' => true])
            ->assertOk()
            ->assertJsonPath('data.is_primary', true);
        $this->patchJson("/api/locations/{$primary->id}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertSame(1, StoreLocation::where('is_primary', true)->where('is_active', true)->count());
        $this->patchJson("/api/locations/{$warehouse['id']}", ['is_primary' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_primary');
    }

    public function test_transfer_approval_cannot_reserve_more_stock_than_exists(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager, 'sanctum');
        $source = StoreLocation::create([
            'code' => 'WH-'.fake()->unique()->numerify('###'),
            'name' => 'Warehouse',
            'location_type' => 'warehouse',
        ]);
        $destination = StoreLocation::create([
            'code' => 'SHOP-'.fake()->unique()->numerify('###'),
            'name' => 'Shop',
            'location_type' => 'store',
        ]);
        $product = $this->product(stock: 0);
        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'store_location_id' => $source->id,
            'quantity_change' => '1.000',
            'type' => 'purchase',
            'note' => 'Initial quantity',
        ])->assertCreated();
        $transfer = $this->postJson('/api/inventory/transfers', [
            'from_location_id' => $source->id,
            'to_location_id' => $destination->id,
            'items' => [['product_id' => $product->id, 'quantity' => '2.000']],
        ])->assertCreated()->json('data');

        $this->postJson("/api/inventory/transfers/{$transfer['id']}/approve", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertDatabaseHas('inventory_transfers', ['id' => $transfer['id'], 'status' => 'requested']);
        $this->assertSame('0.000', LocationStock::where('store_location_id', $source->id)->where('product_id', $product->id)->firstOrFail()->reserved_stock);
    }

    public function test_stock_count_requires_complete_entry_and_independent_approval_before_posting_variance(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $approver = User::factory()->create(['role' => 'admin']);
        $this->actingAs($manager, 'sanctum');
        $location = StoreLocation::where('is_primary', true)->firstOrFail();
        $product = $this->product(stock: 0);

        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'store_location_id' => $location->id,
            'quantity_change' => '10.000',
            'type' => 'purchase',
            'note' => 'Initial stock',
        ])->assertCreated();

        $count = $this->postJson('/api/inventory/stock-counts', [
            'store_location_id' => $location->id,
            'items' => [['product_id' => $product->id]],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->json('data');

        $itemId = $count['items'][0]['id'];
        $this->postJson("/api/inventory/stock-counts/{$count['id']}/start", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'counting');
        $this->postJson("/api/inventory/stock-counts/{$count['id']}/submit", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'store_location_id' => $location->id,
            'quantity_change' => '3.000',
            'type' => 'purchase',
            'note' => 'Goods received during count',
        ])->assertCreated();
        $this->assertSame('13.000', LocationStock::where('store_location_id', $location->id)->where('product_id', $product->id)->firstOrFail()->stock);
        $this->patchJson("/api/inventory/stock-counts/{$count['id']}/items/{$itemId}", [
            'counted_quantity' => '12.000',
            'note' => 'One item is missing.',
        ])->assertOk()
            ->assertJsonPath('data.system_quantity', '13.000')
            ->assertJsonPath('data.difference', '-1.000');
        $this->postJson("/api/inventory/stock-counts/{$count['id']}/submit", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'submitted');

        $this->postJson("/api/inventory/stock-counts/{$count['id']}/approve", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('approver');
        $this->actingAs($approver, 'sanctum')
            ->postJson("/api/inventory/stock-counts/{$count['id']}/approve", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertSame('12.000', $product->refresh()->stock);
        $this->assertSame('12.000', LocationStock::where('store_location_id', $location->id)->where('product_id', $product->id)->firstOrFail()->stock);
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->id,
            'store_location_id' => $location->id,
            'type' => 'stock_count_adjustment',
            'quantity_change' => '-1.000',
        ]);
    }

    public function test_stock_count_adjusts_the_selected_product_variant_balance(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $approver = User::factory()->create(['role' => 'admin']);
        $this->actingAs($manager, 'sanctum');
        $location = StoreLocation::where('is_primary', true)->firstOrFail();
        $product = $this->product(stock: 0);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'COUNT-VAR-'.fake()->unique()->numerify('###'),
            'price' => '5.00',
            'stock' => '0.000',
            'reorder_level' => '0.000',
            'is_active' => true,
        ]);
        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'store_location_id' => $location->id,
            'quantity_change' => '6.000',
            'type' => 'purchase',
            'note' => 'Variant opening stock',
        ])->assertCreated();

        $count = $this->postJson('/api/inventory/stock-counts', [
            'store_location_id' => $location->id,
            'items' => [[
                'product_id' => $product->id,
                'product_variant_id' => $variant->id,
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.items.0.variant.id', $variant->id)
            ->json('data');
        $this->postJson("/api/inventory/stock-counts/{$count['id']}/start", [])->assertOk();
        $this->patchJson("/api/inventory/stock-counts/{$count['id']}/items/{$count['items'][0]['id']}", [
            'counted_quantity' => '5.000',
            'note' => 'One variant item is missing.',
        ])->assertOk()->assertJsonPath('data.difference', '-1.000');
        $this->postJson("/api/inventory/stock-counts/{$count['id']}/submit", [])->assertOk();
        $this->actingAs($approver, 'sanctum')
            ->postJson("/api/inventory/stock-counts/{$count['id']}/approve", [])
            ->assertOk()
            ->assertJsonPath('data.items.0.variant.id', $variant->id);

        $this->assertSame('5.000', $variant->fresh()->stock);
        $this->assertSame('0.000', $product->fresh()->stock);
        $this->assertSame('5.000', LocationStock::where('store_location_id', $location->id)
            ->where('product_id', $product->id)->where('product_variant_id', $variant->id)->value('stock'));
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'type' => 'stock_count_adjustment',
            'quantity_change' => '-1.000',
        ]);
    }

    public function test_stock_count_approval_rejects_inventory_changed_after_counting(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $approver = User::factory()->create(['role' => 'admin']);
        $this->actingAs($manager, 'sanctum');
        $location = StoreLocation::where('is_primary', true)->firstOrFail();
        $product = $this->product(stock: 0);
        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'store_location_id' => $location->id,
            'quantity_change' => '5.000',
            'type' => 'purchase',
            'note' => 'Opening stock',
        ])->assertCreated();

        $count = $this->postJson('/api/inventory/stock-counts', [
            'store_location_id' => $location->id,
            'items' => [['product_id' => $product->id]],
        ])->assertCreated()->json('data');
        $this->postJson("/api/inventory/stock-counts/{$count['id']}/start", [])->assertOk();
        $this->patchJson("/api/inventory/stock-counts/{$count['id']}/items/{$count['items'][0]['id']}", [
            'counted_quantity' => '4.000',
        ])->assertOk();
        $this->postJson("/api/inventory/stock-counts/{$count['id']}/submit", [])->assertOk();
        $this->postJson('/api/inventory/adjustments', [
            'product_id' => $product->id,
            'store_location_id' => $location->id,
            'quantity_change' => '1.000',
            'type' => 'purchase',
            'note' => 'Receipt posted after the count',
        ])->assertCreated();

        $this->actingAs($approver, 'sanctum')
            ->postJson("/api/inventory/stock-counts/{$count['id']}/approve", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertSame('6.000', $product->fresh()->stock);
        $this->assertDatabaseHas('stock_counts', ['id' => $count['id'], 'status' => 'submitted']);
    }

    public function test_sales_decrement_only_the_selected_location_balance(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $primary = StoreLocation::where('is_primary', true)->firstOrFail();
        $secondLocation = StoreLocation::create([
            'code' => 'SHOP-'.fake()->unique()->numerify('###'),
            'name' => 'Second Shop',
            'location_type' => 'store',
        ]);
        $product = $this->product(stock: 0);

        foreach ([[$primary->id, '4.000'], [$secondLocation->id, '6.000']] as [$locationId, $quantity]) {
            $this->postJson('/api/inventory/adjustments', [
                'product_id' => $product->id,
                'store_location_id' => $locationId,
                'quantity_change' => $quantity,
                'type' => 'purchase',
                'note' => 'Location opening stock',
            ])->assertCreated();
        }

        $sale = $this->postJson('/api/sales', [
            'store_location_id' => $secondLocation->id,
            'payment_method' => 'cash',
            'items' => [['product_id' => $product->id, 'quantity' => '1.000']],
        ])->assertCreated()->json('data');

        $this->assertSame($secondLocation->id, $sale['store_location_id']);
        $this->assertSame('4.000', LocationStock::where('store_location_id', $primary->id)->where('product_id', $product->id)->firstOrFail()->stock);
        $this->assertSame('5.000', LocationStock::where('store_location_id', $secondLocation->id)->where('product_id', $product->id)->firstOrFail()->stock);
        $this->assertSame('9.000', $product->refresh()->stock);
    }

    public function test_role_permissions_can_be_granted_and_revoked_for_api_access(): void
    {
        $permission = Permission::where('slug', 'dashboard.overview.view')->firstOrFail();
        $role = Role::create([
            'name' => 'Dashboard Viewer',
            'slug' => 'dashboard-viewer',
            'description' => 'Can view dashboard metrics.',
        ]);
        $role->permissions()->attach($permission);

        $staff = User::factory()->create(['role' => 'cashier']);
        $staff->roles()->sync([$role->id]);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/dashboard')
            ->assertOk();

        $role->permissions()->detach($permission);

        $this->getJson('/api/dashboard')->assertForbidden();
    }

    public function test_admin_can_configure_roles_permissions_and_staff_assignments(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'cashier']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/modules')
            ->assertOk()
            ->assertJsonFragment(['key' => 'inventory']);

        $role = $this->postJson('/api/admin/roles', [
            'name' => 'Stock Auditor',
            'slug' => 'stock-auditor',
        ])->assertCreated()
            ->assertJsonPath('data.slug', 'stock-auditor')
            ->json('data');

        $permission = Permission::where('slug', 'inventory.stock-counts.view')->firstOrFail();
        $this->putJson("/api/admin/roles/{$role['id']}/permissions", [
            'permission_ids' => [$permission->id],
        ])->assertOk()
            ->assertJsonPath('data.permissions.0.slug', 'inventory.stock-counts.view');

        $this->putJson("/api/admin/users/{$staff->id}/roles", [
            'role_ids' => [$role['id']],
        ])->assertOk()
            ->assertJsonPath('data.roles.0.slug', 'stock-auditor');

        $this->assertTrue($staff->fresh()->hasPermission('inventory.stock-counts.view'));
        $this->getJson('/api/staff?role=cashier')
            ->assertOk()
            ->assertJsonPath('data.data.0.roles.0.slug', 'stock-auditor');
    }

    public function test_changing_staff_default_role_preserves_additional_role_assignments(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'cashier']);
        $customRole = Role::create([
            'name' => 'Stock Auditor',
            'slug' => 'stock-auditor',
        ]);
        $customPermission = Permission::where('slug', 'inventory.stock-counts.view')->firstOrFail();
        $customRole->permissions()->attach($customPermission);
        $staff->roles()->syncWithoutDetaching([$customRole->id]);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/staff/{$staff->id}", ['role' => 'manager'])
            ->assertOk();

        $staff->refresh();
        $this->assertTrue($staff->roles()->where('slug', 'manager')->exists());
        $this->assertTrue($staff->roles()->where('slug', 'stock-auditor')->exists());
        $this->assertFalse($staff->roles()->where('slug', 'cashier')->exists());
        $this->assertTrue($staff->hasPermission('inventory.stock-counts.view'));
    }

    public function test_list_endpoints_validate_pagination_and_filters(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');

        $this->getJson('/api/products?per_page=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('per_page');
        $this->getJson('/api/staff?role=unknown')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');
        $this->getJson('/api/sales?from=2026-12-19&to=2026-12-18')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');
    }

    public function test_disabling_a_module_blocks_its_permissions_even_for_administrators(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $module = ApplicationModule::where('key', 'dashboard')->firstOrFail();

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/modules/{$module->id}", ['is_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.is_enabled', false);

        $this->getJson('/api/dashboard')->assertForbidden();

        $administration = ApplicationModule::where('key', 'administration')->firstOrFail();
        $this->patchJson("/api/admin/modules/{$administration->id}", ['is_enabled' => false])
            ->assertUnprocessable();
    }

    public function test_payment_provider_credentials_are_encrypted_and_never_returned(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/integrations', [
                'code' => 'paystack-main',
                'name' => 'Paystack',
                'driver' => 'paystack',
                'credentials' => [
                    'secret_key' => 'sk_test_sensitive-value',
                    'public_key' => 'pk_test_public-value',
                ],
                'configuration' => [
                    'currency' => 'GHS',
                    'callback_url' => 'https://shop.example.test/checkout/complete',
                    'channels' => ['card', 'mobile_money'],
                    'fee_disclosure' => 'Merchant processing fees are covered by the store.',
                ],
                'is_test_mode' => true,
                'is_enabled' => true,
                'is_default' => true,
            ])->assertCreated()
            ->assertJsonPath('data.driver', 'paystack')
            ->assertJsonPath('data.credential_fields.0', 'secret_key')
            ->assertJsonMissing(['secret_key' => 'sk_test_sensitive-value']);

        $integration = ProviderIntegration::where('code', 'paystack-main')->firstOrFail();
        $this->assertStringNotContainsString('sk_test_sensitive-value', $integration->getRawOriginal('credentials'));
        $this->assertSame('sk_test_sensitive-value', $integration->credentials['secret_key']);

        $this->getJson('/api/admin/integrations')
            ->assertOk()
            ->assertJsonMissing(['secret_key' => 'sk_test_sensitive-value'])
            ->assertJsonPath('data.0.webhook_url', rtrim(config('app.url'), '/').'/api/webhooks/payments/paystack/paystack-main');
    }

    public function test_admin_can_configure_expresspay_and_publish_only_the_default_payment_details(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $integration = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/integrations', [
                'code' => 'expresspay-main',
                'name' => 'ExpressPay',
                'driver' => 'expresspay',
                'credentials' => [
                    'merchant_id' => 'merchant-test-id',
                    'api_key' => 'private-expresspay-key',
                ],
                'configuration' => [
                    'account_number' => '1234567890',
                    'return_url' => 'https://shop.example.test/checkout/complete',
                    'fee_disclosure' => 'ExpressPay fees are covered by the store.',
                ],
                'is_test_mode' => true,
                'is_enabled' => true,
                'is_default' => true,
            ])->assertCreated()
            ->assertJsonPath('data.driver', 'expresspay')
            ->assertJsonPath('data.credentials_configured', true)
            ->assertJsonMissing(['api_key' => 'private-expresspay-key'])
            ->json('data');

        $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->getJson('/api/marketplace/payment-provider')
            ->assertOk()
            ->assertJsonPath('data.id', $integration['id'])
            ->assertJsonPath('data.name', 'ExpressPay')
            ->assertJsonPath('data.driver', 'expresspay')
            ->assertJsonPath('data.fee_disclosure', 'ExpressPay fees are covered by the store.')
            ->assertJsonMissing(['api_key' => 'private-expresspay-key'])
            ->assertJsonMissing(['merchant_id' => 'merchant-test-id']);
    }

    public function test_payment_provider_cannot_be_enabled_without_fee_disclosure(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/integrations', [
                'code' => 'paystack-no-fee',
                'name' => 'Paystack',
                'driver' => 'paystack',
                'credentials' => ['secret_key' => 'sk_test_sensitive-value'],
                'configuration' => ['currency' => 'GHS'],
                'is_test_mode' => true,
                'is_enabled' => true,
                'is_default' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('configuration.fee_disclosure');

        $this->assertDatabaseMissing('provider_integrations', ['code' => 'paystack-no-fee']);
    }

    public function test_expresspay_checkout_submits_invoice_and_returns_hosted_checkout_url(): void
    {
        Http::fake([
            'https://sandbox.expresspaygh.com/api/submit.php' => Http::response([
                'status' => 1,
                'token' => 'express-token-123',
                'order-id' => 'SL-EXP-001',
            ]),
        ]);
        $integration = ProviderIntegration::create([
            'code' => 'expresspay-checkout',
            'name' => 'ExpressPay',
            'category' => 'payment',
            'driver' => 'expresspay',
            'credentials' => ['merchant_id' => 'merchant-id', 'api_key' => 'merchant-key'],
            'configuration' => [
                'account_number' => '1234567890',
                'return_url' => 'https://shop.example.test/checkout/complete',
                'fee_disclosure' => 'Fees are covered by the store.',
            ],
            'is_test_mode' => true,
            'is_enabled' => true,
            'is_default' => true,
        ]);
        $sale = Sale::create([
            'sale_number' => 'SL-EXP-001',
            'customer_name' => 'Ama Mensah',
            'customer_phone' => '0240000000',
            'customer_email' => 'ama@example.test',
            'subtotal' => '10.00',
            'tax_total' => '1.00',
            'total' => '11.00',
            'currency' => 'GHS',
            'payment_method' => 'online',
            'status' => 'pending',
            'source' => 'marketplace',
            'tracking_token' => 'expresspay-checkout-tracking-token',
        ]);
        $disabledDefault = ProviderIntegration::create([
            'code' => 'expresspay-other-provider',
            'name' => 'Another enabled provider',
            'category' => 'payment',
            'driver' => 'paystack',
            'credentials' => ['secret_key' => 'sk_test_not-selected'],
            'is_test_mode' => true,
            'is_enabled' => true,
            'is_default' => false,
        ]);

        $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->postJson('/api/marketplace/orders/'.$sale->tracking_token.'/payment', [
                'provider_integration_id' => $disabledDefault->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('provider_integration_id');

        $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->postJson('/api/marketplace/orders/'.$sale->tracking_token.'/payment', [
                'email' => 'ama@example.test',
                'provider_integration_id' => $integration->id,
            ])
            ->assertCreated()
            ->assertJsonPath('data.checkout_url', 'https://sandbox.expresspaygh.com/api/checkout.php?token=express-token-123');

        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://sandbox.expresspaygh.com/api/submit.php'
            && $request['merchant-id'] === 'merchant-id'
            && $request['api-key'] === 'merchant-key'
            && $request['currency'] === 'GHS'
            && $request['amount'] === '11.00'
            && $request['order-id'] === 'SL-EXP-001'
            && $request['accountnumber'] === '1234567890'
            && $request['redirect-url'] === 'https://shop.example.test/checkout/complete'
            && $request['firstname'] === 'Ama'
            && $request['lastname'] === 'Mensah');
        $this->assertDatabaseHas('payment_transactions', [
            'sale_id' => $sale->id,
            'provider_integration_id' => $integration->id,
            'provider' => 'expresspay',
            'provider_transaction_id' => 'express-token-123',
            'status' => 'pending',
        ]);
    }

    public function test_admin_can_test_paystack_credentials_without_exposing_them(): void
    {
        Http::fake([
            'https://api.paystack.co/integration/payment_session_timeout' => Http::response([
                'status' => true,
                'data' => ['payment_session_timeout' => 30],
            ]),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $integration = ProviderIntegration::create([
            'code' => 'paystack-test',
            'name' => 'Paystack',
            'category' => 'payment',
            'driver' => 'paystack',
            'credentials' => ['secret_key' => 'sk_test_sensitive-value'],
            'is_test_mode' => true,
            'is_enabled' => false,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/integrations/{$integration->id}/test-paystack")
            ->assertOk()
            ->assertJsonPath('data.connection_status', 'connected')
            ->assertJsonMissing(['secret_key' => 'sk_test_sensitive-value']);

        Http::assertSent(fn ($request) => $request->url() === 'https://api.paystack.co/integration/payment_session_timeout'
            && $request->hasHeader('Authorization', 'Bearer sk_test_sensitive-value'));
        $this->assertSame('connected', $integration->refresh()->connection_status);
        $this->assertNotNull($integration->last_tested_at);
    }

    public function test_admin_can_send_a_hubtel_test_sms_without_exposing_provider_secrets(): void
    {
        Http::fake([
            'https://developers.hubtel.com/sandbox/v1/sms/v1/messages/send' => Http::response([
                'messageId' => 'hubtel-message-123',
                'status' => 0,
                'statusDescription' => 'request submitted successfully',
            ]),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $integration = ProviderIntegration::create([
            'code' => 'hubtel-sms',
            'name' => 'Hubtel SMS',
            'category' => 'sms',
            'driver' => 'hubtel_sms',
            'credentials' => ['client_id' => 'sms-client-id', 'client_secret' => 'private-sms-secret'],
            'configuration' => ['sender_id' => 'RetailPro'],
            'is_test_mode' => true,
            'is_enabled' => true,
            'is_default' => true,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/integrations/{$integration->id}/send-test-sms", [
                'recipient' => '+233241234567',
                'content' => 'Integration test',
            ])->assertAccepted()
            ->assertJsonPath('data.provider_message_id', 'hubtel-message-123')
            ->assertJsonPath('data.status', 'sent');

        Http::assertSent(function ($request) {
            return $request->url() === 'https://developers.hubtel.com/sandbox/v1/sms/v1/messages/send'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('sms-client-id:private-sms-secret'))
                && $request['From'] === 'RetailPro'
                && $request['To'] === '233241234567';
        });
        $this->assertDatabaseHas('notifications', [
            'provider_message_id' => 'hubtel-message-123',
            'recipient' => '233241234567',
            'status' => 'sent',
        ]);
    }

    public function test_customer_sms_templates_drive_order_and_delivery_notifications_without_duplicate_status_messages(): void
    {
        Http::fake([
            'https://developers.hubtel.com/sandbox/v1/sms/v1/messages/send' => Http::response([
                'messageId' => 'customer-message-123',
                'status' => 0,
            ]),
        ]);
        ProviderIntegration::create([
            'code' => 'hubtel-customer-sms',
            'name' => 'Customer SMS',
            'category' => 'sms',
            'driver' => 'hubtel_sms',
            'credentials' => ['client_id' => 'sms-client-id', 'client_secret' => 'private-sms-secret'],
            'configuration' => ['sender_id' => 'RetailPro'],
            'is_test_mode' => true,
            'is_enabled' => true,
            'is_default' => true,
        ]);
        NotificationTemplate::updateOrCreate(
            ['code' => 'marketplace_order_created', 'channel' => 'sms'],
            [
                'name' => 'Website order received',
                'body' => 'Hi {customer_name}, order {sale_number} is received.',
                'variables' => ['customer_name', 'sale_number'],
                'is_active' => true,
            ],
        );
        NotificationTemplate::updateOrCreate(
            ['code' => 'delivery_packed', 'channel' => 'sms'],
            [
                'name' => 'Order packed',
                'body' => 'Order {sale_number} is packed.',
                'variables' => ['sale_number'],
                'is_active' => true,
            ],
        );
        NotificationTemplate::updateOrCreate(
            ['code' => 'payment_confirmed', 'channel' => 'sms'],
            [
                'name' => 'Payment confirmed',
                'body' => 'Payment for {sale_number} is confirmed.',
                'variables' => ['sale_number'],
                'is_active' => true,
            ],
        );
        $product = $this->product();

        $order = $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->postJson('/api/marketplace/orders', [
                'customer_name' => 'Test shopper',
                'customer_phone' => '+233241234567',
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])->assertCreated()->json('data');
        $sale = Sale::where('tracking_token', $order['tracking_token'])->firstOrFail();
        $orderNotification = OutboundNotification::query()
            ->where('notifiable_id', $sale->id)
            ->where('type', 'marketplace_order_created')
            ->firstOrFail();

        $this->assertSame('sent', $orderNotification->status);
        $this->assertSame('233241234567', $orderNotification->recipient);
        $this->assertSame('Hi Test shopper, order '.$sale->sale_number.' is received.', $orderNotification->data['content']);

        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager, 'sanctum')
            ->patchJson("/api/sales/{$sale->id}/delivery", ['delivery_status' => 'packed'])
            ->assertOk();
        $this->patchJson("/api/sales/{$sale->id}/delivery", ['delivery_status' => 'packed'])
            ->assertOk();

        $deliveryNotification = OutboundNotification::query()
            ->where('notifiable_id', $sale->id)
            ->where('type', 'delivery_packed')
            ->firstOrFail();
        $this->assertSame('sent', $deliveryNotification->status);
        $this->assertDatabaseCount('notifications', 2);

        $job = new SendCustomerNotification($orderNotification->id);
        $job->handle(app(HubtelSmsService::class), app(SmtpEmailService::class));
        $job->handle(app(HubtelSmsService::class), app(SmtpEmailService::class));

        $this->assertSame('sent', $orderNotification->refresh()->status);
        $this->assertSame(1, $orderNotification->attempt_count);
        Http::assertSentCount(2);

        $paymentOrder = $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->postJson('/api/marketplace/orders', [
                'customer_name' => 'Another shopper',
                'customer_phone' => '233201234567',
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])->assertCreated()->json('data');
        $paymentSale = Sale::where('tracking_token', $paymentOrder['tracking_token'])->firstOrFail();
        $this->postJson("/api/sales/{$paymentSale->id}/mark-paid", [
            'payment_method' => 'mobile_money',
            'reference' => 'CASHIER-REF-2',
        ])->assertOk();
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $paymentSale->id,
            'type' => 'payment_confirmed',
            'status' => 'sent',
        ]);
        $this->assertDatabaseCount('notifications', 4);
        Http::assertSentCount(4);
    }

    public function test_admin_can_refresh_hubtel_sms_delivery_status(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $integration = ProviderIntegration::create([
            'code' => 'hubtel-status',
            'name' => 'Hubtel SMS',
            'category' => 'sms',
            'driver' => 'hubtel_sms',
            'credentials' => ['client_id' => 'sms-client-id', 'client_secret' => 'private-sms-secret'],
            'configuration' => ['sender_id' => 'RetailPro'],
            'is_test_mode' => true,
            'is_enabled' => true,
            'is_default' => true,
        ]);
        $notification = OutboundNotification::create([
            'uuid' => (string) Str::uuid(),
            'notifiable_type' => Sale::class,
            'notifiable_id' => 1,
            'channel' => 'sms',
            'provider_integration_id' => $integration->id,
            'provider_message_id' => 'hubtel-message-status-123',
            'type' => 'marketplace_order_created',
            'recipient' => '233241234567',
            'data' => ['content' => 'Order received.'],
            'attempt_count' => 1,
            'status' => 'sent',
        ]);

        Http::fake([
            'https://developers.hubtel.com/sandbox/v1/sms/v1/messages/hubtel-message-status-123' => Http::response([
                'data' => [
                    'deliveryStatus' => 'Delivered',
                    'statusDescription' => 'Message delivered',
                ],
            ]),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/notifications/{$notification->id}/refresh-sms-status")
            ->assertOk()
            ->assertJsonPath('data.data.delivery_status', 'delivered');
    }

    public function test_admin_can_configure_smtp_and_send_a_test_email_without_exposing_password(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/integrations', [
                'code' => 'smtp-primary',
                'name' => 'Business email',
                'driver' => 'smtp',
                'credentials' => [
                    'host' => 'smtp.example.com',
                    'port' => '587',
                    'username' => 'mailer@example.com',
                    'password' => 'private-smtp-password',
                    'encryption' => 'tls',
                    'from_address' => 'shop@example.com',
                    'from_name' => 'Provisions Shop',
                ],
                'is_enabled' => true,
                'is_default' => true,
            ])->assertCreated()
            ->assertJsonPath('data.category', 'email')
            ->assertJsonMissing(['password' => 'private-smtp-password'])
            ->json('data');
        $integration = ProviderIntegration::findOrFail($response['id']);
        $this->assertStringNotContainsString('private-smtp-password', $integration->getRawOriginal('credentials'));
        $this->assertSame('private-smtp-password', $integration->credentials['password']);

        $this->postJson("/api/admin/integrations/{$integration->id}/send-test-email", [
            'recipient' => 'owner@example.com',
            'subject' => 'Email configuration test',
            'content' => 'This is a test email.',
        ])->assertAccepted()
            ->assertJsonPath('data.status', 'sent');

        Mail::assertSent(CustomerNotificationMail::class, fn ($mail) => $mail->hasTo('owner@example.com')
            && $mail->subjectLine === 'Email configuration test'
            && $mail->messageBody === 'This is a test email.');
    }

    public function test_admin_cannot_save_a_website_url_as_the_smtp_host(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/integrations', [
                'code' => 'smtp-invalid-host',
                'name' => 'Business email',
                'driver' => 'smtp',
                'credentials' => [
                    'host' => 'http://tervorasolutions.com/',
                    'port' => '465',
                    'username' => 'mailer@example.com',
                    'password' => 'private-smtp-password',
                    'encryption' => 'ssl',
                    'from_address' => 'shop@example.com',
                    'from_name' => 'Provisions Shop',
                ],
                'is_enabled' => true,
            ])->assertUnprocessable()
            ->assertJsonValidationErrors('credentials.host')
            ->assertJsonFragment([
                'Enter a bare SMTP hostname (for example, smtp.example.com), not a website URL.',
            ]);

        $this->assertDatabaseMissing('provider_integrations', ['code' => 'smtp-invalid-host']);
    }

    public function test_smtp_test_email_failure_is_sanitized_and_recorded(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $integration = ProviderIntegration::create([
            'code' => 'smtp-test-failure',
            'name' => 'Business email',
            'category' => 'email',
            'driver' => 'smtp',
            'credentials' => [
                'host' => 'smtp.example.com',
                'port' => '465',
                'username' => 'mailer@example.com',
                'password' => 'private-smtp-password',
                'encryption' => 'ssl',
                'from_address' => 'shop@example.com',
                'from_name' => 'Provisions Shop',
            ],
            'is_enabled' => true,
        ]);
        Mail::shouldReceive('mailer')
            ->once()
            ->andThrow(new \RuntimeException('Sensitive transport details'));

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/integrations/{$integration->id}/send-test-email", [
                'recipient' => 'owner@example.com',
                'subject' => 'Email configuration test',
                'content' => 'This is a test email.',
            ])->assertStatus(502)
            ->assertJsonPath('message', 'SMTP test failed. Check the hostname, port, encryption, and credentials, then try again.')
            ->assertDontSee('Sensitive transport details');

        $this->assertDatabaseHas('notifications', [
            'provider_integration_id' => $integration->id,
            'recipient' => 'owner@example.com',
            'status' => 'failed',
            'error' => 'SMTP provider request failed.',
        ]);
        $this->assertDatabaseHas('provider_integrations', [
            'id' => $integration->id,
            'connection_status' => 'failed',
            'last_error' => 'SMTP test failed. Check the hostname, port, encryption, and credentials.',
        ]);
    }

    public function test_customer_email_templates_send_queued_order_messages_through_the_default_smtp_provider(): void
    {
        Mail::fake();
        $integration = ProviderIntegration::create([
            'code' => 'smtp-customer',
            'name' => 'Customer SMTP',
            'category' => 'email',
            'driver' => 'smtp',
            'credentials' => [
                'host' => 'smtp.example.com',
                'port' => '587',
                'username' => 'mailer@example.com',
                'password' => 'private-smtp-password',
                'encryption' => 'tls',
                'from_address' => 'shop@example.com',
                'from_name' => 'Provisions Shop',
            ],
            'is_enabled' => true,
            'is_default' => true,
        ]);
        NotificationTemplate::updateOrCreate(
            ['code' => 'marketplace_order_created', 'channel' => 'email'],
            [
                'name' => 'Website order email',
                'subject' => 'Order {sale_number} received, {customer_name}',
                'body' => 'Your total is {currency} {total}.',
                'variables' => ['sale_number', 'customer_name', 'currency', 'total'],
                'is_active' => true,
            ],
        );
        $sale = Sale::create([
            'sale_number' => 'SL-EMAIL-TEST',
            'customer_name' => 'Email shopper',
            'customer_email' => 'shopper@example.com',
            'subtotal' => '12.00',
            'tax_total' => '0.00',
            'total' => '12.00',
            'currency' => 'GHS',
            'payment_method' => 'online',
            'status' => 'pending',
            'source' => 'marketplace',
        ]);

        app(CustomerNotificationService::class)
            ->queueSaleEvent($sale, 'marketplace_order_created');

        $notification = OutboundNotification::query()
            ->where('notifiable_id', $sale->id)
            ->where('channel', 'email')
            ->firstOrFail();
        $this->assertSame('sent', $notification->status);
        $this->assertSame($integration->id, $notification->provider_integration_id);
        $this->assertSame(1, $notification->attempt_count);

        Mail::assertSent(CustomerNotificationMail::class, fn ($mail) => $mail->hasTo('shopper@example.com')
            && $mail->subjectLine === 'Order SL-EMAIL-TEST received, Email shopper'
            && $mail->messageBody === 'Your total is GHS 12.00.');
    }

    public function test_failed_customer_email_can_be_retried_after_smtp_and_template_configuration(): void
    {
        $sale = Sale::create([
            'sale_number' => 'SL-EMAIL-RETRY',
            'customer_name' => 'Retry shopper',
            'customer_email' => 'retry@example.com',
            'subtotal' => '8.00',
            'tax_total' => '0.00',
            'total' => '8.00',
            'currency' => 'GHS',
            'payment_method' => 'online',
            'status' => 'pending',
            'source' => 'marketplace',
        ]);
        app(CustomerNotificationService::class)
            ->queueSaleEvent($sale, 'marketplace_order_created');
        $notification = OutboundNotification::query()
            ->where('notifiable_id', $sale->id)
            ->where('channel', 'email')
            ->firstOrFail();
        $this->assertSame('failed', $notification->status);

        ProviderIntegration::create([
            'code' => 'smtp-retry',
            'name' => 'Customer SMTP',
            'category' => 'email',
            'driver' => 'smtp',
            'credentials' => [
                'host' => 'smtp.example.com',
                'port' => '587',
                'username' => 'mailer@example.com',
                'password' => 'private-smtp-password',
                'encryption' => 'tls',
                'from_address' => 'shop@example.com',
                'from_name' => 'Provisions Shop',
            ],
            'is_enabled' => true,
            'is_default' => true,
        ]);
        NotificationTemplate::updateOrCreate(
            ['code' => 'marketplace_order_created', 'channel' => 'email'],
            [
                'name' => 'Website order email',
                'subject' => 'Order {sale_number} received',
                'body' => 'Welcome back, {customer_name}.',
                'variables' => ['sale_number', 'customer_name'],
                'is_active' => true,
            ],
        );

        Mail::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/notifications/{$notification->id}/retry")
            ->assertAccepted()
            ->assertJsonPath('data.status', 'sent');

        $this->assertSame(1, $notification->refresh()->attempt_count);
        Mail::assertSent(CustomerNotificationMail::class, fn ($mail) => $mail->hasTo('retry@example.com')
            && $mail->subjectLine === 'Order SL-EMAIL-RETRY received');
    }

    public function test_default_customer_templates_cover_every_event_and_preserve_admin_edits(): void
    {
        $codes = [
            'marketplace_order_created',
            'payment_confirmed',
            'delivery_packed',
            'delivery_out_for_delivery',
            'delivery_delivered',
        ];

        $this->assertDatabaseCount('notification_templates', 10);
        foreach ($codes as $code) {
            foreach (['sms', 'email'] as $channel) {
                $template = NotificationTemplate::query()
                    ->where('code', $code)
                    ->where('channel', $channel)
                    ->firstOrFail();

                $this->assertNotEmpty($template->body);
                $this->assertTrue($template->is_active);
                if ($channel === 'email') {
                    $this->assertNotEmpty($template->subject);
                }
            }
        }

        $template = NotificationTemplate::query()
            ->where('code', 'marketplace_order_created')
            ->where('channel', 'sms')
            ->firstOrFail();
        $template->update(['body' => 'Customized by the store administrator.']);

        $migration = require database_path('migrations/2026_12_21_000001_seed_customer_notification_templates.php');
        $migration->up();

        $this->assertSame('Customized by the store administrator.', $template->refresh()->body);
    }

    public function test_admin_can_edit_notification_templates_and_reject_unknown_variables(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $template = NotificationTemplate::query()
            ->where('code', 'marketplace_order_created')
            ->where('channel', 'sms')
            ->firstOrFail();
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/admin/notification-templates/{$template['id']}", [
                'body' => 'Order {unknown_value} received.',
            ])->assertUnprocessable()->assertJsonValidationErrors('body');

        $this->patchJson("/api/admin/notification-templates/{$template['id']}", [
            'body' => 'Order {sale_number} received for {currency} {total}.',
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.variables.0', 'sale_number');

        $emailTemplate = NotificationTemplate::query()
            ->where('code', 'marketplace_order_created')
            ->where('channel', 'email')
            ->firstOrFail();
        $this->patchJson("/api/admin/notification-templates/{$emailTemplate->id}", [
            'subject' => 'Order {sale_number} is confirmed',
            'body' => 'Thank you, {customer_name}.',
        ])->assertOk()
            ->assertJsonPath('data.subject', 'Order {sale_number} is confirmed');

        $this->getJson('/api/admin/notification-templates')
            ->assertOk()
            ->assertJsonCount(10, 'data');
    }

    public function test_failed_order_sms_can_be_retried_after_provider_configuration(): void
    {
        $product = $this->product();
        $order = $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->postJson('/api/marketplace/orders', [
                'customer_name' => 'Test shopper',
                'customer_phone' => '233241234567',
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])->assertCreated()->json('data');
        $sale = Sale::where('tracking_token', $order['tracking_token'])->firstOrFail();
        $notification = OutboundNotification::query()
            ->where('notifiable_id', $sale->id)
            ->where('type', 'marketplace_order_created')
            ->firstOrFail();

        $this->assertSame('failed', $notification->status);
        $this->assertSame('No enabled Hubtel SMS integration is configured.', $notification->error);

        ProviderIntegration::create([
            'code' => 'hubtel-retry',
            'name' => 'Hubtel SMS',
            'category' => 'sms',
            'driver' => 'hubtel_sms',
            'credentials' => ['client_id' => 'sms-client-id', 'client_secret' => 'private-sms-secret'],
            'configuration' => ['sender_id' => 'RetailPro'],
            'is_test_mode' => true,
            'is_enabled' => true,
            'is_default' => true,
        ]);
        NotificationTemplate::updateOrCreate(
            ['code' => 'marketplace_order_created', 'channel' => 'sms'],
            [
                'name' => 'Website order received',
                'body' => 'Order {sale_number} received.',
                'variables' => ['sale_number'],
                'is_active' => true,
            ],
        );
        Http::fake([
            'https://developers.hubtel.com/sandbox/v1/sms/v1/messages/send' => Http::response([
                'messageId' => 'retry-message-123',
                'status' => 0,
            ]),
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/notifications?status=failed')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');

        $this->postJson("/api/admin/notifications/{$notification->id}/retry")
            ->assertAccepted()
            ->assertJsonPath('data.status', 'sent');
        $this->assertSame(1, $notification->refresh()->attempt_count);
    }

    public function test_queued_customer_sms_records_retry_attempts_and_terminal_failure(): void
    {
        Http::fake([
            'https://developers.hubtel.com/sandbox/v1/sms/v1/messages/send' => Http::response(['message' => 'Unavailable'], 503),
        ]);
        $integration = ProviderIntegration::create([
            'code' => 'hubtel-failing',
            'name' => 'Hubtel SMS',
            'category' => 'sms',
            'driver' => 'hubtel_sms',
            'credentials' => ['client_id' => 'sms-client-id', 'client_secret' => 'private-sms-secret'],
            'configuration' => ['sender_id' => 'RetailPro'],
            'is_test_mode' => true,
            'is_enabled' => true,
        ]);
        $notification = OutboundNotification::create([
            'uuid' => (string) Str::uuid(),
            'notifiable_type' => Sale::class,
            'notifiable_id' => 1,
            'channel' => 'sms',
            'provider_integration_id' => $integration->id,
            'type' => 'marketplace_order_created',
            'recipient' => '233241234567',
            'data' => ['content' => 'Order received.'],
            'status' => 'queued',
        ]);
        $job = new SendCustomerNotification($notification->id);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $job->handle(app(HubtelSmsService::class), app(SmtpEmailService::class));
                $this->fail('A failed Hubtel response should be retried.');
            } catch (RequestException) {
                $this->assertSame('queued', $notification->refresh()->status);
            }
        }

        $job->failed(new \RuntimeException('Hubtel test failure'));
        $this->assertSame(3, $notification->refresh()->attempt_count);
        $this->assertSame('failed', $notification->status);
        $this->assertSame('Notification delivery failed after all retry attempts.', $notification->error);
    }

    public function test_marketplace_payment_checkout_uses_configured_paystack_and_subunit_amount(): void
    {
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'message' => 'Authorization URL created',
                'data' => [
                    'authorization_url' => 'https://checkout.paystack.com/example',
                    'access_code' => 'example-access-code',
                    'reference' => 'RPTESTREFERENCE123456',
                ],
            ]),
        ]);
        $this->product(stock: 5, price: '10.00');
        $integration = ProviderIntegration::create([
            'code' => 'paystack-main',
            'name' => 'Paystack',
            'category' => 'payment',
            'driver' => 'paystack',
            'credentials' => ['secret_key' => 'sk_test_private'],
            'configuration' => [
                'currency' => 'GHS',
                'callback_url' => 'https://shop.example.test/checkout/complete',
                'channels' => ['card', 'mobile_money'],
            ],
            'is_test_mode' => true,
            'is_enabled' => true,
            'is_default' => true,
        ]);

        $order = $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->postJson('/api/marketplace/orders', [
                'customer_name' => 'Online shopper',
                'customer_phone' => '+233240000000',
                'customer_email' => 'shopper@example.com',
                'items' => [['product_id' => Product::firstOrFail()->id, 'quantity' => 1]],
            ])->assertCreated()->json('data');

        $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->postJson('/api/marketplace/orders/'.$order['tracking_token'].'/payment', [])
            ->assertCreated()
            ->assertJsonPath('data.checkout_url', 'https://checkout.paystack.com/example')
            ->assertJsonPath('data.status', 'pending');

        Http::assertSent(fn ($request) => $request->url() === 'https://api.paystack.co/transaction/initialize'
            && $request->hasHeader('Authorization', 'Bearer sk_test_private')
            && $request['amount'] === '1000'
            && $request['currency'] === 'GHS'
            && $request['email'] === 'shopper@example.com'
            && $request['callback_url'] === 'https://shop.example.test/checkout/complete'
            && $request['channels'] === ['card', 'mobile_money']);

        $sale = Sale::where('tracking_token', $order['tracking_token'])->firstOrFail();
        $this->assertDatabaseHas('payment_transactions', [
            'sale_id' => $sale->id,
            'provider_integration_id' => $integration->id,
            'status' => 'pending',
        ]);
    }

    public function test_storefront_payment_return_verifies_the_reference_for_its_order(): void
    {
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => function (HttpRequest $request) {
                return Http::response([
                    'status' => true,
                    'data' => [
                        'authorization_url' => 'https://checkout.paystack.com/example',
                        'reference' => $request['reference'],
                    ],
                ]);
            },
            'https://api.paystack.co/transaction/verify/*' => function (HttpRequest $request) {
                $reference = basename((string) parse_url($request->url(), PHP_URL_PATH));

                return Http::response([
                    'status' => true,
                    'data' => [
                        'id' => 123456,
                        'reference' => $reference,
                        'status' => 'success',
                        'amount' => 1000,
                        'currency' => 'GHS',
                        'paid_at' => now()->toIso8601String(),
                    ],
                ]);
            },
        ]);
        $this->product(stock: 5, price: '10.00');
        ProviderIntegration::create([
            'code' => 'paystack-return',
            'name' => 'Paystack',
            'category' => 'payment',
            'driver' => 'paystack',
            'credentials' => ['secret_key' => 'sk_test_private'],
            'configuration' => ['currency' => 'GHS'],
            'is_test_mode' => true,
            'is_enabled' => true,
            'is_default' => true,
        ]);

        $order = $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->postJson('/api/marketplace/orders', [
                'customer_name' => 'Online shopper',
                'customer_phone' => '+233240000000',
                'customer_email' => 'shopper@example.com',
                'items' => [['product_id' => Product::firstOrFail()->id, 'quantity' => 1]],
            ])->assertCreated()->json('data');
        $payment = $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->postJson("/api/marketplace/orders/{$order['tracking_token']}/payment", [])
            ->assertCreated()->json('data');
        $reference = $payment['reference'];

        $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->postJson("/api/marketplace/orders/{$order['tracking_token']}/payment/verify", [
                'reference' => 'NOT-THIS-ORDER',
            ])->assertNotFound();

        $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->postJson("/api/marketplace/orders/{$order['tracking_token']}/payment/verify", [
                'reference' => $reference,
            ])->assertOk()
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.status', 'paid');

        $this->assertSame('paid', Sale::where('tracking_token', $order['tracking_token'])->value('status'));
    }

    public function test_paystack_webhook_verifies_provider_status_before_marking_sale_paid(): void
    {
        Http::fake([
            'https://api.paystack.co/transaction/verify/RPREFERENCE1234567890' => Http::response([
                'status' => true,
                'data' => [
                    'id' => 123456,
                    'reference' => 'RPREFERENCE1234567890',
                    'status' => 'success',
                    'amount' => 1100,
                    'currency' => 'GHS',
                    'paid_at' => now()->toIso8601String(),
                ],
            ]),
        ]);
        $integration = ProviderIntegration::create([
            'code' => 'paystack-main',
            'name' => 'Paystack',
            'category' => 'payment',
            'driver' => 'paystack',
            'credentials' => ['secret_key' => 'sk_test_private'],
            'is_enabled' => true,
        ]);
        $sale = Sale::create([
            'sale_number' => 'SL-WEBHOOK-1',
            'subtotal' => '10.00',
            'tax_total' => '1.00',
            'total' => '11.00',
            'payment_method' => 'online',
            'status' => 'pending',
            'source' => 'marketplace',
        ]);
        PaymentTransaction::create([
            'transaction_number' => 'PT-WEBHOOK-1',
            'sale_id' => $sale->id,
            'provider_integration_id' => $integration->id,
            'provider' => 'paystack',
            'provider_reference' => 'RPREFERENCE1234567890',
            'type' => 'charge',
            'amount' => '11.00',
            'currency' => 'GHS',
            'status' => 'pending',
        ]);

        $payload = json_encode([
            'event' => 'charge.success',
            'data' => ['reference' => 'RPREFERENCE1234567890'],
        ], JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha512', $payload, 'sk_test_private');

        $this->call(
            'POST',
            '/api/webhooks/payments/paystack/paystack-main',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $signature],
            $payload,
        )->assertNoContent();

        $this->call(
            'POST',
            '/api/webhooks/payments/paystack/paystack-main',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $signature],
            $payload,
        )->assertNoContent();

        $this->assertSame('paid', $sale->refresh()->status);
        $this->assertSame('11.00', $sale->amount_paid);
        $this->assertSame('0.00', $sale->balance_due);
        $this->assertDatabaseHas('payment_transactions', [
            'provider_reference' => 'RPREFERENCE1234567890',
            'provider_transaction_id' => '123456',
            'status' => 'paid',
        ]);
        $this->assertDatabaseCount('sale_payments', 1);
        Http::assertSentCount(1);
    }

    public function test_paystack_webhook_does_not_settle_when_verified_amount_does_not_match(): void
    {
        Http::fake([
            'https://api.paystack.co/transaction/verify/RPMISMATCHREFERENCE123' => Http::response([
                'status' => true,
                'data' => [
                    'reference' => 'RPMISMATCHREFERENCE123',
                    'status' => 'success',
                    'amount' => 999,
                    'currency' => 'GHS',
                ],
            ]),
        ]);
        $integration = ProviderIntegration::create([
            'code' => 'paystack-mismatch',
            'name' => 'Paystack',
            'category' => 'payment',
            'driver' => 'paystack',
            'credentials' => ['secret_key' => 'sk_test_private'],
            'is_enabled' => true,
        ]);
        $sale = Sale::create([
            'sale_number' => 'SL-MISMATCH-1',
            'subtotal' => '10.00',
            'tax_total' => '1.00',
            'total' => '11.00',
            'payment_method' => 'online',
            'status' => 'pending',
            'source' => 'marketplace',
        ]);
        PaymentTransaction::create([
            'transaction_number' => 'PT-MISMATCH-1',
            'sale_id' => $sale->id,
            'provider_integration_id' => $integration->id,
            'provider' => 'paystack',
            'provider_reference' => 'RPMISMATCHREFERENCE123',
            'type' => 'charge',
            'amount' => '11.00',
            'currency' => 'GHS',
            'status' => 'pending',
        ]);
        $payload = json_encode([
            'event' => 'charge.success',
            'data' => ['reference' => 'RPMISMATCHREFERENCE123'],
        ], JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha512', $payload, 'sk_test_private');

        $this->call(
            'POST',
            '/api/webhooks/payments/paystack/paystack-mismatch',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $signature],
            $payload,
        )->assertNoContent();

        $this->assertSame('pending', $sale->refresh()->status);
        $this->assertDatabaseHas('payment_transactions', [
            'provider_reference' => 'RPMISMATCHREFERENCE123',
            'status' => 'needs_review',
        ]);
        $this->assertDatabaseCount('sale_payments', 0);
    }

    public function test_hubtel_payment_webhook_is_reconciled_by_status_check(): void
    {
        Http::fake([
            'https://developers.hubtel.com/sandbox/v1/api-txnstatus/transactions/123456789/status*' => Http::response([
                'responseCode' => '0000',
                'data' => [
                    'status' => 'Paid',
                    'clientReference' => 'RPHUBTELREFERENCE12345',
                    'transactionId' => 'hubtel-transaction-123',
                    'amount' => 11.00,
                    'currencyCode' => 'GHS',
                ],
            ]),
        ]);
        $integration = ProviderIntegration::create([
            'code' => 'hubtel-main',
            'name' => 'Hubtel Payments',
            'category' => 'payment',
            'driver' => 'hubtel_checkout',
            'credentials' => ['api_id' => 'hubtel-api-id', 'api_key' => 'hubtel-api-key'],
            'configuration' => ['collection_account' => '123456789'],
            'is_test_mode' => true,
            'is_enabled' => true,
        ]);
        $sale = Sale::create([
            'sale_number' => 'SL-HUBTEL-1',
            'subtotal' => '10.00',
            'tax_total' => '1.00',
            'total' => '11.00',
            'payment_method' => 'online',
            'status' => 'pending',
            'source' => 'marketplace',
        ]);
        PaymentTransaction::create([
            'transaction_number' => 'PT-HUBTEL-1',
            'sale_id' => $sale->id,
            'provider_integration_id' => $integration->id,
            'provider' => 'hubtel_checkout',
            'provider_reference' => 'RPHUBTELREFERENCE12345',
            'type' => 'charge',
            'amount' => '11.00',
            'currency' => 'GHS',
            'status' => 'pending',
        ]);

        $this->postJson('/api/webhooks/payments/hubtel_checkout/hubtel-main', [
            'ResponseCode' => '0000',
            'Status' => 'Success',
            'Data' => [
                'ClientReference' => 'RPHUBTELREFERENCE12345',
                'Amount' => 11.00,
            ],
        ])->assertNoContent();

        $this->assertSame('paid', $sale->refresh()->status);
        $this->assertDatabaseHas('payment_transactions', [
            'provider_reference' => 'RPHUBTELREFERENCE12345',
            'provider_transaction_id' => 'hubtel-transaction-123',
            'status' => 'paid',
        ]);
    }

    public function test_expresspay_return_queries_token_and_settles_only_the_matching_order(): void
    {
        Http::fake([
            'https://sandbox.expresspaygh.com/api/query.php' => Http::response([
                'result' => 1,
                'result-text' => 'Success',
                'order-id' => 'SL-EXP-PAID',
                'token' => 'express-paid-token',
                'currency' => 'GHS',
                'amount' => '11.00',
                'transaction-id' => 'express-transaction-123',
                'date-processed' => '2026-12-20 12:00:00',
                'payment_option' => 'VISA',
                'payment_reference' => 'auth-123',
            ]),
        ]);
        $integration = ProviderIntegration::create([
            'code' => 'expresspay-verify',
            'name' => 'ExpressPay',
            'category' => 'payment',
            'driver' => 'expresspay',
            'credentials' => ['merchant_id' => 'merchant-id', 'api_key' => 'merchant-key'],
            'configuration' => [
                'account_number' => '1234567890',
                'return_url' => 'https://shop.example.test/checkout/complete',
                'fee_disclosure' => 'Fees are covered by the store.',
            ],
            'is_test_mode' => true,
            'is_enabled' => true,
        ]);
        $sale = Sale::create([
            'sale_number' => 'SL-EXP-PAID',
            'subtotal' => '10.00',
            'tax_total' => '1.00',
            'total' => '11.00',
            'currency' => 'GHS',
            'payment_method' => 'online',
            'status' => 'pending',
            'source' => 'marketplace',
            'tracking_token' => 'expresspay-paid-tracking-token',
        ]);
        PaymentTransaction::create([
            'transaction_number' => 'PT-EXP-PAID',
            'sale_id' => $sale->id,
            'provider_integration_id' => $integration->id,
            'provider' => 'expresspay',
            'provider_reference' => 'RPEXTERNALREFERENCE12345',
            'provider_transaction_id' => 'express-paid-token',
            'type' => 'charge',
            'amount' => '11.00',
            'currency' => 'GHS',
            'status' => 'pending',
        ]);

        $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->postJson('/api/marketplace/orders/'.$sale->tracking_token.'/payment/verify', [
                'reference' => 'express-paid-token',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.payment_status', 'paid');

        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://sandbox.expresspaygh.com/api/query.php'
            && $request['merchant-id'] === 'merchant-id'
            && $request['api-key'] === 'merchant-key'
            && $request['token'] === 'express-paid-token');
        $this->assertDatabaseHas('payment_transactions', [
            'provider_transaction_id' => 'express-paid-token',
            'status' => 'paid',
        ]);
        $this->assertDatabaseCount('sale_payments', 1);
    }

    public function test_expresspay_success_with_mismatched_amount_is_sent_for_review(): void
    {
        Http::fake([
            'https://sandbox.expresspaygh.com/api/query.php' => Http::response([
                'result' => 1,
                'result-text' => 'Success',
                'order-id' => 'SL-EXP-MISMATCH',
                'token' => 'express-mismatch-token',
                'currency' => 'GHS',
                'amount' => '99.00',
            ]),
        ]);
        $integration = ProviderIntegration::create([
            'code' => 'expresspay-mismatch',
            'name' => 'ExpressPay',
            'category' => 'payment',
            'driver' => 'expresspay',
            'credentials' => ['merchant_id' => 'merchant-id', 'api_key' => 'merchant-key'],
            'is_test_mode' => true,
            'is_enabled' => true,
        ]);
        $sale = Sale::create([
            'sale_number' => 'SL-EXP-MISMATCH',
            'subtotal' => '10.00',
            'tax_total' => '1.00',
            'total' => '11.00',
            'currency' => 'GHS',
            'payment_method' => 'online',
            'status' => 'pending',
            'source' => 'marketplace',
            'tracking_token' => 'expresspay-mismatch-tracking-token',
        ]);
        PaymentTransaction::create([
            'transaction_number' => 'PT-EXP-MISMATCH',
            'sale_id' => $sale->id,
            'provider_integration_id' => $integration->id,
            'provider' => 'expresspay',
            'provider_reference' => 'RPEXPMISMATCHREFERENCE',
            'provider_transaction_id' => 'express-mismatch-token',
            'type' => 'charge',
            'amount' => '11.00',
            'currency' => 'GHS',
            'status' => 'pending',
        ]);

        $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->postJson('/api/marketplace/orders/'.$sale->tracking_token.'/payment/verify', [
                'reference' => 'express-mismatch-token',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.payment_status', 'needs_review');

        $this->assertSame('pending', $sale->refresh()->status);
        $this->assertDatabaseCount('sale_payments', 0);
    }

    public function test_inactive_staff_tokens_are_revoked_and_managers_cannot_create_administrators(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager, 'sanctum');

        $this->postJson('/api/staff', [
            'name' => 'Unauthorized administrator',
            'email' => 'unapproved-admin@retailpro.test',
            'role' => 'admin',
            'password' => 'a-strong-password',
        ])->assertForbidden();

        $admin = User::factory()->create(['role' => 'admin']);
        $token = $admin->createToken('test-token')->plainTextToken;
        $admin->update(['is_active' => false]);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/dashboard')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'This staff account is inactive. Sign in with an active account.');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_expired_bearer_tokens_cannot_access_the_dashboard(): void
    {
        config(['sanctum.expiration' => 60]);
        $staff = User::factory()->create(['role' => 'manager']);
        $token = $staff->createToken('test-token')->plainTextToken;
        $accessToken = PersonalAccessToken::firstOrFail();
        $accessToken->forceFill(['created_at' => now()->subMinutes(61)])->save();

        $this->withToken($token)->getJson('/api/dashboard')->assertUnauthorized();
    }

    public function test_cashiers_must_open_a_shift_before_checkout_and_cannot_reopen_or_move_cash_after_close(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier, 'sanctum');
        $product = $this->product();

        $this->postJson('/api/sales', [
            'payment_method' => 'cash',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('cashier_shift');
        $this->assertSame('10.000', $product->refresh()->stock);

        $shift = $this->postJson('/api/cashier-shifts', [
            'opening_float' => '25.00',
        ])->assertCreated()
            ->assertJsonPath('data.cash_summary.expected_cash', '25.00')
            ->json('data.shift');

        $this->postJson('/api/cashier-shifts', [
            'opening_float' => '0.00',
        ])->assertUnprocessable()->assertJsonValidationErrors('shift');

        $sale = $this->postJson('/api/sales', [
            'payment_method' => 'cash',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated()->json('data');

        $this->assertDatabaseHas('sale_payments', [
            'sale_id' => $sale['id'],
            'cashier_shift_id' => $shift['id'],
            'method' => 'cash',
        ]);

        $this->postJson("/api/cashier-shifts/{$shift['id']}/close", [
            'counted_cash' => '35.00',
        ])->assertOk()
            ->assertJsonPath('data.cash_summary.expected_cash', '35.00')
            ->assertJsonPath('data.cash_summary.difference', '0.00')
            ->assertJsonPath('data.shift.status', 'closed');

        $this->postJson("/api/cashier-shifts/{$shift['id']}/movements", [
            'type' => 'cash_out',
            'amount' => '1.00',
            'description' => 'Late drawer movement',
        ])->assertUnprocessable()->assertJsonValidationErrors('shift');
    }

    public function test_shift_cashup_reconciles_cash_sales_refunds_and_drawer_movements(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager, 'sanctum');
        $shift = $this->postJson('/api/cashier-shifts', [
            'opening_float' => '50.00',
        ])->assertCreated()->json('data.shift');
        $product = $this->product();

        $sale = $this->postJson('/api/sales', [
            'payment_method' => 'cash',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertCreated()->json('data');

        $return = $this->postJson("/api/sales/{$sale['id']}/returns", [
            'reason' => 'customer_changed_mind',
            'refund_method' => 'cash',
            'items' => [[
                'sale_item_id' => $sale['items'][0]['id'],
                'quantity' => 1,
                'restock' => true,
            ]],
        ])->assertCreated()->json('data');
        $refund = $return['refunds'][0];

        $this->postJson("/api/refunds/{$refund['id']}/complete", [
            'reference' => 'CASH-REFUND-1',
        ])->assertOk();

        $this->postJson("/api/cashier-shifts/{$shift['id']}/movements", [
            'type' => 'cash_out',
            'amount' => '61.00',
            'description' => 'Attempted drawer overdraw',
        ])->assertUnprocessable()->assertJsonValidationErrors('amount');

        $this->postJson("/api/cashier-shifts/{$shift['id']}/movements", [
            'type' => 'cash_in',
            'amount' => '5.00',
            'description' => 'Cash float top-up',
        ])->assertCreated()
            ->assertJsonPath('data.cash_summary.expected_cash', '65.00');
        $this->postJson("/api/cashier-shifts/{$shift['id']}/movements", [
            'type' => 'cash_out',
            'amount' => '2.00',
            'description' => 'Petty cash purchase',
        ])->assertCreated()
            ->assertJsonPath('data.cash_summary.expected_cash', '63.00');

        $this->assertDatabaseHas('refunds', [
            'id' => $refund['id'],
            'cashier_shift_id' => $shift['id'],
            'status' => 'completed',
        ]);

        $this->postJson("/api/cashier-shifts/{$shift['id']}/close", [
            'counted_cash' => '62.50',
            'closing_note' => 'Drawer counted by manager',
        ])->assertOk()
            ->assertJsonPath('data.cash_summary.cash_sales', '20.00')
            ->assertJsonPath('data.cash_summary.cash_refunds', '10.00')
            ->assertJsonPath('data.cash_summary.cash_in', '5.00')
            ->assertJsonPath('data.cash_summary.cash_out', '2.00')
            ->assertJsonPath('data.cash_summary.expected_cash', '63.00')
            ->assertJsonPath('data.cash_summary.difference', '-0.50');

        $this->postJson("/api/cashier-shifts/{$shift['id']}/close", [
            'counted_cash' => '63.00',
        ])->assertUnprocessable()->assertJsonValidationErrors('shift');
    }

    public function test_cashier_shift_lists_and_actions_are_scoped_to_the_cashier(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $otherCashier = User::factory()->create(['role' => 'cashier']);

        $this->actingAs($cashier, 'sanctum');
        $this->postJson('/api/cashier-shifts', ['opening_float' => '10.00'])->assertCreated();

        $otherShift = $this->actingAs($otherCashier, 'sanctum')
            ->postJson('/api/cashier-shifts', ['opening_float' => '10.00'])
            ->assertCreated()
            ->json('data.shift');

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/cashier-shifts')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');

        $this->postJson("/api/cashier-shifts/{$otherShift['id']}/close", [
            'counted_cash' => '10.00',
        ])->assertForbidden();

        $this->postJson("/api/cashier-shifts/{$otherShift['id']}/movements", [
            'type' => 'cash_in',
            'amount' => '1.00',
            'description' => 'Unauthorized shift movement',
        ])->assertForbidden();

        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/cashier-shifts')
            ->assertOk()
            ->assertJsonCount(2, 'data.data');

        $this->postJson("/api/cashier-shifts/{$otherShift['id']}/close", [
            'counted_cash' => '10.00',
        ])->assertOk()->assertJsonPath('data.shift.closed_by.id', $manager->id);
    }

    public function test_marketplace_requires_a_key_hides_cost_and_supports_order_tracking(): void
    {
        $product = $this->product(stock: 4, price: '12.00');

        $this->getJson('/api/marketplace/products')->assertUnauthorized();

        $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->getJson('/api/marketplace/products')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $product->id)
            ->assertJsonPath('data.data.0.slug', $product->slug ?: 'product-'.$product->id)
            ->assertJsonPath('data.data.0.available_stock', '4.000')
            ->assertJsonMissingPath('data.data.0.cost_price');

        $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->getJson('/api/marketplace/products/'.$product->id)
            ->assertOk()
            ->assertJsonPath('data.id', $product->id)
            ->assertJsonPath('data.slug', 'product-'.$product->id)
            ->assertJsonStructure(['data' => ['images', 'variants', 'tax_rates']]);

        $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->getJson('/api/marketplace/products/product-'.$product->id)
            ->assertOk()
            ->assertJsonPath('data.id', $product->id);

        $order = $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->postJson('/api/marketplace/orders', [
                'customer_name' => 'Website shopper',
                'customer_phone' => '0200000000',
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])->assertCreated()->json('data');

        $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->getJson('/api/marketplace/orders/'.$order['tracking_token'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.delivery_status', 'pending');

        $this->assertSame('3.000', $product->refresh()->stock);
    }

    public function test_public_store_cart_uses_a_token_and_supports_item_updates(): void
    {
        $product = $this->product(stock: 5, price: '8.50');
        $cartResponse = $this->getJson('/api/store/v1/cart')->assertOk();
        $cartToken = $cartResponse->headers->get('X-Cart-Token');
        $this->assertNotEmpty($cartToken);

        $addedCart = $this->withHeader('X-Cart-Token', $cartToken)
            ->postJson('/api/store/v1/cart/items', [
                'product_id' => $product->id,
                'quantity' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('data.items.0.product_id', $product->id)
            ->assertJsonPath('data.items.0.quantity', '2.000')
            ->assertJsonPath('data.totals.subtotal', '17.00');

        $itemId = (int) $addedCart->json('data.items.0.key');

        $this->withHeader('X-Cart-Token', $cartToken)
            ->putJson("/api/store/v1/cart/items/{$itemId}", ['quantity' => 3])
            ->assertOk()
            ->assertJsonPath('data.items.0.quantity', '3.000')
            ->assertJsonPath('data.totals.subtotal', '25.50');

        $this->withHeader('X-Cart-Token', $cartToken)
            ->deleteJson("/api/store/v1/cart/items/{$itemId}")
            ->assertOk()
            ->assertJsonCount(0, 'data.items');
    }

    public function test_cancelling_a_pending_marketplace_order_restores_stock_only_once(): void
    {
        $staff = User::factory()->create(['role' => 'manager']);
        $product = $this->product(stock: 4);
        $order = $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
            ->postJson('/api/marketplace/orders', [
                'customer_name' => 'Website shopper',
                'customer_phone' => '0200000000',
                'items' => [['product_id' => $product->id, 'quantity' => 2]],
            ])->assertCreated()->json('data');
        $this->assertSame('2.000', $product->refresh()->stock);
        $sale = Sale::where('tracking_token', $order['tracking_token'])->firstOrFail();

        $this->actingAs($staff, 'sanctum')
            ->postJson("/api/sales/{$sale->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->postJson("/api/sales/{$sale->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sale');

        $this->assertSame('4.000', $product->refresh()->stock);
        $this->assertDatabaseCount('inventory_movements', 2);
    }

    public function test_purchase_order_receipt_records_stock_and_cannot_over_receive(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $product = $this->product(stock: 3);
        $supplier = Supplier::create(['name' => 'Test supplier']);

        $order = $this->postJson('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 4, 'unit_cost' => 2.50]],
        ])->assertCreated()->json('data');

        $this->postJson("/api/purchase-orders/{$order['id']}/send")->assertOk()
            ->assertJsonPath('data.status', 'ordered');

        $itemId = $order['items'][0]['id'];
        $this->postJson("/api/purchase-orders/{$order['id']}/receive", [
            'items' => [['purchase_order_item_id' => $itemId, 'quantity' => 2]],
        ])->assertOk()
            ->assertJsonPath('data.status', 'partially_received')
            ->assertJsonPath('receipt.location.id', $order['store_location_id']);

        $this->postJson("/api/purchase-orders/{$order['id']}/receive", [
            'items' => [['purchase_order_item_id' => $itemId, 'quantity' => 3]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->assertSame('5.000', $product->refresh()->stock);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->assertDatabaseCount('purchase_receipts', 1);
        $this->assertDatabaseHas('purchase_receipt_items', [
            'purchase_order_item_id' => $itemId,
            'quantity' => '2.000',
        ]);
        $this->assertSame('2.000', PurchaseOrder::findOrFail($order['id'])->items()->firstOrFail()->quantity_received);

        $this->postJson("/api/purchase-orders/{$order['id']}/receive", [
            'items' => [['purchase_order_item_id' => $itemId, 'quantity' => 2]],
        ])->assertOk()->assertJsonPath('data.status', 'received');

        $this->assertSame('7.000', $product->refresh()->stock);
        $this->assertDatabaseCount('inventory_movements', 2);
        $this->assertSame('4.000', PurchaseOrder::findOrFail($order['id'])->items()->firstOrFail()->quantity_received);
    }

    public function test_purchase_order_receipts_update_variant_stock_and_record_variant_identity(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $product = $this->product(stock: 0);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'PURCHASE-VAR-'.fake()->unique()->numerify('###'),
            'price' => '8.00',
            'stock' => '0.000',
            'reorder_level' => '0.000',
            'is_active' => true,
        ]);
        $supplier = Supplier::create(['name' => 'Variant supplier']);

        $order = $this->postJson('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'items' => [[
                'product_id' => $product->id,
                'product_variant_id' => $variant->id,
                'quantity' => '4.000',
                'unit_cost' => '2.50',
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.items.0.variant.id', $variant->id)
            ->json('data');
        $this->postJson("/api/purchase-orders/{$order['id']}/send", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'ordered');

        $purchaseOrderItemId = $order['items'][0]['id'];
        $this->postJson("/api/purchase-orders/{$order['id']}/receive", [
            'items' => [['purchase_order_item_id' => $purchaseOrderItemId, 'quantity' => '2.000']],
        ])->assertOk()
            ->assertJsonPath('receipt.items.0.variant.id', $variant->id);
        $this->postJson("/api/purchase-orders/{$order['id']}/receive", [
            'items' => [['purchase_order_item_id' => $purchaseOrderItemId, 'quantity' => '2.000']],
        ])->assertOk()
            ->assertJsonPath('data.status', 'received');

        $this->assertSame('4.000', $variant->fresh()->stock);
        $this->assertSame('0.000', $product->fresh()->stock);
        $this->assertSame('4.000', LocationStock::where('product_id', $product->id)
            ->where('product_variant_id', $variant->id)->value('stock'));
        $this->assertDatabaseHas('purchase_receipt_items', [
            'purchase_order_item_id' => $purchaseOrderItemId,
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'quantity' => '2.000',
        ]);
        $this->assertDatabaseHas('inventory_movements', [
            'product_id' => $product->id,
            'product_variant_id' => $variant->id,
            'type' => 'purchase_receipt',
            'quantity_change' => '2.000',
        ]);
    }

    public function test_admin_configures_currency_rates_and_rate_history_is_not_overwritten(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'sanctum');

        $currency = $this->postJson('/api/currencies', [
            'code' => 'USD',
            'name' => 'United States Dollar',
            'symbol' => '$',
        ])->assertCreated()
            ->assertJsonPath('data.is_base', false)
            ->json('data');

        $effectiveAt = now()->subMinute()->toIso8601String();
        $this->postJson("/api/currencies/{$currency['id']}/rates", [
            'rate_to_base' => '15.25000000',
            'effective_at' => $effectiveAt,
        ])->assertCreated()
            ->assertJsonPath('data.rate_to_base', '15.25000000');

        $this->assertSame(15.25, app(CurrencyService::class)->rateToBase('USD'));
        $this->postJson("/api/currencies/{$currency['id']}/rates", [
            'rate_to_base' => '15.30000000',
            'effective_at' => $effectiveAt,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('effective_at');

        $this->getJson('/api/currencies')->assertOk()
            ->assertJsonPath('data.0.code', 'GHS');
        $this->getJson("/api/currencies/{$currency['id']}/rates")->assertOk()
            ->assertJsonPath('data.data.0.rate_to_base', '15.25000000');
    }

    public function test_pos_sale_snapshots_foreign_currency_rate_and_preserves_base_costs(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'sanctum');
        $currency = $this->postJson('/api/currencies', [
            'code' => 'USD',
            'name' => 'United States Dollar',
            'symbol' => '$',
        ])->assertCreated()->json('data');
        $this->postJson("/api/currencies/{$currency['id']}/rates", [
            'rate_to_base' => '15.00000000',
            'effective_at' => now()->subMinute()->toIso8601String(),
        ])->assertCreated();
        $customer = Customer::create([
            'name' => 'Loyalty test customer',
            'phone' => '0240000000',
            'is_active' => true,
        ]);
        $this->patchJson('/api/loyalty/program', [
            'is_enabled' => true,
            'points_per_base_currency' => '1.000',
        ])->assertOk();

        $product = $this->product(stock: 10, price: '15.00');
        $location = StoreLocation::create([
            'code' => 'fx-'.fake()->unique()->numerify('###'),
            'name' => 'Foreign currency test store',
            'location_type' => 'shop',
            'currency' => 'GHS',
            'is_primary' => true,
            'is_active' => true,
        ]);
        LocationStock::create([
            'store_location_id' => $location->id,
            'product_id' => $product->id,
            'stock' => '10.000',
            'reserved_stock' => '0.000',
            'reorder_level' => '1.000',
        ]);
        $this->getJson('/api/pos/bootstrap?store_location_id='.$location->id)->assertOk()
            ->assertJsonPath('data.currencies.1.code', 'USD')
            ->assertJsonPath('data.products.0.unit_price_by_currency.USD', '1.00');

        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/cashier-shifts', ['opening_float' => '0.00'])
            ->assertCreated();

        $sale = $this->postJson('/api/sales', [
            'store_location_id' => $location->id,
            'customer_id' => $customer->id,
            'currency' => 'USD',
            'payments' => [[
                'method' => 'cash',
                'amount' => '15.00',
                'currency_code' => 'GHS',
            ]],
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated()
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.subtotal', '1.00')
            ->assertJsonPath('data.base_total', '15.00')
            ->assertJsonPath('data.exchange_rate', '15.00000000')
            ->json('data');

        $dashboard = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('data.baseCurrency', 'GHS')
            ->assertJsonPath('data.salesToday', 15)
            ->assertJsonPath('data.weeklySalesTotal', 15)
            ->assertJsonPath('data.topProducts.0.revenue', 15)
            ->assertJsonPath('data.recentSales.0.amount', 1)
            ->assertJsonPath('data.recentSales.0.currency', 'USD')
            ->json('data');
        $todaySales = collect($dashboard['weeklySales'])->firstWhere('day', now()->format('D'));
        $this->assertSame(15.0, (float) $todaySales['total']);

        $this->assertDatabaseHas('sale_payments', [
            'sale_id' => $sale['id'],
            'currency_code' => 'GHS',
            'amount' => '15.00',
            'amount_base' => '15.00',
        ]);
        $this->getJson('/api/cashier-shifts')->assertOk()
            ->assertJsonPath('data.data.0.cash_summary.cash_sales', '15.00');
        $event = AccountingPostingEvent::query()
            ->where('source_type', Sale::class)
            ->where('source_id', $sale['id'])
            ->firstOrFail();
        $this->assertSame('15.00000000', $event->exchange_rate);
        $this->assertSame('5.00', $event->amounts['cost_of_goods_sold']);
        $this->assertSame('1.00', $event->amounts['payment_cash']);
        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/customers/{$customer->id}/loyalty")
            ->assertOk()
            ->assertJsonPath('data.account.points_balance', '15.000')
            ->assertJsonPath('data.account.lifetime_points', '15.000');

        $saleItemId = $sale['items'][0]['id'];
        $saleReturn = $this->postJson("/api/sales/{$sale['id']}/returns", [
            'reason' => 'damaged',
            'refund_method' => 'cash',
            'items' => [[
                'sale_item_id' => $saleItemId,
                'quantity' => 1,
                'restock' => true,
            ]],
        ])->assertCreated()->json('data');
        $refundId = $saleReturn['refunds'][0]['id'];
        $this->postJson("/api/refunds/{$refundId}/complete")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');
        $this->getJson("/api/customers/{$customer->id}/loyalty")
            ->assertOk()
            ->assertJsonPath('data.account.points_balance', '0.000')
            ->assertJsonPath('data.account.lifetime_points', '15.000');
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/currencies/base', ['code' => 'USD'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');
    }

    public function test_loyalty_is_disabled_by_default_and_adjustments_are_authorized_and_balance_safe(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $customer = Customer::create([
            'name' => 'Loyalty adjustment customer',
            'phone' => '0240000001',
            'is_active' => true,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/loyalty/program')
            ->assertOk()
            ->assertJsonPath('data.is_enabled', false)
            ->assertJsonPath('data.points_per_base_currency', '0.000');

        $this->postJson("/api/customers/{$customer->id}/loyalty/adjustments", [
            'points' => '10.000',
            'reason' => 'Welcome adjustment',
        ])->assertCreated()
            ->assertJsonPath('data.points', '10.000');

        $this->postJson("/api/customers/{$customer->id}/loyalty/adjustments", [
            'points' => '-11.000',
            'reason' => 'Invalid overdraw',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('points');

        $this->assertDatabaseHas('loyalty_accounts', [
            'customer_id' => $customer->id,
            'points_balance' => '10.000',
        ]);
        $this->assertDatabaseCount('loyalty_transactions', 1);

        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier, 'sanctum')
            ->getJson("/api/pos/customers/{$customer->id}/loyalty")
            ->assertOk()
            ->assertJsonPath('data.is_enabled', false)
            ->assertJsonPath('data.points_balance', '10.000')
            ->assertJsonMissingPath('data.transactions');
        $this->getJson("/api/customers/{$customer->id}/loyalty")
            ->assertForbidden();
        $this->postJson("/api/customers/{$customer->id}/loyalty/adjustments", [
            'points' => '1.000',
            'reason' => 'Unauthorized adjustment',
        ])->assertForbidden();
    }

    public function test_pos_redemption_is_a_tender_and_refunds_restore_points_without_overpaying_cash(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'sanctum');
        $customer = Customer::create([
            'name' => 'Redemption test customer',
            'phone' => '0240000002',
            'is_active' => true,
        ]);
        $this->patchJson('/api/loyalty/program', [
            'is_enabled' => true,
            'points_per_base_currency' => '1.000',
            'redemption_points_per_base_currency' => '10.000',
        ])->assertOk();
        $this->postJson("/api/customers/{$customer->id}/loyalty/adjustments", [
            'points' => '100.000',
            'reason' => 'Redemption test opening balance',
        ])->assertCreated();
        $product = $this->product(stock: 10, price: '10.00');

        $sale = $this->postJson('/api/sales', [
            'customer_id' => $customer->id,
            'payment_method' => 'cash',
            'points_to_redeem' => '50.000',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertCreated()
            ->assertJsonPath('data.total', '20.00')
            ->assertJsonPath('data.payment_method', 'split')
            ->assertJsonCount(2, 'data.payments')
            ->json('data');

        $this->assertDatabaseHas('sale_payments', [
            'sale_id' => $sale['id'],
            'method' => 'cash',
            'amount' => '15.00',
        ]);
        $this->assertDatabaseHas('sale_payments', [
            'sale_id' => $sale['id'],
            'method' => 'loyalty_redemption',
            'amount' => '5.00',
        ]);
        $this->assertDatabaseHas('accounting_posting_events', [
            'source_type' => Sale::class,
            'source_id' => $sale['id'],
        ]);
        $postingEvent = AccountingPostingEvent::query()
            ->where('source_type', Sale::class)
            ->where('source_id', $sale['id'])
            ->firstOrFail();
        $this->assertSame('5.00', $postingEvent->amounts['payment_loyalty_redemption']);

        $saleReturn = $this->postJson("/api/sales/{$sale['id']}/returns", [
            'reason' => 'damaged',
            'refund_method' => 'cash',
            'items' => [[
                'sale_item_id' => $sale['items'][0]['id'],
                'quantity' => 1,
                'restock' => true,
            ]],
        ])->assertCreated()->json('data');
        $this->assertCount(2, $saleReturn['refunds']);
        $this->assertDatabaseHas('refunds', [
            'sale_return_id' => $saleReturn['id'],
            'method' => 'cash',
            'amount' => '7.50',
        ]);
        $this->assertDatabaseHas('refunds', [
            'sale_return_id' => $saleReturn['id'],
            'method' => 'loyalty_points',
            'amount' => '2.50',
        ]);

        foreach ($saleReturn['refunds'] as $refund) {
            $this->postJson("/api/refunds/{$refund['id']}/complete")->assertOk();
        }
        $this->getJson("/api/customers/{$customer->id}/loyalty")
            ->assertOk()
            ->assertJsonPath('data.account.points_balance', '85.000');

        $secondReturn = $this->postJson("/api/sales/{$sale['id']}/returns", [
            'reason' => 'damaged',
            'refund_method' => 'cash',
            'items' => [[
                'sale_item_id' => $sale['items'][0]['id'],
                'quantity' => 1,
                'restock' => true,
            ]],
        ])->assertCreated()->json('data');
        $this->assertDatabaseHas('refunds', [
            'sale_return_id' => $secondReturn['id'],
            'method' => 'cash',
            'amount' => '7.50',
        ]);
        $this->assertDatabaseHas('refunds', [
            'sale_return_id' => $secondReturn['id'],
            'method' => 'loyalty_points',
            'amount' => '2.50',
        ]);
        foreach ($secondReturn['refunds'] as $refund) {
            $this->postJson("/api/refunds/{$refund['id']}/complete")->assertOk();
        }

        $this->getJson("/api/customers/{$customer->id}/loyalty")
            ->assertOk()
            ->assertJsonPath('data.account.points_balance', '100.000');
        $this->assertDatabaseHas('sales', [
            'id' => $sale['id'],
            'status' => 'refunded',
        ]);
    }

    public function test_pos_holds_are_private_do_not_reserve_stock_and_checkout_once(): void
    {
        $product = $this->product(stock: 10, price: '8.00');
        $cashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/cashier-shifts', ['opening_float' => '0.00'])
            ->assertCreated();

        $hold = $this->postJson('/api/pos/holds', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'note' => 'Customer will return shortly',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'held')
            ->assertJsonPath('data.items.0.product_id', $product->id)
            ->json('data');

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
        $otherCashier = User::factory()->create(['role' => 'cashier']);
        $this->actingAs($otherCashier, 'sanctum')
            ->getJson("/api/pos/holds/{$hold['id']}")
            ->assertForbidden();

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/sales', [
                'pos_hold_id' => $hold['id'],
                'payment_method' => 'cash',
            ])->assertCreated()
            ->assertJsonPath('data.total', '16.00')
            ->assertJsonCount(1, 'data.items');

        $this->assertDatabaseHas('pos_holds', [
            'id' => $hold['id'],
            'status' => 'completed',
        ]);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseCount('inventory_movements', 1);
        $this->postJson('/api/sales', [
            'pos_hold_id' => $hold['id'],
            'payment_method' => 'cash',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('pos_hold_id');
        $this->assertDatabaseCount('sales', 1);

        $cancelledHold = $this->postJson('/api/pos/holds', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated()->json('data');
        $this->postJson("/api/pos/holds/{$cancelledHold['id']}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->postJson('/api/sales', [
            'pos_hold_id' => $cancelledHold['id'],
            'payment_method' => 'cash',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('pos_hold_id');
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_accountant_can_generate_approve_and_pay_configured_payroll(): void
    {
        $creator = User::factory()->create(['role' => 'accountant']);
        $employee = User::factory()->create(['name' => 'Payroll Employee']);
        EmployeeProfile::create([
            'user_id' => $employee->id,
            'employee_number' => 'PAY-'.fake()->unique()->numerify('####'),
            'base_salary' => '1000.00',
            'salary_currency' => 'GHS',
            'pay_frequency' => 'monthly',
            'hire_date' => now()->subYear()->toDateString(),
        ]);
        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/employees/{$employee->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.base_salary')
            ->assertJsonMissingPath('data.salary_currency');
        $this->actingAs($creator, 'sanctum')
            ->postJson('/api/hr/payroll/rules', [
                'code' => 'invalid-percent',
                'name' => 'Invalid rate',
                'category' => 'employee_deduction',
                'calculation_type' => 'percentage',
                'amount' => '101.0000',
            ])->assertUnprocessable()
            ->assertJsonValidationErrors('amount');
        $this->postJson('/api/hr/payroll/rules', [
            'code' => 'employer-contribution',
            'name' => 'Employer contribution',
            'category' => 'employer_contribution',
            'calculation_type' => 'percentage',
            'amount' => '10.0000',
            'basis' => 'gross',
        ])->assertCreated();
        $this->postJson('/api/hr/payroll/rules', [
            'code' => 'income-tax',
            'name' => 'Configured income tax',
            'category' => 'employee_deduction',
            'calculation_type' => 'percentage',
            'amount' => '5.0000',
            'basis' => 'gross',
        ])->assertCreated();

        $accounts = [];
        foreach ([
            ['PAY-SALARY', 'Salary expense', 'expense'],
            ['PAY-TAX', 'Employee deductions payable', 'liability'],
            ['PAY-BANK', 'Payroll bank', 'asset'],
            ['PAY-EMPLOYER-EXP', 'Employer contribution expense', 'expense'],
            ['PAY-EMPLOYER-PAYABLE', 'Employer contribution payable', 'liability'],
        ] as [$code, $name, $type]) {
            $accounts[$code] = $this->postJson('/api/accounting/accounts', [
                'code' => $code,
                'name' => $name,
                'type' => $type,
            ])->assertCreated()->json('data.id');
        }
        $this->postJson('/api/accounting/periods', [
            'name' => 'Payroll test period',
            'starts_on' => now()->startOfMonth()->toDateString(),
            'ends_on' => now()->endOfMonth()->toDateString(),
        ])->assertCreated();
        foreach ([
            ['payroll_gross', 'debit', $accounts['PAY-SALARY']],
            ['payroll_employee_deductions', 'credit', $accounts['PAY-TAX']],
            ['payroll_net_paid', 'credit', $accounts['PAY-BANK']],
            ['payroll_employer_contributions_expense', 'debit', $accounts['PAY-EMPLOYER-EXP']],
            ['payroll_employer_contribution_payable', 'credit', $accounts['PAY-EMPLOYER-PAYABLE']],
        ] as [$amountKey, $side, $accountId]) {
            $this->postJson('/api/accounting/posting-rules', [
                'event_key' => 'payroll_paid',
                'amount_key' => $amountKey,
                'side' => $side,
                'ledger_account_id' => $accountId,
            ])->assertCreated();
        }

        $run = $this->postJson('/api/hr/payroll/runs', [
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'pay_date' => now()->toDateString(),
            'frequency' => 'monthly',
            'adjustments' => [[
                'employee_profile_id' => $employee->employeeProfile->id,
                'earnings' => [['name' => 'Performance bonus', 'amount' => '100.00']],
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.currency_code', 'GHS')
            ->assertJsonPath('data.items.0.gross_pay', '1100.00')
            ->assertJsonPath('data.items.0.total_deductions', '55.00')
            ->assertJsonPath('data.items.0.total_employer_contributions', '110.00')
            ->assertJsonPath('data.items.0.net_pay', '1045.00')
            ->json('data');

        $this->postJson("/api/hr/payroll/runs/{$run['id']}/approve")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('run');
        $approver = User::factory()->create(['role' => 'accountant']);
        $this->actingAs($approver, 'sanctum')
            ->postJson("/api/hr/payroll/runs/{$run['id']}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $item = $run['items'][0];
        $this->postJson("/api/hr/payroll/runs/{$run['id']}/pay", [
            'payments' => [[
                'payroll_run_item_id' => $item['id'],
                'method' => 'bank_transfer',
                'reference' => 'PAY-TRANSFER-1001',
                'currency_code' => 'GHS',
                'amount' => '1045.00',
            ]],
        ])->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.items.0.payout.amount_base', '1045.00')
            ->assertJsonPath('meta.accounting_posting_event.status', 'posted')
            ->assertJsonPath('meta.accounting_posting_event.journal_entry.status', 'posted');
    }

    public function test_accounting_journals_balance_post_reverse_and_obey_fiscal_period_locks(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $account = $this->postJson('/api/accounting/accounts', [
            'code' => '1000-'.fake()->unique()->numerify('###'),
            'name' => 'Cash at bank',
            'type' => 'asset',
        ])->assertCreated()->json('data');
        $revenue = $this->postJson('/api/accounting/accounts', [
            'code' => '4000-'.fake()->unique()->numerify('###'),
            'name' => 'Retail revenue',
            'type' => 'income',
        ])->assertCreated()->json('data');

        $today = today()->toDateString();
        $period = $this->postJson('/api/accounting/periods', [
            'name' => 'FY '.today()->year,
            'starts_on' => today()->startOfYear()->toDateString(),
            'ends_on' => today()->endOfYear()->toDateString(),
        ])->assertCreated()->json('data');
        $payload = [
            'fiscal_period_id' => $period['id'],
            'entry_date' => $today,
            'description' => 'Opening bank balance',
            'lines' => [
                ['ledger_account_id' => $account['id'], 'debit' => '100.00', 'credit' => '0.00'],
                ['ledger_account_id' => $revenue['id'], 'debit' => '0.00', 'credit' => '100.00'],
            ],
        ];

        $this->postJson('/api/accounting/journals', [
            ...$payload,
            'lines' => [
                ['ledger_account_id' => $account['id'], 'debit' => '100.00', 'credit' => '0.00'],
                ['ledger_account_id' => $revenue['id'], 'debit' => '0.00', 'credit' => '99.00'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('lines');

        $entry = $this->withHeader('Idempotency-Key', 'manual-journal-1')
            ->postJson('/api/accounting/journals', $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->json('data');
        $this->withHeader('Idempotency-Key', 'manual-journal-1')
            ->postJson('/api/accounting/journals', $payload)
            ->assertOk()
            ->assertJsonPath('data.id', $entry['id']);
        $this->withHeader('Idempotency-Key', 'manual-journal-1')
            ->postJson('/api/accounting/journals', [
                ...$payload,
                'description' => 'Different payload',
            ])->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');

        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $this->postJson("/api/accounting/journals/{$entry['id']}/post", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'posted');
        $trialBalance = $this->getJson('/api/accounting/reports/trial-balance?as_of='.$today)
            ->assertOk()
            ->json('data');
        $this->assertSame('100.00', $trialBalance['total_debit']);
        $this->assertSame('100.00', $trialBalance['total_credit']);
        $this->getJson('/api/accounting/reports/income-statement?from='.$today.'&to='.$today)
            ->assertOk()
            ->assertJsonPath('data.net_income', '100.00');
        $this->postJson('/api/accounting/budgets', [
            'fiscal_period_id' => $period['id'],
            'ledger_account_id' => $revenue['id'],
            'amount' => '200.00',
        ])->assertCreated();
        $this->getJson('/api/accounting/reports/budget-vs-actual?fiscal_period_id='.$period['id'])
            ->assertOk()
            ->assertJsonPath('data.accounts.0.actual', '100.00')
            ->assertJsonPath('data.accounts.0.variance', '-100.00');
        $this->getJson('/api/accounting/reports/balance-sheet?as_of='.$today)
            ->assertOk()
            ->assertJsonPath('data.assets', '100.00')
            ->assertJsonPath('data.liabilities_and_equity', '100.00');
        $this->getJson('/api/accounting/reports/general-ledger?ledger_account_id='.$account['id'].'&from='.$today.'&to='.$today)
            ->assertOk()
            ->assertJsonPath('data.entries.data.0.balance', '100.00');

        $reversal = $this->postJson("/api/accounting/journals/{$entry['id']}/reverse", [
            'entry_date' => $today,
        ])->assertCreated()
            ->assertJsonPath('data.reversal_of_id', $entry['id'])
            ->json('data');
        $this->assertSame('100.00', $reversal['lines'][0]['credit']);
        $this->postJson("/api/accounting/journals/{$entry['id']}/reverse", [
            'entry_date' => $today,
        ])->assertUnprocessable()->assertJsonValidationErrors('journal_entry');

        $balancedTrialBalance = $this->getJson('/api/accounting/reports/trial-balance?as_of='.$today)
            ->assertOk()
            ->json('data');
        $this->assertSame('200.00', $balancedTrialBalance['total_debit']);
        $this->assertSame('200.00', $balancedTrialBalance['total_credit']);
        $this->assertSame(
            '0.00',
            collect($balancedTrialBalance['accounts'])->firstWhere('ledger_account_id', $account['id'])['balance'],
        );
        $this->getJson('/api/accounting/reports/balance-sheet?as_of='.$today)
            ->assertOk()
            ->assertJsonPath('data.assets', '0.00')
            ->assertJsonPath('data.liabilities_and_equity', '0.00');
        $this->postJson("/api/accounting/periods/{$period['id']}/close", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');

        $this->withHeader('Idempotency-Key', 'journal-after-period-close')
            ->postJson('/api/accounting/journals', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('entry_date');
    }

    public function test_paid_pos_sales_are_posted_when_rules_are_configured_and_pending_events_are_visible(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']), 'sanctum');
        $cashAccount = $this->postJson('/api/accounting/accounts', [
            'code' => 'CASH-'.fake()->unique()->numerify('###'),
            'name' => 'POS cash',
            'type' => 'asset',
        ])->assertCreated()->json('data');
        $revenueAccount = $this->postJson('/api/accounting/accounts', [
            'code' => 'REV-'.fake()->unique()->numerify('###'),
            'name' => 'Product sales',
            'type' => 'income',
        ])->assertCreated()->json('data');
        $this->postJson('/api/accounting/periods', [
            'name' => 'Sales FY '.today()->year,
            'starts_on' => today()->startOfYear()->toDateString(),
            'ends_on' => today()->endOfYear()->toDateString(),
        ])->assertCreated();

        $product = $this->product(stock: 10, price: '7.50');
        $pendingSale = $this->postJson('/api/sales', [
            'payment_method' => 'cash',
            'items' => [['product_id' => $product->id, 'quantity' => '1.000']],
        ])->assertCreated()->json('data');
        $pendingEvent = AccountingPostingEvent::where('source_type', Sale::class)
            ->where('source_id', $pendingSale['id'])
            ->firstOrFail();
        $this->assertSame('pending', $pendingEvent->status);
        $this->assertNotEmpty($pendingEvent->last_error);
        $this->getJson('/api/accounting/posting-events?status=pending')
            ->assertOk()
            ->assertJsonPath('data.data.0.status', 'pending');

        $this->postJson('/api/accounting/posting-rules', [
            'amount_key' => 'payment_cash',
            'side' => 'debit',
            'ledger_account_id' => $cashAccount['id'],
        ])->assertCreated();
        $this->postJson('/api/accounting/posting-rules', [
            'amount_key' => 'sales_subtotal',
            'side' => 'credit',
            'ledger_account_id' => $revenueAccount['id'],
        ])->assertCreated();
        $inventoryAccount = $this->postJson('/api/accounting/accounts', [
            'code' => 'INV-'.fake()->unique()->numerify('###'),
            'name' => 'Inventory on hand',
            'type' => 'asset',
        ])->assertCreated()->json('data');
        $costAccount = $this->postJson('/api/accounting/accounts', [
            'code' => 'COGS-'.fake()->unique()->numerify('###'),
            'name' => 'Cost of goods sold',
            'type' => 'expense',
        ])->assertCreated()->json('data');
        $this->postJson('/api/accounting/posting-rules', [
            'amount_key' => 'cost_of_goods_sold',
            'side' => 'debit',
            'ledger_account_id' => $costAccount['id'],
        ])->assertCreated();
        $this->postJson('/api/accounting/posting-rules', [
            'amount_key' => 'inventory_asset',
            'side' => 'credit',
            'ledger_account_id' => $inventoryAccount['id'],
        ])->assertCreated();
        $this->postJson("/api/accounting/posting-events/{$pendingEvent->id}/retry", [])
            ->assertOk()
            ->assertJsonPath('data.status', 'posted');

        $sale = $this->postJson('/api/sales', [
            'payment_method' => 'cash',
            'items' => [['product_id' => $product->id, 'quantity' => '2.000']],
        ])->assertCreated()->json('data');
        $event = AccountingPostingEvent::where('source_type', Sale::class)
            ->where('source_id', $sale['id'])
            ->firstOrFail();
        $this->assertSame('posted', $event->status);
        $this->assertDatabaseHas('journal_entries', [
            'id' => $event->journal_entry_id,
            'status' => 'posted',
            'source_type' => AccountingPostingEvent::class,
        ]);
        $this->assertEquals(25.0, (float) $event->journalEntry->lines()->sum('debit'));
        $this->assertEquals(25.0, (float) $event->journalEntry->lines()->sum('credit'));
    }

    private function product(float $stock = 10, string $price = '10.00'): Product
    {
        return Product::create([
            'name' => 'Test provisions',
            'sku' => 'SKU-'.fake()->unique()->numerify('######'),
            'unit' => 'each',
            'price' => $price,
            'cost_price' => '5.00',
            'stock' => $stock,
            'reorder_level' => 1,
            'is_active' => true,
        ]);
    }
}
