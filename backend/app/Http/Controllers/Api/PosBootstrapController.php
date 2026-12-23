<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PosCatalogSnapshot;
use App\Models\LocationStock;
use App\Models\Product;
use App\Models\StoreLocation;
use App\Models\Currency;
use App\Services\InventoryStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PosBootstrapController extends Controller
{
    public function __invoke(Request $request, InventoryStockService $stockService): JsonResponse
    {
        $data = $request->validate([
            'store_location_id' => ['sometimes', 'integer', 'exists:store_locations,id'],
        ]);
        $location = isset($data['store_location_id'])
            ? StoreLocation::query()
                ->whereKey($data['store_location_id'])
                ->where('is_active', true)
                ->first()
            : $stockService->primaryLocation();

        if (! $location) {
            throw ValidationException::withMessages([
                'store_location_id' => ['Choose an active store location.'],
            ]);
        }

        $currencies = Currency::query()
            ->where('is_active', true)
            ->where(function ($query) {
                $query->where('is_base', true)->orWhereHas('exchangeRates', fn ($rates) => $rates->where('effective_at', '<=', now()));
            })
            ->orderByDesc('is_base')
            ->orderBy('code')
            ->get()
            ->map(fn (Currency $currency) => [
                'code' => $currency->code,
                'name' => $currency->name,
                'symbol' => $currency->symbol,
                'decimal_places' => $currency->decimal_places,
                'is_base' => $currency->is_base,
                'rate_to_base' => $currency->is_base
                    ? '1.00000000'
                    : $currency->exchangeRates()
                        ->where('effective_at', '<=', now())
                        ->latest('effective_at')
                        ->value('rate_to_base'),
            ])
            ->values();
        $ratesByCurrency = $currencies->keyBy('code')->map(fn (array $currency) => (float) $currency['rate_to_base']);

        $products = Product::query()
            ->where('is_active', true)
            ->with([
                'taxRates' => fn ($query) => $query
                    ->where('is_active', true)
                    ->orderBy('position')
                    ->orderBy('id'),
                'media' => fn ($query) => $query
                    ->where('media_type', 'image')
                    ->orderBy('sort_order')
                    ->orderBy('id'),
                'locationStocks',
                'variants.attributeValues.attribute',
            ])
            ->orderBy('id')
            ->get();
        $variantIds = $products->flatMap(fn (Product $product) => $product->variants->pluck('id'));
        $variantStocks = LocationStock::query()
            ->where('store_location_id', $location->id)
            ->whereIn('product_variant_id', $variantIds)
            ->get()
            ->keyBy('product_variant_id');
        $catalog = $products
            ->map(function (Product $product) use ($location, $variantStocks, $ratesByCurrency) {
                $balance = $product->locationStocks->firstWhere('store_location_id', $location->id);
                $availableQuantity = $product->locationStocks->isEmpty()
                    ? $product->stock
                    : number_format(
                        (float) ($balance?->stock ?? 0) - (float) ($balance?->reserved_stock ?? 0),
                        3,
                        '.',
                        '',
                    );
                $variants = $product->variants
                    ->where('is_active', true)
                    ->map(function ($variant) use ($variantStocks, $product, $ratesByCurrency) {
                        $variantBalance = $variantStocks->get($variant->id);

                        return [
                            'id' => $variant->id,
                            'sku' => $variant->sku,
                            'barcode' => $variant->barcode,
                            'unit_price' => $variant->price ?? $product->price,
                            'unit_price_by_currency' => $ratesByCurrency->map(fn (float $rate) => number_format((float) ($variant->price ?? $product->price) / $rate, 2, '.', ''))->all(),
                            'available_quantity' => number_format(
                                (float) ($variantBalance?->stock ?? 0) - (float) ($variantBalance?->reserved_stock ?? 0),
                                3,
                                '.',
                                '',
                            ),
                            'attributes' => $variant->attributeValues->map(fn ($value) => [
                                'name' => $value->attribute->name,
                                'value' => $value->value,
                            ])->values()->all(),
                        ];
                    })->values()->all();

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'barcode' => $product->barcode,
                    'unit' => $product->unit,
                    'unit_price' => $product->price,
                    'unit_price_by_currency' => $ratesByCurrency->map(fn (float $rate) => number_format((float) $product->price / $rate, 2, '.', ''))->all(),
                    'available_quantity' => $availableQuantity,
                    'image' => $product->media->first()
                        ? [
                            'url' => $product->media->first()->url,
                            'alt_text' => $product->media->first()->alt_text ?: $product->name,
                        ]
                        : null,
                    'variants' => $variants,
                    'tax_rates' => $product->taxRates->map(fn ($taxRate) => [
                        'name' => $taxRate->name,
                        'code' => $taxRate->code,
                        'rate' => $taxRate->rate,
                        'is_compound' => $taxRate->is_compound,
                    ])->values()->all(),
                ];
            })
            ->values()
            ->all();

        $snapshot = DB::transaction(fn () => PosCatalogSnapshot::create([
            'id' => (string) Str::uuid(),
            'store_location_id' => $location->id,
            'created_by' => $request->user()->id,
            'product_count' => count($catalog),
            'catalog' => $catalog,
        ]));

        return response()->json([
            'data' => [
                'catalog_snapshot_id' => $snapshot->id,
                'created_at' => $snapshot->created_at,
                'location' => $location,
                'currencies' => $currencies,
                'products' => $catalog,
            ],
        ]);
    }
}
