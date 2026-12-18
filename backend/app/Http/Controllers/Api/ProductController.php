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
        $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        $products = Product::query()
            ->with([
                'taxRates:id,name,code,rate,is_compound',
                'locationStocks.location:id,name,code',
            ])
            ->when($request->boolean('active_only', true), fn ($query) => $query->where('is_active', true))
            ->when($request->filled('q'), function ($query) use ($request) {
                $term = '%'.$request->string('q').'%';
                $query->where(fn ($search) => $search
                    ->where('name', 'like', $term)
                    ->orWhere('sku', 'like', $term)
                    ->orWhere('barcode', 'like', $term));
            })
            ->when($request->filled('category'), fn ($query) => $query->where('category', $request->string('category')))
            ->orderBy('name')
            ->paginate(min($request->integer('per_page', 25), 100));

        return response()->json(['data' => $products]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['required', 'string', 'max:100', 'unique:products,sku'],
            'barcode' => ['nullable', 'string', 'max:100', 'unique:products,barcode'],
            'category' => ['nullable', 'string', 'max:100'],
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

            $product = Product::create([
                ...$data,
                'stock' => 0,
                'cost_price' => $data['cost_price'] ?? 0,
                'reorder_level' => $data['reorder_level'] ?? 0,
                'is_active' => true,
            ]);
            $product->taxRates()->sync($taxRateIds);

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
        app(ChannelWebhookService::class)->productUpdated($product);

        return response()->json(['data' => $product->load('taxRates:id,name,code,rate,is_compound')], 201);
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json(['data' => $product->load([
            'inventoryMovements' => fn ($query) => $query->latest()->limit(10),
            'inventoryMovements.user:id,name',
        ])]);
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'sku' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('products', 'sku')->ignore($product->id)],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:100', Rule::unique('products', 'barcode')->ignore($product->id)],
            'category' => ['sometimes', 'nullable', 'string', 'max:100'],
            'unit' => ['sometimes', 'required', 'string', 'max:32'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0', 'decimal:0,2'],
            'cost_price' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'reorder_level' => ['sometimes', 'numeric', 'min:0', 'decimal:0,3'],
            'expiry_date' => ['sometimes', 'nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            'tax_rate_ids' => ['sometimes', 'array', 'max:10'],
            'tax_rate_ids.*' => ['required', 'integer', 'distinct', 'exists:tax_rates,id'],
        ]);

        $previousPrice = (string) $product->price;
        $taxRateIds = $data['tax_rate_ids'] ?? null;
        unset($data['tax_rate_ids']);
        $product->update($data);
        if ($taxRateIds !== null) {
            $product->taxRates()->sync($taxRateIds);
        }

        $product = $product->refresh()->load('taxRates:id,name,code,rate,is_compound');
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
