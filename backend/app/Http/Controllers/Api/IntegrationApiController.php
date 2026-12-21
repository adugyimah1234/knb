<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChannelWebhookSubscription;
use App\Models\ChannelWebhookDelivery;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductTag;
use App\Models\ProductVariant;
use App\Models\Coupon;
use App\Models\Sale;
use App\Models\SalesChannel;
use App\Models\StockReservation;
use App\Services\InventoryStockService;
use App\Services\ChannelWebhookService;
use App\Services\ChannelWebhookUrlPolicy;
use App\Services\PaymentCheckoutService;
use App\Services\SaleReturnService;
use App\Services\SaleService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class IntegrationApiController extends Controller
{
    public function batchProducts(Request $request): JsonResponse
    {
        $data = $request->validate([
            'create' => ['sometimes', 'array', 'max:100'],
            'update' => ['sometimes', 'array', 'max:100'],
            'delete' => ['sometimes', 'array', 'max:100'],
            'create.*.name' => ['required_with:create', 'string', 'max:255'],
            'create.*.sku' => ['required_with:create', 'string', 'max:128'],
            'create.*.slug' => ['sometimes', 'nullable', 'string', 'max:255'],
            'create.*.barcode' => ['sometimes', 'nullable', 'string', 'max:128'],
            'create.*.regular_price' => ['sometimes', 'numeric', 'min:0'],
            'create.*.sale_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'create.*.cost_price' => ['sometimes', 'numeric', 'min:0'],
            'create.*.stock' => ['sometimes', 'numeric', 'min:0'],
            'create.*.status' => ['sometimes', Rule::in(['draft', 'pending', 'publish', 'private'])],
            'create.*.product_type' => ['sometimes', Rule::in(['simple', 'variable', 'grouped', 'external'])],
            'create.*.manage_stock' => ['sometimes', 'boolean'],
            'create.*.stock_status' => ['sometimes', Rule::in(['instock', 'outofstock', 'onbackorder'])],
            'create.*.is_active' => ['sometimes', 'boolean'],
            'create.*.is_web_visible' => ['sometimes', 'boolean'],
            'create.*.description' => ['sometimes', 'nullable', 'string'],
            'create.*.short_description' => ['sometimes', 'nullable', 'string'],
            'create.*.weight' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'create.*.length' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'create.*.width' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'create.*.height' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'create.*.tax_status' => ['sometimes', Rule::in(['taxable', 'shipping', 'none'])],
            'create.*.tax_class' => ['sometimes', 'nullable', 'string', 'max:100'],
            'create.*.catalog_visibility' => ['sometimes', Rule::in(['visible', 'catalog', 'search', 'hidden'])],
            'create.*.virtual' => ['sometimes', 'boolean'],
            'create.*.downloadable' => ['sometimes', 'boolean'],
            'create.*.is_featured' => ['sometimes', 'boolean'],
            'create.*.external_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'create.*.button_text' => ['sometimes', 'nullable', 'string', 'max:100'],
            'create.*.purchase_note' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'create.*.brand' => ['sometimes', 'nullable', 'string', 'max:255'],
            'create.*.categories' => ['sometimes', 'array', 'max:50'],
            'create.*.categories.*' => ['required', 'string', 'max:255'],
            'create.*.tags' => ['sometimes', 'array', 'max:100'],
            'create.*.tags.*' => ['required', 'string', 'max:255'],
            'create.*.meta_data' => ['sometimes', 'nullable', 'array'],
            'update.*.id' => ['required_with:update', 'integer'],
            'update.*.name' => ['sometimes', 'string', 'max:255'],
            'update.*.sku' => ['sometimes', 'string', 'max:128'],
            'update.*.slug' => ['sometimes', 'nullable', 'string', 'max:255'],
            'update.*.barcode' => ['sometimes', 'nullable', 'string', 'max:128'],
            'update.*.regular_price' => ['sometimes', 'numeric', 'min:0'],
            'update.*.sale_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'update.*.cost_price' => ['sometimes', 'numeric', 'min:0'],
            'update.*.stock' => ['sometimes', 'numeric', 'min:0'],
            'update.*.status' => ['sometimes', Rule::in(['draft', 'pending', 'publish', 'private'])],
            'update.*.product_type' => ['sometimes', Rule::in(['simple', 'variable', 'grouped', 'external'])],
            'update.*.manage_stock' => ['sometimes', 'boolean'],
            'update.*.stock_status' => ['sometimes', Rule::in(['instock', 'outofstock', 'onbackorder'])],
            'update.*.is_active' => ['sometimes', 'boolean'],
            'update.*.is_web_visible' => ['sometimes', 'boolean'],
            'update.*.description' => ['sometimes', 'nullable', 'string'],
            'update.*.short_description' => ['sometimes', 'nullable', 'string'],
            'update.*.weight' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'update.*.length' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'update.*.width' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'update.*.height' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'update.*.tax_status' => ['sometimes', Rule::in(['taxable', 'shipping', 'none'])],
            'update.*.tax_class' => ['sometimes', 'nullable', 'string', 'max:100'],
            'update.*.catalog_visibility' => ['sometimes', Rule::in(['visible', 'catalog', 'search', 'hidden'])],
            'update.*.virtual' => ['sometimes', 'boolean'],
            'update.*.downloadable' => ['sometimes', 'boolean'],
            'update.*.is_featured' => ['sometimes', 'boolean'],
            'update.*.external_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'update.*.button_text' => ['sometimes', 'nullable', 'string', 'max:100'],
            'update.*.purchase_note' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'update.*.brand' => ['sometimes', 'nullable', 'string', 'max:255'],
            'update.*.categories' => ['sometimes', 'array', 'max:50'],
            'update.*.categories.*' => ['required', 'string', 'max:255'],
            'update.*.tags' => ['sometimes', 'array', 'max:100'],
            'update.*.tags.*' => ['required', 'string', 'max:255'],
            'update.*.meta_data' => ['sometimes', 'nullable', 'array'],
        ]);
        $results = ['created' => [], 'updated' => [], 'deleted' => [], 'failed' => []];
        DB::transaction(function () use ($data, $request, &$results) {
            $channel = $this->channel($request);
            foreach ($data['create'] ?? [] as $index => $row) {
                try {
                    $product = Product::query()->create([
                        'name' => $row['name'],
                        'sku' => $row['sku'],
                        'barcode' => $row['barcode'] ?? null,
                        'price' => $row['regular_price'] ?? $row['price'] ?? 0,
                        'regular_price' => $row['regular_price'] ?? null,
                        'sale_price' => $row['sale_price'] ?? null,
                        'cost_price' => $row['cost_price'] ?? 0,
                        'stock' => $row['stock'] ?? 0,
                        'status' => $row['status'] ?? 'publish',
                        'product_type' => $row['product_type'] ?? 'simple',
                        'manage_stock' => $row['manage_stock'] ?? true,
                        'stock_status' => $row['stock_status'] ?? 'instock',
                        'is_active' => $row['is_active'] ?? true,
                        'is_web_visible' => $row['is_web_visible'] ?? true,
                        'slug' => $row['slug'] ?? Str::slug($row['name']),
                        'description' => $row['description'] ?? null,
                        'short_description' => $row['short_description'] ?? null,
                        'weight' => $row['weight'] ?? null,
                        'length' => $row['length'] ?? null,
                        'width' => $row['width'] ?? null,
                        'height' => $row['height'] ?? null,
                        'tax_status' => $row['tax_status'] ?? 'taxable',
                        'tax_class' => $row['tax_class'] ?? null,
                        'catalog_visibility' => $row['catalog_visibility'] ?? 'visible',
                        'virtual' => $row['virtual'] ?? false,
                        'downloadable' => $row['downloadable'] ?? false,
                        'is_featured' => $row['is_featured'] ?? false,
                        'external_url' => $row['external_url'] ?? null,
                        'button_text' => $row['button_text'] ?? null,
                        'purchase_note' => $row['purchase_note'] ?? null,
                        'meta_data' => $row['meta_data'] ?? null,
                    ]);
                    $channel->products()->syncWithoutDetaching([$product->id => ['is_published' => true]]);
                    $this->syncProductTaxonomies($product, $row);
                    $results['created'][] = ['id' => $product->id, 'sku' => $product->sku];
                } catch (\Throwable $exception) {
                    $results['failed'][] = ['operation' => 'create', 'index' => $index, 'error' => $exception->getMessage()];
                }
            }
            foreach ($data['update'] ?? [] as $index => $row) {
                try {
                    $product = $channel->products()->whereKey($row['id'])->firstOrFail();
                    $allowed = [
                        'name', 'sku', 'barcode', 'regular_price', 'sale_price', 'cost_price',
                        'stock', 'status', 'product_type', 'manage_stock', 'stock_status',
                        'is_active', 'is_web_visible', 'description', 'short_description',
                        'weight', 'length', 'width', 'height', 'meta_data', 'slug',
                        'tax_status', 'tax_class', 'catalog_visibility', 'virtual', 'downloadable',
                        'is_featured', 'external_url', 'button_text', 'purchase_note',
                    ];
                    $product->update(array_intersect_key($row, array_flip($allowed)));
                    if (array_key_exists('regular_price', $row) && ! array_key_exists('price', $row)) {
                        $product->update(['price' => $row['regular_price']]);
                    }
                    $this->syncProductTaxonomies($product, $row);
                    $results['updated'][] = ['id' => $product->id, 'sku' => $product->sku];
                } catch (\Throwable $exception) {
                    $results['failed'][] = ['operation' => 'update', 'index' => $index, 'error' => $exception->getMessage()];
                }
            }
            foreach ($data['delete'] ?? [] as $index => $id) {
                try {
                    $product = $channel->products()->whereKey($id)->firstOrFail();
                    $channel->products()->detach($product->id);
                    $product->update(['is_active' => false, 'is_web_visible' => false]);
                    $results['deleted'][] = ['id' => $product->id];
                } catch (\Throwable $exception) {
                    $results['failed'][] = ['operation' => 'delete', 'index' => $index, 'error' => $exception->getMessage()];
                }
            }
        });
        return response()->json(['data' => $results], $results['failed'] === [] ? 200 : 207);
    }
    public function products(Request $request): JsonResponse
    {
        $data = $request->validate([
            'changed_since' => ['sometimes', 'date'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $channel = $this->channel($request);
        $products = $channel->products()
            ->wherePivot('is_published', true)
            ->where('products.is_active', true)
            ->where('products.is_web_visible', true)
            ->when(isset($data['changed_since']), fn ($query) => $query->where('products.updated_at', '>=', $data['changed_since']))
            ->orderBy('products.id')
            ->paginate($data['per_page'] ?? 50);

        $products->getCollection()->transform(fn (Product $product) => $this->productPayload($product, $channel));

        return response()->json(['data' => $products]);
    }

    public function product(Request $request, int $productId): JsonResponse
    {
        $channel = $this->channel($request);
        $product = $channel->products()
            ->wherePivot('is_published', true)
            ->where('products.is_active', true)
            ->where('products.is_web_visible', true)
            ->whereKey($productId)
            ->firstOrFail();

        return response()->json(['data' => $this->productPayload($product, $channel)]);
    }

    public function uploadProductMedia(Request $request, int $productId): JsonResponse
    {
        $product = $this->channel($request)->products()->whereKey($productId)->firstOrFail();

        return app(ProductMediaController::class)->store($request, $product);
    }

    public function categories(Request $request): JsonResponse
    {
        $channel = $this->channel($request);
        $productIds = $channel->products()
            ->wherePivot('is_published', true)
            ->where('products.is_active', true)
            ->select('products.id');
        $primaryCategoryIds = $channel->products()
            ->wherePivot('is_published', true)
            ->where('products.is_active', true)
            ->whereNotNull('products.category_id')
            ->select('products.category_id');
        $categoryIds = DB::table('category_product')
            ->whereIn('product_id', $productIds)
            ->select('category_id')
            ->union($primaryCategoryIds);
        $categories = Category::query()
            ->where('is_active', true)
            ->whereIn('id', $categoryIds)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'parent_id', 'name', 'slug', 'description', 'image']);

        return response()->json(['data' => $categories]);
    }

    public function brands(Request $request): JsonResponse
    {
        $channel = $this->channel($request);
        $productIds = $channel->products()
            ->wherePivot('is_published', true)
            ->where('products.is_active', true)
            ->select('products.id');
        $brands = Brand::query()
            ->where('is_active', true)
            ->whereIn('id', Product::query()->whereIn('id', $productIds)->select('brand_id'))
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'description', 'website']);

        return response()->json(['data' => $brands]);
    }

    public function tags(Request $request): JsonResponse
    {
        $channel = $this->channel($request);
        $productIds = $channel->products()
            ->wherePivot('is_published', true)
            ->where('products.is_active', true)
            ->select('products.id');
        $tags = ProductTag::query()
            ->whereHas('products', fn ($query) => $query->whereIn('products.id', $productIds))
            ->orderBy('name')
            ->get(['id', 'name', 'slug']);

        return response()->json(['data' => $tags]);
    }

    public function prices(Request $request): JsonResponse
    {
        $channel = $this->channel($request);
        $products = $channel->products()
            ->wherePivot('is_published', true)
            ->where('products.is_active', true)
            ->where('products.is_web_visible', true)
            ->select('products.id', 'products.sku', 'products.price')
            ->orderBy('products.id')
            ->get();
        $priceRows = collect();
        $variantRows = collect();
        $priceList = $channel->priceList;
        if ($priceList && $priceList->is_active
            && (! $priceList->starts_at || $priceList->starts_at->isPast())
            && (! $priceList->ends_at || $priceList->ends_at->isFuture())) {
            $priceRows = DB::table('price_list_items')
                ->where('price_list_id', $priceList->id)
                ->whereIn('product_id', $products->pluck('id'))
                ->orderBy('minimum_quantity')
                ->get()
                ->groupBy('product_id');
            $variantRows = DB::table('price_list_items')
                ->where('price_list_id', $priceList->id)
                ->whereIn('product_id', $products->pluck('id'))
                ->whereNotNull('product_variant_id')
                ->orderBy('minimum_quantity')
                ->get()
                ->groupBy('product_variant_id');
        }
        $variants = DB::table('product_variants')
            ->whereIn('product_id', $products->pluck('id'))
            ->where('is_active', true)
            ->get(['id', 'product_id', 'sku', 'price'])
            ->groupBy('product_id');

        return response()->json([
            'currency' => $channel->currency,
            'data' => $products->map(function ($product) use ($priceRows, $variantRows, $variants) {
                $baseRows = $priceRows->get($product->id, collect())->whereNull('product_variant_id');
                $tiers = $baseRows->map(fn ($row) => [
                    'minimum_quantity' => $row->minimum_quantity,
                    'unit_price' => $row->price,
                ])->values();
                $basePrice = $tiers->first(fn (array $tier) => (float) $tier['minimum_quantity'] <= 1);
                $variantPrices = $variants->get($product->id, collect())->map(function ($variant) use ($variantRows, $product) {
                    $variantTiers = $variantRows->get($variant->id, collect())->map(fn ($row) => [
                        'minimum_quantity' => $row->minimum_quantity,
                        'unit_price' => $row->price,
                    ])->values();
                    $default = $variantTiers->first(fn (array $tier) => (float) $tier['minimum_quantity'] <= 1);

                    return [
                        'variant_id' => $variant->id,
                        'sku' => $variant->sku,
                        'unit_price' => $default['unit_price'] ?? $variant->price ?? $product->price,
                        'tiers' => $variantTiers,
                    ];
                })->values();

                return [
                    'product_id' => $product->id,
                    'sku' => $product->sku,
                    'unit_price' => $basePrice['unit_price'] ?? $product->price,
                    'tiers' => $tiers,
                    'variants' => $variantPrices,
                ];
            }),
        ]);
    }

    public function availability(Request $request): JsonResponse
    {
        $data = $request->validate([
            'skus' => ['sometimes', 'array', 'max:500'],
            'skus.*' => ['required', 'string', 'max:128'],
        ]);
        $channel = $this->channel($request);
        $products = $channel->products()
            ->wherePivot('is_published', true)
            ->where('products.is_active', true)
            ->where('products.is_web_visible', true)
            ->when(isset($data['skus']), fn ($query) => $query->whereIn('products.sku', $data['skus']))
            ->select('products.id', 'products.sku')
            ->orderBy('products.sku')
            ->get();
        $stocks = DB::table('location_stock')
            ->where('store_location_id', $channel->store_location_id)
            ->whereIn('product_id', $products->pluck('id'))
            ->get(['product_id', 'product_variant_id', 'stock', 'reserved_stock']);
        $variantSkus = ProductVariant::query()
            ->whereIn('id', $stocks->pluck('product_variant_id')->filter())
            ->where('is_active', true)
            ->pluck('sku', 'id');
        $safetyStockMilli = app(InventoryStockService::class)->milli($channel->safety_stock);

        return response()->json([
            'location' => ['id' => $channel->store_location_id, 'code' => $channel->location->code],
            'data' => $products->map(function ($product) use ($stocks, $safetyStockMilli, $variantSkus) {
                $productStocks = $stocks->where('product_id', $product->id);
                $variantStocks = $productStocks
                    ->whereNotNull('product_variant_id')
                    ->filter(fn ($stock) => $variantSkus->has($stock->product_variant_id));

                return [
                    'product_id' => $product->id,
                    'sku' => $product->sku,
                    'available' => $this->availableQuantity($productStocks->firstWhere('product_variant_id', null), $safetyStockMilli),
                    'variants' => $variantStocks
                        ->map(fn ($stock) => [
                            'variant_id' => $stock->product_variant_id,
                            'sku' => $variantSkus->get($stock->product_variant_id),
                            'available' => $this->availableQuantity($stock, $safetyStockMilli),
                        ])->values(),
                ];
            }),
        ]);
    }

    public function createOrder(Request $request, SaleService $saleService): JsonResponse
    {
        $data = $request->validate([
            'external_order_id' => ['required', 'string', 'max:128'],
            'customer.external_id' => ['required', 'string', 'max:128'],
            'customer.name' => ['required', 'string', 'max:255'],
            'customer.email' => ['nullable', 'email', 'max:255'],
            'customer.phone' => ['nullable', 'string', 'max:32'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.product_variant_id' => ['sometimes', 'nullable', 'integer', 'exists:product_variants,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'items.*.unit_price' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'expected_total' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
        ]);
        $channel = $this->channel($request);
        $payloadHash = hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $existing = Sale::query()
            ->where('sales_channel_id', $channel->id)
            ->where('external_order_id', $data['external_order_id'])
            ->first();
        if ($existing) {
            return $this->idempotentOrderResponse($existing, $payloadHash);
        }

        try {
            $sale = DB::transaction(function () use ($data, $channel, $payloadHash, $saleService) {
                $customer = $this->resolveCustomer($channel, $data['customer']);
                $productIds = collect($data['items'])->pluck('product_id');
                $products = $channel->products()
                    ->wherePivot('is_published', true)
                    ->where('products.is_active', true)
                    ->where('products.is_web_visible', true)
                    ->whereIn('products.id', $productIds)
                    ->get()
                    ->keyBy('id');
                if ($products->count() !== $productIds->unique()->count()) {
                    throw ValidationException::withMessages([
                        'items' => ['One or more products are not published and available on this sales channel.'],
                    ]);
                }

                $items = [];
                foreach ($data['items'] as $item) {
                    $product = $products->get($item['product_id']);
                    $variant = isset($item['product_variant_id'])
                        ? ProductVariant::query()
                            ->where('product_id', $product->id)
                            ->where('is_active', true)
                            ->lockForUpdate()
                            ->find($item['product_variant_id'])
                        : null;
                    if (isset($item['product_variant_id']) && ! $variant) {
                        throw ValidationException::withMessages([
                            'items' => ["The selected variant is not active for {$product->sku}."],
                        ]);
                    }
                    $unitPrice = $this->priceForQuantity(
                        $channel,
                        $product,
                        (float) $item['quantity'],
                        $variant,
                    );
                    if (isset($item['unit_price']) && (int) round($item['unit_price'] * 100) !== (int) round($unitPrice * 100)) {
                        throw ValidationException::withMessages([
                            'items' => ["The submitted price for {$product->sku} is no longer current."],
                        ]);
                    }

                    $items[] = [
                        'product_id' => $product->id,
                        'product_variant_id' => $variant?->id,
                        'quantity' => $item['quantity'],
                        'catalog_snapshot_item' => [
                            'name' => $variant ? $product->name.' - '.$variant->sku : $product->name,
                            'unit_price' => number_format($unitPrice, 2, '.', ''),
                            'tax_rates' => $product->taxRates()
                                ->where('is_active', true)
                                ->orderBy('position')
                                ->orderBy('id')
                                ->get(['name', 'code', 'rate', 'is_compound'])
                                ->toArray(),
                        ],
                    ];
                }

                $sale = $saleService->create([
                    'source' => 'channel',
                    'status' => 'pending',
                    'store_location_id' => $channel->store_location_id,
                    'sales_channel_id' => $channel->id,
                    'external_order_id' => $data['external_order_id'],
                    'external_payload_hash' => $payloadHash,
                    'customer_id' => $customer->id,
                    'customer_name' => $customer->name,
                    'customer_phone' => $customer->phone,
                    'customer_email' => $customer->email,
                    'currency' => $channel->currency,
                    'delivery_status' => 'pending',
                    'items' => $items,
                    'payments' => [],
                ], null);

                if (isset($data['expected_total']) && (int) round($data['expected_total'] * 100) !== (int) round((float) $sale->total * 100)) {
                    throw ValidationException::withMessages([
                        'expected_total' => ['The order total does not match the current KBMS prices and taxes.'],
                    ]);
                }

                return $sale;
            });
        } catch (QueryException $exception) {
            if (! in_array($exception->getCode(), ['23000', '23505'], true)) {
                throw $exception;
            }

            $existing = Sale::query()
                ->where('sales_channel_id', $channel->id)
                ->where('external_order_id', $data['external_order_id'])
                ->first();
            if (! $existing) {
                throw $exception;
            }

            return $this->idempotentOrderResponse($existing, $payloadHash);
        }

        return response()->json(['data' => $sale], 201);
    }

    public function order(Request $request, string $externalOrderId): JsonResponse
    {
        $sale = Sale::query()
            ->where('sales_channel_id', $this->channel($request)->id)
            ->where('external_order_id', $externalOrderId)
            ->with(['items', 'payments', 'returns', 'salesChannel:id,code,name'])
            ->firstOrFail();

        return response()->json(['data' => $sale]);
    }

    public function cancelOrder(Request $request, string $externalOrderId): JsonResponse
    {
        $sale = DB::transaction(function () use ($request, $externalOrderId) {
            $channel = $this->channel($request);
            $sale = Sale::query()
                ->where('sales_channel_id', $channel->id)
                ->where('external_order_id', $externalOrderId)
                ->lockForUpdate()
                ->firstOrFail();
            if ($sale->status !== 'pending' || $sale->delivery_status !== 'pending') {
                throw ValidationException::withMessages([
                    'order' => ['Only unpaid orders that have not entered fulfilment can be cancelled.'],
                ]);
            }

            $stockService = app(InventoryStockService::class);
            $reservations = StockReservation::query()
                ->where('reference_type', Sale::class)
                ->where('reference_id', $sale->id)
                ->where('status', 'reserved')
                ->lockForUpdate()
                ->get();
            foreach ($reservations as $reservation) {
                $product = $stockService->lockProduct($reservation->product_id);
                $stockService->releaseReservation(
                    $product,
                    $reservation->store_location_id,
                    $stockService->milli($reservation->quantity),
                    $reservation->product_variant_id,
                );
                $reservation->update(['status' => 'released']);
            }
            $sale->update(['status' => 'cancelled']);
            app(\App\Services\ChannelWebhookService::class)->queueEvent('order.status_changed', [
                'external_order_id' => $sale->external_order_id,
                'sale_number' => $sale->sale_number,
                'status' => $sale->status,
                'delivery_status' => $sale->delivery_status,
            ], $sale->sales_channel_id);

            return $sale->refresh();
        });

        return response()->json(['data' => $sale]);
    }

    public function payments(
        Request $request,
        string $externalOrderId,
        PaymentCheckoutService $checkoutService,
    ): JsonResponse {
        $data = $request->validate([
            'action' => ['required', 'in:initialize,lookup'],
            'provider_integration_id' => ['required_if:action,initialize', 'nullable', 'integer', 'exists:provider_integrations,id'],
            'provider_reference' => ['required_if:action,lookup', 'nullable', 'string', 'max:255'],
        ]);
        $sale = Sale::query()
            ->where('sales_channel_id', $this->channel($request)->id)
            ->where('external_order_id', $externalOrderId)
            ->firstOrFail();

        if ($data['action'] === 'initialize') {
            $checkout = $checkoutService->start(
                $sale,
                $sale->customer_email,
                $data['provider_integration_id'] ?? null,
            );

            return response()->json(['data' => $checkout], 201);
        }

        $transaction = $sale->paymentTransactions()
            ->where('provider_reference', $data['provider_reference'])
            ->firstOrFail();

        return response()->json([
            'data' => $transaction->only([
                'transaction_number',
                'provider',
                'provider_reference',
                'type',
                'amount',
                'currency',
                'status',
                'paid_at',
            ]),
        ]);
    }

    public function returnOrder(
        Request $request,
        string $externalOrderId,
        SaleReturnService $returnService,
    ): JsonResponse {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'refund_method' => ['required', 'in:card,mobile_money'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.sale_item_id' => ['required', 'integer', 'distinct', 'exists:sale_items,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'items.*.restock' => ['required', 'boolean'],
        ]);
        $sale = Sale::query()
            ->where('sales_channel_id', $this->channel($request)->id)
            ->where('external_order_id', $externalOrderId)
            ->firstOrFail();
        $saleReturn = $returnService->create($sale, $data, null);

        return response()->json(['data' => $saleReturn], 201);
    }

    public function upsertCustomer(Request $request, string $externalId): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
        ]);
        $customer = DB::transaction(fn () => $this->resolveCustomer(
            $this->channel($request),
            ['external_id' => $externalId] + $data,
        ));
        app(\App\Services\ChannelWebhookService::class)->queueEvent('customer.updated', [
            'external_customer_id' => $externalId,
            'customer_id' => $customer->id,
            'email' => $customer->email,
            'phone' => $customer->phone,
        ], $this->channel($request)->id);

        return response()->json([
            'data' => $customer->only(['id', 'name', 'email', 'phone']),
        ]);
    }

    public function webhookSubscriptions(Request $request): JsonResponse
    {
        return response()->json([
            'data' => ChannelWebhookSubscription::query()
                ->where('sales_channel_id', $this->channel($request)->id)
                ->orderBy('id')
                ->get(['id', 'url', 'event_types', 'is_active', 'last_delivered_at', 'created_at']),
        ]);
    }

    public function createWebhookSubscription(Request $request, ChannelWebhookUrlPolicy $urlPolicy): JsonResponse
    {
        $data = $request->validate([
            'url' => ['required', 'url', 'max:2048'],
            'event_types' => ['required', 'array', 'min:1'],
            'event_types.*' => ['required', 'string', Rule::in(ChannelWebhookService::EVENTS)],
        ]);
        try {
            $urlPolicy->assertSafe($data['url']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['url' => [$exception->getMessage()]]);
        }

        $secret = Str::random(64);
        $subscription = ChannelWebhookSubscription::create([
            'sales_channel_id' => $this->channel($request)->id,
            'url' => $data['url'],
            'secret' => $secret,
            'event_types' => array_values(array_unique($data['event_types'])),
            'is_active' => true,
        ]);

        return response()->json([
            'data' => [
                'subscription' => $subscription->only(['id', 'url', 'event_types', 'is_active']),
                'secret' => $secret,
                'secret_notice' => 'Store this webhook secret now. It cannot be retrieved again.',
            ],
        ], 201);
    }

    public function updateWebhookSubscription(
        Request $request,
        int $subscriptionId,
        ChannelWebhookUrlPolicy $urlPolicy,
    ): JsonResponse {
        $data = $request->validate([
            'url' => ['sometimes', 'url', 'max:2048'],
            'event_types' => ['sometimes', 'array', 'min:1'],
            'event_types.*' => ['required_with:event_types', 'string', Rule::in(ChannelWebhookService::EVENTS)],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['url'])) {
            try {
                $urlPolicy->assertSafe($data['url']);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['url' => [$exception->getMessage()]]);
            }
        }
        $subscription = ChannelWebhookSubscription::query()
            ->where('sales_channel_id', $this->channel($request)->id)
            ->findOrFail($subscriptionId);
        if (isset($data['event_types'])) {
            $data['event_types'] = array_values(array_unique($data['event_types']));
        }
        $subscription->update($data);

        return response()->json([
            'data' => $subscription->fresh()->only(['id', 'url', 'event_types', 'is_active', 'last_delivered_at']),
        ]);
    }

    public function rotateWebhookSecret(Request $request, int $subscriptionId): JsonResponse
    {
        $subscription = ChannelWebhookSubscription::query()
            ->where('sales_channel_id', $this->channel($request)->id)
            ->findOrFail($subscriptionId);
        $secret = Str::random(64);
        $subscription->update(['secret' => $secret]);

        return response()->json([
            'data' => [
                'id' => $subscription->id,
                'secret' => $secret,
                'secret_notice' => 'Store this webhook secret now. It cannot be retrieved again.',
            ],
        ]);
    }

    public function deleteWebhookSubscription(Request $request, int $subscriptionId): JsonResponse
    {
        $subscription = ChannelWebhookSubscription::query()
            ->where('sales_channel_id', $this->channel($request)->id)
            ->findOrFail($subscriptionId);
        $subscription->update(['is_active' => false]);

        return response()->json(['data' => ['id' => $subscription->id, 'is_active' => false]]);
    }

    public function pingWebhookSubscription(Request $request, int $subscriptionId): JsonResponse
    {
        $subscription = ChannelWebhookSubscription::query()
            ->where('sales_channel_id', $this->channel($request)->id)
            ->findOrFail($subscriptionId);
        $delivery = ChannelWebhookDelivery::create([
            'channel_webhook_subscription_id' => $subscription->id,
            'event_id' => (string) Str::uuid(),
            'event' => 'webhook.ping',
            'topic' => 'webhook.ping',
            'payload' => [
                'event_id' => (string) Str::uuid(),
                'event' => 'webhook.ping',
                'occurred_at' => now()->toISOString(),
                'data' => ['status' => 'ping'],
            ],
            'status' => 'pending',
            'next_attempt_at' => now(),
        ]);
        DB::afterCommit(fn () => \App\Jobs\DeliverChannelWebhook::dispatch($delivery->id));
        return response()->json(['data' => $delivery->only(['id', 'event_id', 'event', 'topic', 'status'])], 202);
    }

    public function webhookDeliveries(Request $request, int $subscriptionId): JsonResponse
    {
        $subscription = ChannelWebhookSubscription::query()
            ->where('sales_channel_id', $this->channel($request)->id)
            ->findOrFail($subscriptionId);
        $deliveries = $subscription->deliveries()
            ->latest()
            ->paginate(min((int) $request->integer('per_page', 25), 100));
        return response()->json(['data' => $deliveries]);
    }

    public function retryWebhookDelivery(Request $request, int $deliveryId): JsonResponse
    {
        $channel = $this->channel($request);
        $delivery = ChannelWebhookDelivery::query()
            ->whereKey($deliveryId)
            ->whereHas('subscription', fn ($query) => $query->where('sales_channel_id', $channel->id))
            ->with('subscription')
            ->firstOrFail();
        $delivery->update([
            'status' => 'pending',
            'next_attempt_at' => now(),
            'response_body' => null,
        ]);
        DB::afterCommit(fn () => \App\Jobs\DeliverChannelWebhook::dispatch($delivery->id));
        return response()->json(['data' => $delivery->fresh()->only([
            'id', 'event_id', 'event', 'topic', 'status', 'attempt_count', 'next_attempt_at',
        ])], 202);
    }

    public function syncStatus(Request $request): JsonResponse
    {
        $channel = $this->channel($request);

        return response()->json([
            'data' => [
                'channel' => ['id' => $channel->id, 'code' => $channel->code],
                'is_active' => $channel->is_active,
                'orders' => [
                    'pending' => Sale::query()->where('sales_channel_id', $channel->id)->where('status', 'pending')->count(),
                    'last_order_at' => Sale::query()->where('sales_channel_id', $channel->id)->max('created_at'),
                ],
                'recent_failed_requests' => DB::table('api_client_requests')
                    ->where('client_key_id', $request->attributes->get('integration_client')->key_id)
                    ->where('response_status', '>=', 400)
                    ->where('created_at', '>=', now()->subDay())
                    ->count(),
                'webhooks' => [
                    'pending' => DB::table('channel_webhook_deliveries')
                        ->join('channel_webhook_subscriptions', 'channel_webhook_subscriptions.id', '=', 'channel_webhook_deliveries.channel_webhook_subscription_id')
                        ->where('channel_webhook_subscriptions.sales_channel_id', $channel->id)
                        ->whereIn('channel_webhook_deliveries.status', ['pending', 'sending'])
                        ->count(),
                    'dead_letter' => DB::table('channel_webhook_deliveries')
                        ->join('channel_webhook_subscriptions', 'channel_webhook_subscriptions.id', '=', 'channel_webhook_deliveries.channel_webhook_subscription_id')
                        ->where('channel_webhook_subscriptions.sales_channel_id', $channel->id)
                        ->where('channel_webhook_deliveries.status', 'dead_letter')
                        ->count(),
                ],
            ],
        ]);
    }

    public function openApi(): JsonResponse
    {
        return response()->json([
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'KBMS Integration API',
                'version' => '1.0.0',
                'description' => 'Versioned channel API. Credentials are scoped to one configured sales channel.',
            ],
            'servers' => [['url' => url('/api/integration/v1')]],
            'components' => [
                'securitySchemes' => [
                    'integrationKeyId' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-API-Key-Id'],
                    'integrationKeySecret' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-API-Key-Secret'],
                ],
            ],
            'security' => [['integrationKeyId' => [], 'integrationKeySecret' => []]],
            'paths' => [
                '/products' => ['get' => ['summary' => 'List published channel products']],
                '/products/batch' => ['post' => ['summary' => 'Create, update, or deactivate products in batch']],
                '/products/{id}' => ['get' => ['summary' => 'Read a published product']],
                '/products/{id}/media' => ['post' => ['summary' => 'Upload product images to a channel product']],
                '/categories' => ['get' => ['summary' => 'List published product categories']],
                '/brands' => ['get' => ['summary' => 'List brands used by published products']],
                '/tags' => ['get' => ['summary' => 'List tags used by published products']],
                '/prices' => ['get' => ['summary' => 'Read channel prices and quantity tiers']],
                '/availability' => ['get' => ['summary' => 'Read channel available-to-promise stock']],
                '/orders' => ['post' => ['summary' => 'Create an idempotent order and reserve stock']],
                '/orders/{externalOrderId}' => ['get' => ['summary' => 'Read order and fulfilment status']],
                '/orders/{externalOrderId}/cancel' => ['post' => ['summary' => 'Cancel an unfulfilled order']],
                '/orders/{externalOrderId}/payments' => ['post' => ['summary' => 'Initialize or read verified payment status']],
                '/orders/{externalOrderId}/returns' => ['post' => ['summary' => 'Request a return and refund']],
                '/customers/{externalId}' => ['put' => ['summary' => 'Match or update a channel customer']],
                '/webhooks/subscriptions' => [
                    'get' => ['summary' => 'List channel webhook subscriptions'],
                    'post' => ['summary' => 'Register a signed webhook endpoint'],
                ],
                '/webhooks/subscriptions/{id}' => ['patch' => ['summary' => 'Update a webhook subscription']],
                '/webhooks/subscriptions/{id}/ping' => ['post' => ['summary' => 'Send a webhook ping']],
                '/webhooks/subscriptions/{id}/deliveries' => ['get' => ['summary' => 'List webhook deliveries']],
                '/webhooks/deliveries/{id}/retry' => ['post' => ['summary' => 'Replay a webhook delivery']],
                '/sync/status' => ['get' => ['summary' => 'Read channel sync health']],
            ],
        ]);
    }

    private function channel(Request $request): SalesChannel
    {
        $channel = $request->attributes->get('integration_client')?->channel;
        abort_unless($channel instanceof SalesChannel && $channel->is_active, 403, 'The associated sales channel is inactive.');

        return $channel;
    }

    private function productPayload(Product $product, SalesChannel $channel): array
    {
        $variants = DB::table('product_variants')
            ->where('product_id', $product->id)
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->map(function ($variant) {
                $attributes = DB::table('product_variant_attribute_value as link')
                    ->join('product_attribute_values as value', 'value.id', '=', 'link.product_attribute_value_id')
                    ->join('product_attributes as attribute', 'attribute.id', '=', 'value.product_attribute_id')
                    ->where('link.product_variant_id', $variant->id)
                    ->orderBy('attribute.name')
                    ->get(['attribute.name', 'attribute.slug', 'value.value']);

                return [
                    'id' => $variant->id,
                    'sku' => $variant->sku,
                    'barcode' => $variant->barcode,
                    'price' => $variant->price,
                    'weight' => $variant->weight,
                    'attributes' => $attributes,
                ];
            });
        $media = DB::table('product_media')
            ->where('product_id', $product->id)
            ->orderBy('sort_order')
            ->get(['disk', 'path', 'alt_text', 'media_type', 'sort_order'])
            ->map(fn ($item) => [
                'url' => Storage::disk($item->disk)->url($item->path),
                'alt_text' => $item->alt_text,
                'media_type' => $item->media_type,
                'sort_order' => $item->sort_order,
            ]);
        $category = $product->category_id
            ? Category::query()->whereKey($product->category_id)->first(['id', 'name', 'slug', 'image'])
            : null;
        $categories = $product->categories()->where('is_active', true)->orderBy('sort_order')->get(['categories.id', 'categories.name', 'categories.slug']);
        $brand = $product->brand()->where('is_active', true)->first(['brands.id', 'brands.name', 'brands.slug', 'brands.website']);
        $tags = $product->tags()->orderBy('name')->get(['product_tags.id', 'product_tags.name', 'product_tags.slug']);

        return [
            'id' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
            'slug' => $product->slug,
            'status' => $product->status,
            'product_type' => $product->product_type,
            'regular_price' => $product->regular_price ?? $product->price,
            'sale_price' => $product->sale_price,
            'manage_stock' => $product->manage_stock,
            'stock_status' => $product->stock_status,
            'backorders' => $product->backorders,
            'low_stock_amount' => $product->low_stock_amount,
            'tax_status' => $product->tax_status,
            'tax_class' => $product->tax_class,
            'catalog_visibility' => $product->catalog_visibility,
            'virtual' => $product->virtual,
            'downloadable' => $product->downloadable,
            'download_limit' => $product->download_limit,
            'download_expiry' => $product->download_expiry,
            'weight' => $product->weight,
            'dimensions' => [
                'length' => $product->length,
                'width' => $product->width,
                'height' => $product->height,
            ],
            'shipping_class' => $product->shipping_class,
            'purchase_note' => $product->purchase_note,
            'meta_data' => $product->meta_data,
            'barcode' => $product->barcode,
            'short_description' => $product->short_description,
            'description' => $product->description,
            'unit' => $product->unit,
            'category' => $category,
            'categories' => $categories,
            'brand' => $brand,
            'tags' => $tags,
            'price' => $product->price,
            'currency' => $channel->currency,
            'weight' => $product->weight,
            'variants' => $variants,
            'images' => $media,
            'taxes' => $product->taxRates()->where('is_active', true)->get(['name', 'code', 'rate', 'is_compound']),
            'updated_at' => $product->updated_at,
        ];
    }

    private function syncProductTaxonomies(Product $product, array $row): void
    {
        if (array_key_exists('brand', $row)) {
            $brandId = null;
            if (is_string($row['brand']) && trim($row['brand']) !== '') {
                $name = trim($row['brand']);
                $brand = Brand::firstOrCreate(
                    ['slug' => Str::slug($name)],
                    ['name' => $name, 'is_active' => true],
                );
                $brandId = $brand->id;
            }
            $product->update(['brand_id' => $brandId]);
        }

        if (array_key_exists('categories', $row)) {
            $categoryIds = collect($row['categories'])
                ->map(function (string $name) {
                    $name = trim($name);
                    return Category::firstOrCreate(
                        ['slug' => Str::slug($name)],
                        ['name' => $name, 'is_active' => true],
                    )->id;
                })
                ->unique()
                ->values()
                ->all();
            $product->categories()->sync($categoryIds);
            $product->update(['category_id' => $categoryIds[0] ?? null]);
        }

        if (array_key_exists('tags', $row)) {
            $tagIds = collect($row['tags'])
                ->map(function (string $name) {
                    $name = trim($name);
                    return ProductTag::firstOrCreate(
                        ['slug' => Str::slug($name)],
                        ['name' => $name],
                    )->id;
                })
                ->unique()
                ->values()
                ->all();
            $product->tags()->sync($tagIds);
        }
    }

    private function availableQuantity(?object $stock, int $safetyStockMilli): string
    {
        $service = app(InventoryStockService::class);
        $availableMilli = $stock
            ? $service->milli($stock->stock) - $service->milli($stock->reserved_stock) - $safetyStockMilli
            : 0;

        return $service->formatMilli(max(0, $availableMilli));
    }

    private function priceForQuantity(
        SalesChannel $channel,
        Product $product,
        float $quantity,
        ?ProductVariant $variant = null,
    ): float
    {
        if (! $channel->price_list_id) {
            return (float) ($variant?->price ?? $product->price);
        }

        $priceList = $channel->priceList;
        if (
            ! $priceList
            || ! $priceList->is_active
            || ($priceList->starts_at && $priceList->starts_at->isFuture())
            || ($priceList->ends_at && $priceList->ends_at->isPast())
        ) {
            return (float) ($variant?->price ?? $product->price);
        }

        $priceQuery = DB::table('price_list_items')
            ->where('price_list_id', $channel->price_list_id)
            ->where('product_id', $product->id)
            ->when(
                $variant,
                fn ($query) => $query->where('product_variant_id', $variant->id),
                fn ($query) => $query->whereNull('product_variant_id'),
            )
            ->where('minimum_quantity', '<=', $quantity)
            ->orderByDesc('minimum_quantity')
            ->value('price');
        if ($priceQuery === null && $variant) {
            $priceQuery = DB::table('price_list_items')
                ->where('price_list_id', $channel->price_list_id)
                ->where('product_id', $product->id)
                ->whereNull('product_variant_id')
                ->where('minimum_quantity', '<=', $quantity)
                ->orderByDesc('minimum_quantity')
                ->value('price');
        }

        return $priceQuery === null ? (float) ($variant?->price ?? $product->price) : (float) $priceQuery;
    }

    private function resolveCustomer(SalesChannel $channel, array $data): Customer
    {
        $mapping = DB::table('channel_customers')
            ->where('sales_channel_id', $channel->id)
            ->where('external_customer_id', $data['external_id'])
            ->first();
        $customer = $mapping
            ? Customer::query()->lockForUpdate()->find($mapping->customer_id)
            : null;
        if (! $customer && (! empty($data['email']) || ! empty($data['phone']))) {
            $customer = Customer::query()
                ->where(function ($query) use ($data) {
                    if (! empty($data['email'])) {
                        $query->where('email', $data['email']);
                    }
                    if (! empty($data['phone'])) {
                        $method = ! empty($data['email']) ? 'orWhere' : 'where';
                        $query->{$method}('phone', $data['phone']);
                    }
                })
                ->lockForUpdate()
                ->first();
        }

        if (! $customer) {
            $customer = Customer::create([
                'name' => $data['name'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'is_active' => true,
            ]);
        }

        if ($mapping) {
            DB::table('channel_customers')->where('id', $mapping->id)->update([
                'external_email' => $data['email'] ?? null,
                'external_phone' => $data['phone'] ?? null,
                'updated_at' => now(),
            ]);
        } else {
            DB::table('channel_customers')->updateOrInsert(
                ['sales_channel_id' => $channel->id, 'external_customer_id' => $data['external_id']],
                [
                    'customer_id' => $customer->id,
                    'external_email' => $data['email'] ?? null,
                    'external_phone' => $data['phone'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }

        return $customer;
    }

    private function idempotentOrderResponse(Sale $sale, string $payloadHash): JsonResponse
    {
        if (! hash_equals((string) $sale->external_payload_hash, $payloadHash)) {
            return response()->json([
                'message' => 'This external order ID has already been used with a different payload.',
                'code' => 'external_order_conflict',
            ], 409);
        }

        return response()->json(['data' => $sale->load(['items', 'payments'])]);
    }
}
