<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StoreLocation;
use App\Services\InventoryStockService;
use App\Services\ChannelWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'category_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'brand_id' => ['sometimes', 'integer', 'exists:brands,id'],
            'product_type' => ['sometimes', Rule::in(['simple', 'variable', 'grouped', 'external'])],
            'stock_status' => ['sometimes', Rule::in(['instock', 'outofstock', 'onbackorder'])],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $products = Product::query()
            ->with([
                'taxRates:id,name,code,rate,is_compound',
                'locationStocks.location:id,name,code',
                'brand:id,name,slug',
                'primaryCategory:id,name,slug',
                'categories:id,name,slug,parent_id',
                'tags:id,name,slug',
                'media:id,product_id,product_variant_id,disk,path,alt_text,media_type,sort_order',
            ])
            ->when(! $request->has('is_active') && $request->boolean('active_only', true), fn ($query) => $query->where('is_active', true))
            ->when($request->has('is_active'), fn ($query) => $query->where('is_active', $request->boolean('is_active')))
            ->when($request->filled('q'), function ($query) use ($request) {
                $term = '%'.$request->string('q').'%';
                $query->where(fn ($search) => $search
                    ->where('name', 'like', $term)
                    ->orWhere('sku', 'like', $term)
                    ->orWhere('barcode', 'like', $term));
            })
            ->when($request->filled('category'), fn ($query) => $query->where('category', $request->string('category')))
            ->when($request->filled('brand_id'), fn ($query) => $query->where('brand_id', $request->integer('brand_id')))
            ->when($request->filled('category_id'), fn ($query) => $query->where(function ($products) use ($request) {
                $products->where('category_id', $request->integer('category_id'))
                    ->orWhereHas('categories', fn ($categories) => $categories->whereKey($request->integer('category_id')));
            }))
            ->when($request->filled('tag_id'), fn ($query) => $query->whereHas('tags', fn ($tags) => $tags->whereKey($request->integer('tag_id'))))
            ->when($request->filled('product_type'), fn ($query) => $query->where('product_type', $request->string('product_type')))
            ->when($request->filled('stock_status'), fn ($query) => $query->where('stock_status', $request->string('stock_status')))
            ->orderBy('name')
            ->paginate(min($request->integer('per_page', 25), 100));

        return response()->json(['data' => $products]);
    }

    public function bulkAddTaxRates(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tax_rate_ids' => ['required', 'array', 'min:1', 'max:10'],
            'tax_rate_ids.*' => ['required', 'integer', 'distinct', 'exists:tax_rates,id'],
        ]);
        $productCount = 0;

        DB::transaction(function () use ($data, &$productCount) {
            Product::query()
                ->select(['id', 'sku', 'updated_at'])
                ->chunkById(500, function ($products) use ($data, &$productCount) {
                    foreach ($products as $product) {
                        $product->taxRates()->syncWithoutDetaching($data['tax_rate_ids']);
                        app(ChannelWebhookService::class)->productUpdated($product);
                        $productCount++;
                    }
                });
        });

        return response()->json(['data' => ['products_count' => $productCount]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['required', 'string', 'max:100', 'unique:products,sku'],
            'barcode' => ['nullable', 'string', 'max:100', 'unique:products,barcode'],
            'category' => ['nullable', 'string', 'max:100'],
            'brand_id' => ['nullable', 'integer', 'exists:brands,id'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'category_ids' => ['sometimes', 'array', 'max:50'],
            'category_ids.*' => ['required', 'integer', 'distinct', 'exists:categories,id'],
            'tag_ids' => ['sometimes', 'array', 'max:100'],
            'tag_ids.*' => ['required', 'integer', 'distinct', 'exists:product_tags,id'],
            'unit' => ['required', 'string', 'max:32'],
            'price' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'cost_price' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'reorder_level' => ['nullable', 'numeric', 'min:0', 'decimal:0,3'],
            'expiry_date' => ['nullable', 'date'],
            'opening_stock' => ['nullable', 'numeric', 'min:0', 'decimal:0,3'],
            'opening_stock_location_id' => ['nullable', 'integer', 'exists:store_locations,id'],
            'tax_rate_ids' => ['sometimes', 'array', 'max:10'],
            'tax_rate_ids.*' => ['required', 'integer', 'distinct', 'exists:tax_rates,id'],
        ]);

        $product = DB::transaction(function () use ($data, $request) {
            $openingStock = (float) ($data['opening_stock'] ?? 0);
            unset($data['opening_stock']);
            $openingLocationId = $data['opening_stock_location_id'] ?? null;
            unset($data['opening_stock_location_id']);
            $taxRateIds = $data['tax_rate_ids'] ?? [];
            unset($data['tax_rate_ids']);
            $categoryIds = $data['category_ids'] ?? (isset($data['category_id']) ? [$data['category_id']] : []);
            unset($data['category_ids']);
            if (! array_key_exists('category_id', $data) && $categoryIds !== []) {
                $data['category_id'] = $categoryIds[0];
            }
            $tagIds = $data['tag_ids'] ?? [];
            unset($data['tag_ids']);

            $product = Product::create([
                ...$data,
                'stock' => 0,
                'cost_price' => $data['cost_price'] ?? 0,
                'reorder_level' => $data['reorder_level'] ?? 0,
                'is_active' => true,
            ]);
            $product->taxRates()->sync($taxRateIds);
            $product->categories()->sync($categoryIds);
            $product->tags()->sync($tagIds);

            if ($openingStock > 0) {
                $location = $openingLocationId
                    ? StoreLocation::query()->whereKey($openingLocationId)->where('is_active', true)->first()
                    : app(InventoryStockService::class)->primaryLocation();
                if (! $location) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'opening_stock_location_id' => ['Choose an active store location.'],
                    ]);
                }

                $stockService = app(InventoryStockService::class);
                $balance = $stockService->add($product, $location->id, $stockService->milli($openingStock));
                $stockService->recordMovement(
                    $product,
                    $request->user()->id,
                    $location->id,
                    'opening_stock',
                    $stockService->milli($openingStock),
                    $product->sku,
                    'Opening stock',
                    $balance,
                );
            }

            return $product;
        });
        $product->load([
            'taxRates:id,name,code,rate,is_compound',
            'brand:id,name,slug',
            'primaryCategory:id,name,slug',
            'categories:id,name,slug,parent_id',
            'tags:id,name,slug',
            'media:id,product_id,product_variant_id,disk,path,alt_text,media_type,sort_order',
        ]);
        app(ChannelWebhookService::class)->productCreated($product);

        return response()->json(['data' => $product], 201);
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json(['data' => $product->load([
            'inventoryMovements' => fn ($query) => $query->latest()->limit(10),
            'inventoryMovements.user:id,name',
            'brand:id,name,slug',
            'primaryCategory:id,name,slug',
            'categories:id,name,slug,parent_id',
            'tags:id,name,slug',
            'media:id,product_id,product_variant_id,disk,path,alt_text,media_type,sort_order',
        ])]);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'sku' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('products', 'sku')->ignore($product->id)],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:100', Rule::unique('products', 'barcode')->ignore($product->id)],
            'category' => ['sometimes', 'nullable', 'string', 'max:100'],
            'brand_id' => ['sometimes', 'nullable', 'integer', 'exists:brands,id'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:categories,id'],
            'category_ids' => ['sometimes', 'array', 'max:50'],
            'category_ids.*' => ['required', 'integer', 'distinct', 'exists:categories,id'],
            'tag_ids' => ['sometimes', 'array', 'max:100'],
            'tag_ids.*' => ['required', 'integer', 'distinct', 'exists:product_tags,id'],
            'unit' => ['sometimes', 'required', 'string', 'max:32'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0', 'decimal:0,2'],
            'cost_price' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'reorder_level' => ['sometimes', 'numeric', 'min:0', 'decimal:0,3'],
            'expiry_date' => ['sometimes', 'nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            'is_featured' => ['sometimes', 'boolean'],
            'tax_rate_ids' => ['sometimes', 'array', 'max:10'],
            'tax_rate_ids.*' => ['required', 'integer', 'distinct', 'exists:tax_rates,id'],
        ]);

        $previousPrice = (string) $product->price;
        $taxRateIds = $data['tax_rate_ids'] ?? null;
        $categoryIds = $data['category_ids'] ?? (array_key_exists('category_id', $data) ? [$data['category_id']] : null);
        $tagIds = $data['tag_ids'] ?? null;
        unset($data['tax_rate_ids']);
        unset($data['category_ids']);
        unset($data['tag_ids']);
        if ($categoryIds !== null) {
            $data['category_id'] = $categoryIds[0] ?? null;
        }
        $product->update($data);
        if ($taxRateIds !== null) {
            $product->taxRates()->sync($taxRateIds);
        }
        if ($categoryIds !== null) {
            $product->categories()->sync($categoryIds);
        }
        if ($tagIds !== null) {
            $product->tags()->sync($tagIds);
        }

        $product = $product->refresh()->load([
            'taxRates:id,name,code,rate,is_compound',
            'brand:id,name,slug',
            'primaryCategory:id,name,slug',
            'categories:id,name,slug,parent_id',
            'tags:id,name,slug',
            'media:id,product_id,product_variant_id,disk,path,alt_text,media_type,sort_order',
        ]);
        app(ChannelWebhookService::class)->productUpdated($product);
        if (isset($data['price']) && $previousPrice !== (string) $product->price) {
            app(ChannelWebhookService::class)->priceChanged($product);
        }

        return response()->json(['data' => $product]);
    }

    public function destroy(Product $product): JsonResponse
    {
        $product->update(['is_active' => false]);
        app(ChannelWebhookService::class)->productUpdated($product->refresh());

        return response()->json(['data' => ['message' => 'Product deactivated.']]);
    }
}
