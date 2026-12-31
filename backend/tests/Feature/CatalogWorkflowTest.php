<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductReview;
use App\Models\ProviderIntegration;
use App\Models\SalesChannel;
use App\Models\StoreLocation;
use App\Models\TaxRate;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
    }

    public function test_staff_can_create_taxonomies_product_images_and_moderate_reviews(): void
    {
        Storage::fake('public');
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');

        $brand = $this->postJson('/api/catalog/brands', ['name' => 'North Star'])
            ->assertCreated()
            ->json('data');
        $category = $this->postJson('/api/catalog/categories', ['name' => 'Pantry goods'])
            ->assertCreated()
            ->json('data');
        $tag = $this->postJson('/api/catalog/tags', ['name' => 'Popular'])
            ->assertCreated()
            ->json('data');
        $brandLogoUrl = $this->post("/api/catalog/brands/{$brand['id']}/logo", [
            'file' => UploadedFile::fake()->image('brand.png'),
        ], ['Accept' => 'application/json'])->assertOk()
            ->json('data.logo_url');
        $categoryImageUrl = $this->post("/api/catalog/categories/{$category['id']}/image", [
            'file' => UploadedFile::fake()->image('category.png'),
        ], ['Accept' => 'application/json'])->assertOk()
            ->json('data.image_url');
        $this->assertNotEmpty($brandLogoUrl);
        $this->assertNotEmpty($categoryImageUrl);

        $product = $this->postJson('/api/products', [
            'name' => 'Rice',
            'sku' => 'RICE-001',
            'unit' => 'bag',
            'price' => '20.00',
            'brand_id' => $brand['id'],
            'category_ids' => [$category['id']],
            'tag_ids' => [$tag['id']],
        ])->assertCreated()
            ->assertJsonPath('data.brand.id', $brand['id'])
            ->assertJsonPath('data.categories.0.id', $category['id'])
            ->assertJsonPath('data.tags.0.id', $tag['id'])
            ->json('data');

        $this->post("/api/products/{$product['id']}/media", [
            'files' => [UploadedFile::fake()->image('rice.png')],
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.0.media_type', 'image');
        $this->assertDatabaseHas('product_media', ['product_id' => $product['id']]);
        $this->assertDatabaseHas('category_product', [
            'product_id' => $product['id'],
            'category_id' => $category['id'],
        ]);
        $this->assertDatabaseHas('product_tag', [
            'product_id' => $product['id'],
            'product_tag_id' => $tag['id'],
        ]);
        $this->postJson("/api/store/v1/products/{$product['id']}/reviews", [
            'reviewer_name' => 'Store customer',
            'rating' => 4,
            'title' => 'Good value',
            'body' => 'I would buy this again.',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending');
        $this->getJson("/api/store/v1/products/{$product['id']}/reviews")
            ->assertOk()
            ->assertJsonPath('data.review_count', 0);

        $review = ProductReview::create([
            'product_id' => $product['id'],
            'rating' => 5,
            'title' => 'Fresh stock',
            'body' => 'Good quality.',
            'status' => 'pending',
        ]);
        $this->getJson('/api/admin/product-reviews?status=pending')
            ->assertOk()
            ->assertJsonFragment(['id' => $review->id, 'title' => 'Fresh stock']);
        $this->patchJson("/api/admin/product-reviews/{$review->id}/moderate", ['status' => 'approved'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
        $this->getJson("/api/store/v1/products/{$product['id']}/reviews")
            ->assertOk()
            ->assertJsonPath('data.review_count', 1)
            ->assertJsonPath('data.average_rating', 5);
    }

    public function test_staff_can_filter_products_and_mark_a_product_as_featured(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');

        $category = $this->postJson('/api/catalog/categories', ['name' => 'Health'])
            ->assertCreated()
            ->json('data');
        $brand = $this->postJson('/api/catalog/brands', ['name' => 'Acme'])
            ->assertCreated()
            ->json('data');
        $matchingProduct = $this->postJson('/api/products', [
            'name' => 'Vitamin C',
            'sku' => 'VIT-C-001',
            'unit' => 'bottle',
            'price' => '25.00',
            'brand_id' => $brand['id'],
            'category_ids' => [$category['id']],
        ])->assertCreated()->json('data');
        $this->postJson('/api/products', [
            'name' => 'Hand soap',
            'sku' => 'SOAP-001',
            'unit' => 'bottle',
            'price' => '10.00',
        ])->assertCreated();

        Product::query()->whereKey($matchingProduct['id'])->update([
            'product_type' => 'variable',
            'stock_status' => 'outofstock',
        ]);

        $this->getJson("/api/products?active_only=false&category_id={$category['id']}&brand_id={$brand['id']}&product_type=variable&stock_status=outofstock")
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $matchingProduct['id']);

        $inactiveProduct = Product::query()->where('sku', 'SOAP-001')->firstOrFail();
        $inactiveProduct->update(['is_active' => false]);

        $this->getJson('/api/products?is_active=0')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $inactiveProduct->id);

        $this->getJson('/api/products?is_active=1')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $matchingProduct['id']);

        $this->getJson('/api/products?active_only=false&is_active=invalid')
            ->assertUnprocessable();

        $this->patchJson("/api/products/{$matchingProduct['id']}", ['is_featured' => true])
            ->assertOk()
            ->assertJsonPath('data.is_featured', true);
    }

    public function test_channel_api_can_sync_product_taxonomies_and_staff_can_register_webhooks(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);
        $location = StoreLocation::create([
            'code' => 'api-shop',
            'name' => 'API shop',
            'location_type' => 'shop',
            'currency' => 'GHS',
            'is_primary' => false,
            'is_active' => true,
        ]);
        $channel = SalesChannel::create([
            'code' => 'storefront',
            'name' => 'Storefront',
            'channel_type' => 'storefront',
            'store_location_id' => $location->id,
            'currency' => 'GHS',
            'stock_allocation_rule' => 'single_location',
            'safety_stock' => '0.000',
            'is_sandbox' => true,
            'is_active' => true,
        ]);

        $this->actingAs($admin, 'sanctum');
        $client = $this->postJson("/api/admin/sales-channels/{$channel->id}/clients", [
            'name' => 'Catalog sync',
            'scopes' => ['catalog:read', 'catalog:write'],
        ])->assertCreated()
            ->json('data');
        $headers = [
            'X-API-Key-Id' => $client['client']['key_id'],
            'X-API-Key-Secret' => $client['secret'],
        ];
        $this->postJson('/api/integration/v1/products/batch', [
            'create' => [[
                'name' => 'Tomato paste',
                'sku' => 'TOMATO-001',
                'brand' => 'Harvest',
                'categories' => ['Canned foods'],
                'tags' => ['Imported'],
                'regular_price' => '3.50',
            ]],
        ], $headers)->assertOk()
            ->assertJsonPath('data.created.0.sku', 'TOMATO-001');

        $product = Product::query()->where('sku', 'TOMATO-001')->firstOrFail();
        $this->assertSame('Harvest', $product->brand->name);
        $this->assertSame('Canned foods', $product->categories->first()->name);
        $this->assertSame('Imported', $product->tags->first()->name);
        $this->getJson('/api/integration/v1/products', $headers)
            ->assertOk()
            ->assertJsonPath('data.data.0.brand.name', 'Harvest')
            ->assertJsonPath('data.data.0.categories.0.name', 'Canned foods')
            ->assertJsonPath('data.data.0.tags.0.name', 'Imported');
        $this->getJson('/api/integration/v1/categories', $headers)
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Canned foods');
        $this->getJson('/api/integration/v1/brands', $headers)
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Harvest');
        $this->getJson('/api/integration/v1/tags', $headers)
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Imported');
        $this->post("/api/integration/v1/products/{$product->id}/media", [
            'files' => [UploadedFile::fake()->image('tomato.png')],
        ], $headers + ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.0.media_type', 'image');

        $this->postJson("/api/admin/sales-channels/{$channel->id}/webhooks", [
            'url' => 'https://hooks.example.test/retailpro',
            'event_types' => ['product.updated', 'order.created'],
        ])->assertCreated()
            ->assertJsonPath('data.subscription.url', 'https://hooks.example.test/retailpro')
            ->assertJsonStructure(['data' => ['secret', 'subscription' => ['id', 'event_types']]]);
    }

    public function test_woocommerce_csv_headers_create_product_taxonomies(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');
        $csv = UploadedFile::fake()->createWithContent(
            'woocommerce.csv',
            "Type,SKU,Name,Published,Regular price,Categories,Brands,Tags,Images\r\n".
            "simple,WOOCOM-001,Tea,1,2.50,\"Pantry > Tea\",\"Hill Farm\",\"Bestseller\",https://store.example.test/tea.jpg\r\n".
            "variation,WOOCOM-001-SMALL,Tea small,1,1.50,\"Pantry > Tea\",\"Hill Farm\",\"Bestseller\",\r\n",
        );

        $this->post('/api/products/import', ['file' => $csv, 'mode' => 'create'], ['Accept' => 'application/json'])
            ->assertAccepted()
            ->assertJsonPath('data.processed_rows', 1)
            ->assertJsonPath('data.failed_rows', 1)
            ->assertJsonPath('data.errors.0.row', 3);

        $product = Product::query()->where('sku', 'WOOCOM-001')->firstOrFail();
        $this->assertSame('publish', $product->status);
        $this->assertSame('Hill Farm', $product->brand->name);
        $this->assertSame('Tea', $product->primaryCategory->name);
        $this->assertSame('Pantry', $product->primaryCategory->parent->name);
        $this->assertSame('Bestseller', $product->tags->first()->name);
        $this->assertDatabaseCount('product_media', 0);
    }

    public function test_staff_can_add_tax_rates_to_all_products_without_removing_existing_rates(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');
        $vat = TaxRate::create(['name' => 'VAT', 'code' => 'VAT', 'rate' => '15.000']);
        $levy = TaxRate::create(['name' => 'Levy', 'code' => 'LEVY', 'rate' => '2.500']);
        $products = collect([
            Product::create(['name' => 'Rice', 'sku' => 'BULK-TAX-001', 'unit' => 'bag', 'price' => '20.00']),
            Product::create(['name' => 'Soap', 'sku' => 'BULK-TAX-002', 'unit' => 'each', 'price' => '5.00']),
            Product::create(['name' => 'Archived item', 'sku' => 'BULK-TAX-003', 'unit' => 'each', 'price' => '3.00', 'is_active' => false]),
        ]);
        $products->first()->taxRates()->attach($vat);

        $this->postJson('/api/products/bulk/tax-rates', ['tax_rate_ids' => [$levy->id]])
            ->assertOk()
            ->assertJsonPath('data.products_count', 3);

        foreach ($products as $product) {
            $this->assertDatabaseHas('product_tax_rate', [
                'product_id' => $product->id,
                'tax_rate_id' => $levy->id,
            ]);
        }
        $this->assertDatabaseHas('product_tax_rate', [
            'product_id' => $products->first()->id,
            'tax_rate_id' => $vat->id,
        ]);

        $this->postJson('/api/products/bulk/tax-rates', ['tax_rate_ids' => [$levy->id]])
            ->assertOk()
            ->assertJsonPath('data.products_count', 3);
        $this->assertDatabaseCount('product_tax_rate', 4);
    }

    public function test_pos_catalog_includes_the_primary_product_image_for_catalog_cards(): void
    {
        Storage::fake('public');
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');
        $location = StoreLocation::create([
            'code' => 'image-shop',
            'name' => 'Image shop',
            'location_type' => 'shop',
            'currency' => 'GHS',
            'is_primary' => true,
            'is_active' => true,
        ]);
        $product = Product::create([
            'name' => 'Wireless earbuds',
            'sku' => 'IMAGE-001',
            'unit' => 'each',
            'price' => '25.00',
        ]);
        $product->media()->create([
            'disk' => 'public',
            'path' => 'products/earbuds.jpg',
            'alt_text' => 'Black wireless earbuds',
            'media_type' => 'image',
            'sort_order' => 0,
        ]);

        $this->getJson("/api/pos/bootstrap?store_location_id={$location->id}")
            ->assertOk()
            ->assertJsonPath('data.products.0.name', 'Wireless earbuds')
            ->assertJsonPath('data.products.0.image.url', Storage::disk('public')->url('products/earbuds.jpg'))
            ->assertJsonPath('data.products.0.image.alt_text', 'Black wireless earbuds');
    }

    public function test_gemini_product_image_generation_returns_a_reviewable_preview(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');
        $product = Product::create([
            'name' => 'Wireless earbuds',
            'sku' => 'GEMINI-IMAGE-001',
            'unit' => 'each',
            'price' => '49.99',
            'description' => 'Wireless earbuds with a charging case.',
        ]);
        ProviderIntegration::create([
            'code' => 'gemini-primary',
            'name' => 'Google Gemini',
            'category' => 'ai',
            'driver' => 'gemini',
            'credentials' => ['api_key' => 'test-gemini-key'],
            'configuration' => ['image_model' => 'gemini-image-test'],
            'is_enabled' => true,
            'is_default' => true,
        ]);
        $image = UploadedFile::fake()->image('draft.png');
        $imageData = base64_encode(file_get_contents($image->getRealPath()));
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'output_image' => ['mime_type' => 'image/png', 'data' => $imageData],
            ]),
        ]);

        $this->postJson("/api/products/{$product->id}/generate-image", ['brief' => 'Soft natural light'])
            ->assertOk()
            ->assertJsonPath('data.mime_type', 'image/png')
            ->assertJsonPath('data.data', $imageData);

        $this->assertDatabaseCount('product_media', 0);
        Http::assertSent(fn ($request) => $request->hasHeader('x-goog-api-key', 'test-gemini-key')
            && $request->hasHeader('Api-Revision', '2026-05-20')
            && str_ends_with($request->url(), '/v1beta/interactions')
            && $request->data()['model'] === 'gemini-image-test'
            && str_contains($request->data()['input'], 'Wireless earbuds'));
    }

    public function test_reports_assistant_uses_only_approved_read_only_reports(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');
        $product = Product::create([
            'name' => 'Rice',
            'sku' => 'REPORT-IMAGE-001',
            'unit' => 'bag',
            'price' => '20.00',
            'stock' => '0.000',
            'reorder_level' => '1.000',
        ]);
        $product->media()->create([
            'disk' => 'public',
            'path' => 'products/report-rice.jpg',
            'media_type' => 'image',
            'sort_order' => 0,
        ]);
        ProviderIntegration::create([
            'code' => 'gemini-primary',
            'name' => 'Google Gemini',
            'category' => 'ai',
            'driver' => 'gemini',
            'credentials' => ['api_key' => 'test-gemini-key'],
            'configuration' => ['text_model' => 'gemini-text-test'],
            'is_enabled' => true,
            'is_default' => true,
        ]);
        Http::fakeSequence()
            ->push([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'functionCall' => ['name' => 'inventory_alerts', 'args' => (object) []],
                        ]],
                    ],
                ]],
            ])
            ->push([
                'candidates' => [[
                    'content' => ['parts' => [['text' => 'There are no low-stock or expiring items in the current report.']]],
                ]],
            ]);

        $this->postJson('/api/reports/assistant', ['question' => 'What inventory needs attention?'])
            ->assertOk()
            ->assertJsonPath('data.answer', 'There are no low-stock or expiring items in the current report.');

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->hasHeader('x-goog-api-key', 'test-gemini-key')
            && str_contains(json_encode($request->data()), 'functionDeclarations'));
        Http::assertSent(fn ($request) => str_contains(json_encode($request->data()), 'functionResponse')
            && str_contains(json_encode($request->data()), 'low_stock')
            && ! str_contains(json_encode($request->data()), 'report-rice.jpg'));
    }

    public function test_reports_assistant_defaults_sales_queries_to_current_month(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');
        ProviderIntegration::create([
            'code' => 'gemini-primary',
            'name' => 'Google Gemini',
            'category' => 'ai',
            'driver' => 'gemini',
            'credentials' => ['api_key' => 'test-gemini-key'],
            'configuration' => ['text_model' => 'gemini-text-test'],
            'is_enabled' => true,
            'is_default' => true,
        ]);
        Http::fakeSequence()
            ->push([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'functionCall' => ['name' => 'sales_report', 'args' => (object) []],
                        ]],
                    ],
                ]],
            ])
            ->push([
                'candidates' => [[
                    'content' => ['parts' => [['text' => 'Sales report for this month.']]],
                ]],
            ]);

        $this->postJson('/api/reports/assistant', ['question' => 'How are sales this month?'])
            ->assertOk()
            ->assertJsonPath('data.answer', 'Sales report for this month.');

        $today = now()->toDateString();
        $monthStart = now()->startOfMonth()->toDateString();
        Http::assertSent(fn ($request) => str_contains(json_encode($request->data()), '"from":"'.$monthStart.'"')
            && str_contains(json_encode($request->data()), '"to":"'.$today.'"'));
    }

    public function test_gemini_features_return_clear_setup_message_without_enabled_provider(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');
        $product = Product::create([
            'name' => 'Tea',
            'sku' => 'GEMINI-MISSING-001',
            'unit' => 'each',
            'price' => '2.00',
        ]);

        $this->postJson("/api/products/{$product->id}/generate-image")
            ->assertStatus(503)
            ->assertJsonPath('message', 'Configure and enable the Gemini integration in Settings → AI tools first.');
        $this->postJson('/api/reports/assistant', ['question' => 'How were sales?'])
            ->assertStatus(503)
            ->assertJsonPath('message', 'Configure and enable the Gemini integration in Settings → AI tools first.');
    }

    public function test_admin_can_save_gemini_credentials_without_exposing_the_api_key(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'sanctum');

        $this->postJson('/api/admin/integrations', [
            'code' => 'gemini-primary',
            'name' => 'Google Gemini',
            'driver' => 'gemini',
            'credentials' => ['api_key' => 'test-gemini-secret'],
            'configuration' => [
                'text_model' => 'gemini-text-test',
                'image_model' => 'gemini-image-test',
            ],
            'is_enabled' => true,
            'is_default' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('data.category', 'ai')
            ->assertJsonPath('data.driver', 'gemini')
            ->assertJsonPath('data.credentials_configured', true)
            ->assertJsonMissing(['api_key' => 'test-gemini-secret']);

        $this->assertSame(
            'test-gemini-secret',
            ProviderIntegration::query()->where('driver', 'gemini')->firstOrFail()->credentials['api_key'],
        );
    }
}
