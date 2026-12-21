<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\DeliveryMethod;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneRate;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\ProviderIntegration;
use App\Models\Sale;
use App\Models\StoreLocation;
use App\Models\TaxRate;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StoreApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.marketplace.key' => 'marketplace-test-key']);
        $this->seed(RbacSeeder::class);
        $this->createPrimaryLocation();
    }

    public function test_storefront_checkout_persists_coupon_and_customer_and_taxes_discounted_amount(): void
    {
        $product = $this->product();
        $taxRate = TaxRate::create([
            'name' => 'Retail VAT',
            'code' => 'VAT-'.fake()->unique()->numerify('###'),
            'rate' => '10.000',
            'is_active' => true,
        ]);
        $product->taxRates()->attach($taxRate);
        $coupon = Coupon::create([
            'code' => 'SAVE-TWO',
            'name' => 'Save on each item',
            'type' => 'fixed_product',
            'value' => '2.00',
            'maximum_discount_amount' => '3.00',
            'usage_limit' => 2,
            'usage_limit_per_customer' => 1,
            'is_active' => true,
        ]);

        $trackingToken = $this->checkoutWithCoupon('SAVE-TWO', 'shopper@example.test');
        $sale = Sale::query()->where('tracking_token', $trackingToken)->firstOrFail();

        $this->assertSame('20.00', $sale->subtotal);
        $this->assertEquals(3.00, (float) $sale->discount_total);
        $this->assertEquals(1.70, (float) $sale->tax_total);
        $this->assertEquals(18.70, (float) $sale->total);
        $this->assertSame($coupon->id, $sale->coupon_id);
        $this->assertSame('shopper@example.test', $sale->customer_email);
        $this->assertDatabaseHas('sale_addresses', [
            'sale_id' => $sale->id,
            'address_type' => 'billing',
            'email' => 'shopper@example.test',
        ]);

        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/sales/{$sale->id}/mark-paid", ['payment_method' => 'mobile_money'])
            ->assertOk();
        $this->assertDatabaseHas('coupon_redemptions', [
            'coupon_id' => $coupon->id,
            'customer_id' => $sale->customer_id,
            'sale_id' => $sale->id,
            'discount_amount' => '3.00',
        ]);

        $this->checkoutWithCoupon('save-two', 'shopper@example.test', false)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $secondTrackingToken = $this->checkoutWithCoupon('save-two', 'second-shopper@example.test');
        $secondSale = Sale::query()->where('tracking_token', $secondTrackingToken)->firstOrFail();
        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/sales/{$secondSale->id}/mark-paid", ['payment_method' => 'card'])
            ->assertOk();

        $this->checkoutWithCoupon('save-two', 'third-shopper@example.test', false, true)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');

        $this->assertSame(2, CouponRedemption::query()->where('coupon_id', $coupon->id)->count());
    }

    public function test_provider_payment_records_coupon_once_and_flags_a_late_payment_over_the_limit(): void
    {
        $this->product();
        Coupon::create([
            'code' => 'ONE-USE',
            'name' => 'One use coupon',
            'type' => 'percent',
            'value' => '10.00',
            'usage_limit' => 1,
            'is_active' => true,
        ]);
        $firstToken = $this->checkoutWithCoupon('one-use', 'first-shopper@example.test');
        $secondToken = $this->checkoutWithCoupon('one-use', 'second-shopper@example.test');
        $integration = ProviderIntegration::create([
            'code' => 'storefront-paystack',
            'name' => 'Storefront Paystack',
            'category' => 'payment',
            'driver' => 'paystack',
            'credentials' => ['secret_key' => 'sk_test_private'],
            'configuration' => ['currency' => 'GHS'],
            'is_enabled' => true,
            'is_default' => true,
        ]);
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::sequence()
                ->push([
                    'status' => true,
                    'data' => [
                        'authorization_url' => 'https://checkout.paystack.com/first',
                        'reference' => 'RPSTOREFRONTREFERENCE1',
                    ],
                ])
                ->push([
                    'status' => true,
                    'data' => [
                        'authorization_url' => 'https://checkout.paystack.com/second',
                        'reference' => 'RPSTOREFRONTREFERENCE2',
                    ],
                ]),
            'https://api.paystack.co/transaction/verify/*' => function (HttpRequest $request) {
                $reference = basename((string) parse_url($request->url(), PHP_URL_PATH));

                return Http::response([
                    'status' => true,
                    'data' => [
                        'reference' => $reference,
                        'status' => 'success',
                        'amount' => 1800,
                        'currency' => 'GHS',
                    ],
                ]);
            },
        ]);

        foreach ([$firstToken, $secondToken] as $token) {
            $this->withHeader('X-Marketplace-Key', 'marketplace-test-key')
                ->postJson("/api/marketplace/orders/{$token}/payment", [])
                ->assertCreated();
        }

        $firstSale = Sale::query()->where('tracking_token', $firstToken)->firstOrFail();
        $secondSale = Sale::query()->where('tracking_token', $secondToken)->firstOrFail();
        $firstTransaction = PaymentTransaction::query()
            ->where('sale_id', $firstSale->id)
            ->firstOrFail();
        $secondTransaction = PaymentTransaction::query()
            ->where('sale_id', $secondSale->id)
            ->firstOrFail();

        $this->confirmPaystackPayment('storefront-paystack', $firstTransaction->provider_reference);
        $this->assertSame(
            'paid',
            $firstTransaction->refresh()->status,
            json_encode($firstTransaction->provider_payload),
        );
        $this->assertSame('paid', $firstSale->refresh()->status);

        $this->confirmPaystackPayment('storefront-paystack', $secondTransaction->provider_reference);
        $this->assertSame('pending', $secondSale->refresh()->status);
        $this->assertSame('needs_review', $secondTransaction->refresh()->status);
        $this->assertDatabaseHas('payment_transactions', [
            'sale_id' => $secondSale->id,
            'provider_integration_id' => $integration->id,
            'status' => 'needs_review',
        ]);
        $this->assertSame(1, CouponRedemption::query()->count());
        $this->assertSame(2, PaymentTransaction::query()->count());
    }

    public function test_storefront_shipping_matches_region_postcode_weight_and_free_delivery_and_resets_stale_rate(): void
    {
        $product = $this->product(weight: '2.000');
        $zone = DeliveryZone::create([
            'name' => 'Greater Accra',
            'code' => 'GA-'.fake()->unique()->numerify('###'),
            'regions' => ['Greater Accra'],
            'postal_codes' => ['GA-123'],
            'is_active' => true,
        ]);
        $method = DeliveryMethod::create([
            'name' => 'Mall delivery',
            'code' => 'mall-'.fake()->unique()->numerify('###'),
            'base_fee' => '2.50',
            'free_delivery_minimum' => '20.00',
            'is_active' => true,
        ]);
        $rate = DeliveryZoneRate::create([
            'delivery_zone_id' => $zone->id,
            'delivery_method_id' => $method->id,
            'minimum_weight' => '2.000',
            'maximum_weight' => '4.000',
            'fee' => '3.50',
        ]);
        $cartToken = $this->getJson('/api/store/v1/cart', ['X-Cart-Token' => ''])->assertOk()->json('data.cart_token');
        $headers = ['X-Cart-Token' => $cartToken];

        $this->withHeaders($headers)->postJson('/api/store/v1/cart/items', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertOk();
        $this->withHeaders($headers)->putJson('/api/store/v1/cart/customer', [
            'shipping_address' => [
                'state' => 'Greater Accra',
                'postcode' => 'GA-123',
                'country' => 'GH',
            ],
        ])->assertOk();

        $this->withHeaders($headers)->getJson('/api/store/v1/cart/shipping-rates')
            ->assertOk()
            ->assertJsonPath('data.0.zone_rate_id', $rate->id)
            ->assertJsonPath('data.0.fee', '6.00');
        $this->withHeaders($headers)->postJson('/api/store/v1/cart/shipping-rate', [
            'method_code' => $method->code,
            'zone_rate_id' => $rate->id,
        ])->assertOk()->assertJsonPath('data.totals.shipping_total', '6.00');

        $this->withHeaders($headers)->putJson('/api/store/v1/cart/items/'.$this->cartItemId($cartToken), [
            'quantity' => 2,
        ])->assertOk();
        $this->withHeaders($headers)->getJson('/api/store/v1/cart/shipping-rates')
            ->assertOk()
            ->assertJsonPath('data.0.fee', '0.00');
        $this->withHeaders($headers)->postJson('/api/store/v1/cart/shipping-rate', [
            'method_code' => $method->code,
            'zone_rate_id' => $rate->id,
        ])->assertOk()->assertJsonPath('data.totals.shipping_total', '0.00');

        $this->withHeaders($headers)->putJson('/api/store/v1/cart/customer', [
            'shipping_address' => [
                'state' => 'Greater Accra',
                'postcode' => 'WRONG',
                'country' => 'GH',
            ],
        ])->assertOk()
            ->assertJsonPath('data.shipping_method', null)
            ->assertJsonPath('data.totals.shipping_total', '0.00');
        $this->withHeaders($headers)->getJson('/api/store/v1/cart/shipping-rates')
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    public function test_expired_storefront_cart_token_cannot_be_used(): void
    {
        $cart = \App\Models\Cart::create([
            'session_token' => (string) \Illuminate\Support\Str::uuid(),
            'cart_token' => (string) \Illuminate\Support\Str::uuid(),
            'currency' => 'GHS',
            'status' => 'active',
            'expires_at' => now()->subMinute(),
        ]);

        $this->withHeader('X-Cart-Token', $cart->cart_token)
            ->getJson('/api/store/v1/cart')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cart');
    }

    public function test_storefront_applies_fixed_cart_discount_and_rejects_expired_coupons(): void
    {
        $product = $this->product();
        $expiredCoupon = Coupon::create([
            'code' => 'EXPIRED',
            'name' => 'Expired coupon',
            'type' => 'fixed_cart',
            'value' => '3.00',
            'ends_at' => now()->subDay(),
            'is_active' => true,
        ]);
        Coupon::create([
            'code' => 'CART-THREE',
            'name' => 'Three off the cart',
            'type' => 'fixed_cart',
            'value' => '3.00',
            'is_active' => true,
        ]);
        $cartToken = $this->getJson('/api/store/v1/cart', ['X-Cart-Token' => ''])
            ->assertOk()
            ->json('data.cart_token');
        $headers = ['X-Cart-Token' => $cartToken];

        $this->withHeaders($headers)->postJson('/api/store/v1/cart/items', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertOk();
        $this->withHeaders($headers)->postJson('/api/store/v1/cart/coupon', [
            'code' => $expiredCoupon->code,
        ])->assertUnprocessable()->assertJsonValidationErrors('code');

        $this->withHeaders($headers)->postJson('/api/store/v1/cart/coupon', [
            'code' => 'cart-three',
        ])->assertOk()
            ->assertJsonPath('data.totals.subtotal', '10.00')
            ->assertJsonPath('data.totals.discount_total', '3.00')
            ->assertJsonPath('data.totals.total', '7.00');
    }

    private function checkoutWithCoupon(
        string $couponCode,
        string $email,
        bool $expectSuccess = true,
        bool $expectCouponRejected = false,
    ): string|\Illuminate\Testing\TestResponse
    {
        $product = Product::query()->firstOrFail();
        $cartToken = $this->getJson('/api/store/v1/cart', ['X-Cart-Token' => ''])->assertOk()->json('data.cart_token');
        $headers = ['X-Cart-Token' => $cartToken];

        $this->withHeaders($headers)->postJson('/api/store/v1/cart/items', [
            'product_id' => $product->id,
            'quantity' => 2,
        ])->assertOk();
        $this->withHeaders($headers)->putJson('/api/store/v1/cart/customer', [
            'billing_address' => [
                'first_name' => 'Store',
                'last_name' => 'Shopper',
                'email' => $email,
                'address_line_1' => '1 Market Road',
                'city' => 'Accra',
                'country' => 'GH',
            ],
        ])->assertOk();
        $couponResponse = $this->withHeaders($headers)->postJson('/api/store/v1/cart/coupon', [
            'code' => $couponCode,
        ]);
        if ($expectCouponRejected) {
            return $couponResponse;
        }
        $couponResponse->assertOk();

        $checkout = $this->withHeaders($headers)->postJson('/api/store/v1/checkout');
        if (! $expectSuccess) {
            return $checkout;
        }

        $checkout->assertCreated();

        return $checkout->json('data.tracking_token');
    }

    private function cartItemId(string $cartToken): int
    {
        $cart = \App\Models\Cart::query()->where('cart_token', $cartToken)->firstOrFail();

        return (int) $cart->items()->value('id');
    }

    private function confirmPaystackPayment(string $integrationCode, string $reference): void
    {
        $payload = json_encode([
            'event' => 'charge.success',
            'data' => ['reference' => $reference],
        ], JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha512', $payload, 'sk_test_private');

        $this->call(
            'POST',
            "/api/webhooks/payments/paystack/{$integrationCode}",
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => $signature],
            $payload,
        )->assertNoContent();
    }

    private function createPrimaryLocation(): void
    {
        StoreLocation::create([
            'code' => 'MAIN-'.fake()->unique()->numerify('###'),
            'name' => 'Main store',
            'location_type' => 'shop',
            'currency' => 'GHS',
            'is_primary' => true,
            'is_active' => true,
        ]);
    }

    private function product(string $weight = '1.000'): Product
    {
        return Product::create([
            'name' => 'Store API provisions',
            'sku' => 'STORE-'.fake()->unique()->numerify('######'),
            'unit' => 'each',
            'price' => '10.00',
            'cost_price' => '5.00',
            'stock' => '10.000',
            'reorder_level' => 1,
            'weight' => $weight,
            'is_active' => true,
        ]);
    }
}
