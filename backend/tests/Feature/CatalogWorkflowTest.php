<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductReview;
use App\Models\SalesChannel;
use App\Models\StoreLocation;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
}
