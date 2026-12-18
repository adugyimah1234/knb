<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Models\ProductVariant;
use App\Models\StoreLocation;
use App\Services\ChannelWebhookService;
use App\Services\InventoryStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductVariantController extends Controller
{
    public function index(Product $product): JsonResponse
    {
        return response()->json([
            'data' => $product->variants()
                ->with('attributeValues.attribute:id,name,slug')
                ->orderBy('sku')
                ->get(),
        ]);
    }

    public function store(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'sku' => ['required', 'string', 'max:100', 'unique:product_variants,sku'],
            'barcode' => ['nullable', 'string', 'max:100', 'unique:product_variants,barcode'],
            'price' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'cost_price' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'weight' => ['nullable', 'numeric', 'min:0', 'decimal:0,3'],
            'reorder_level' => ['sometimes', 'numeric', 'min:0', 'decimal:0,3'],
            'attribute_value_ids' => ['sometimes', 'array', 'max:30'],
            'attribute_value_ids.*' => ['required', 'integer', 'distinct', 'exists:product_attribute_values,id'],
            'opening_stock' => ['sometimes', 'numeric', 'min:0', 'decimal:0,3'],
            'store_location_id' => ['required_with:opening_stock', 'nullable', 'integer', 'exists:store_locations,id'],
        ]);
        $this->validateAttributeValues($data['attribute_value_ids'] ?? []);

        $variant = DB::transaction(function () use ($data, $product, $request) {
            $variant = $product->variants()->create([
                'sku' => $data['sku'],
                'barcode' => $data['barcode'] ?? null,
                'price' => $data['price'] ?? null,
                'cost_price' => $data['cost_price'] ?? null,
                'weight' => $data['weight'] ?? null,
                'stock' => '0.000',
                'reorder_level' => $data['reorder_level'] ?? 0,
                'is_active' => true,
            ]);
            $variant->attributeValues()->sync($data['attribute_value_ids'] ?? []);
            $openingStock = (float) ($data['opening_stock'] ?? 0);

            if ($openingStock > 0) {
                $location = StoreLocation::query()
                    ->whereKey($data['store_location_id'])
                    ->where('is_active', true)
                    ->first();
                if (! $location) {
                    throw ValidationException::withMessages([
                        'store_location_id' => ['Choose an active stock location.'],
                    ]);
                }
                $stockService = app(InventoryStockService::class);
                $balance = $stockService->add(
                    $product,
                    $location->id,
                    $stockService->milli($openingStock),
                    $variant->id,
                );
                $stockService->recordMovement(
                    $product,
                    $request->user()->id,
                    $location->id,
                    'opening_stock',
                    $stockService->milli($openingStock),
                    $variant->sku,
                    'Opening stock for product variant',
                    $balance,
                    $variant->id,
                );
            }

            return $variant->load('attributeValues.attribute:id,name,slug');
        });
        app(ChannelWebhookService::class)->productUpdated($product);
        if ($variant->price !== null) {
            app(ChannelWebhookService::class)->priceChanged($product);
        }

        return response()->json(['data' => $variant], 201);
    }

    public function update(Request $request, Product $product, ProductVariant $variant): JsonResponse
    {
        abort_unless($variant->product_id === $product->id, 404);
        $data = $request->validate([
            'sku' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('product_variants', 'sku')->ignore($variant->id)],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:100', Rule::unique('product_variants', 'barcode')->ignore($variant->id)],
            'price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'cost_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'weight' => ['sometimes', 'nullable', 'numeric', 'min:0', 'decimal:0,3'],
            'reorder_level' => ['sometimes', 'numeric', 'min:0', 'decimal:0,3'],
            'is_active' => ['sometimes', 'boolean'],
            'attribute_value_ids' => ['sometimes', 'array', 'max:30'],
            'attribute_value_ids.*' => ['required', 'integer', 'distinct', 'exists:product_attribute_values,id'],
        ]);
        if (array_key_exists('attribute_value_ids', $data)) {
            $this->validateAttributeValues($data['attribute_value_ids']);
        }
        $previousPrice = $variant->price;
        $attributeValueIds = $data['attribute_value_ids'] ?? null;
        unset($data['attribute_value_ids']);
        $variant->update($data);
        if ($attributeValueIds !== null) {
            $variant->attributeValues()->sync($attributeValueIds);
        }
        $variant = $variant->refresh()->load('attributeValues.attribute:id,name,slug');
        app(ChannelWebhookService::class)->productUpdated($product);
        if (array_key_exists('price', $data) && $previousPrice !== $variant->price) {
            app(ChannelWebhookService::class)->priceChanged($product);
        }

        return response()->json(['data' => $variant]);
    }

    public function destroy(Product $product, ProductVariant $variant): JsonResponse
    {
        abort_unless($variant->product_id === $product->id, 404);
        $variant->update(['is_active' => false]);
        app(ChannelWebhookService::class)->productUpdated($product);

        return response()->json(['data' => ['id' => $variant->id, 'is_active' => false]]);
    }

    private function validateAttributeValues(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $validCount = ProductAttributeValue::query()
            ->whereIn('id', $ids)
            ->whereHas('attribute', fn ($query) => $query->where('is_variant_attribute', true))
            ->count();
        if ($validCount !== count($ids)) {
            throw ValidationException::withMessages([
                'attribute_value_ids' => ['Choose values belonging to variant attributes.'],
            ]);
        }
    }
}
