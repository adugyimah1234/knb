<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sale;
use App\Services\SaleService;
use App\Services\PaymentCheckoutService;
use App\Services\CustomerNotificationService;
use App\Services\InventoryStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class MarketplaceController extends Controller
{
    public function products(Request $request, InventoryStockService $stockService): JsonResponse
    {
        $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $primaryLocationId = $stockService->primaryLocation()->id;

        $products = Product::query()
            ->where('is_active', true)
            ->with([
                'taxRates' => fn ($query) => $query
                    ->where('is_active', true)
                    ->orderBy('position')
                    ->orderBy('name'),
                'locationStocks',
            ])
            ->when($request->filled('q'), function ($query) use ($request) {
                $term = '%'.$request->string('q').'%';
                $query->where(fn ($search) => $search
                    ->where('name', 'like', $term)
                    ->orWhere('sku', 'like', $term)
                    ->orWhere('barcode', 'like', $term));
            })
            ->orderBy('name')
            ->paginate(min($request->integer('per_page', 25), 100))
            ->through(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'barcode' => $product->barcode,
                'category' => $product->category,
                'unit' => $product->unit,
                'price' => $product->price,
                'available_stock' => $this->marketplaceAvailableStock($product, $primaryLocationId),
                'tax_rates' => $product->taxRates->map(fn ($taxRate) => [
                    'name' => $taxRate->name,
                    'code' => $taxRate->code,
                    'rate' => $taxRate->rate,
                    'is_compound' => $taxRate->is_compound,
                ]),
            ]);

        return response()->json(['data' => $products]);
    }

    private function marketplaceAvailableStock(Product $product, int $primaryLocationId): string
    {
        if ($product->locationStocks->isEmpty()) {
            return $product->stock;
        }

        $balance = $product->locationStocks->firstWhere('store_location_id', $primaryLocationId);

        return number_format(
            (float) ($balance?->stock ?? 0) - (float) ($balance?->reserved_stock ?? 0),
            3,
            '.',
            '',
        );
    }

    public function createOrder(
        Request $request,
        SaleService $saleService,
        CustomerNotificationService $notificationService,
    ): JsonResponse
    {
        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_phone' => ['required', 'string', 'max:32'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
        ]);

        $sale = $saleService->create([
            ...$data,
            'payment_method' => 'online',
            'status' => 'pending',
            'source' => 'marketplace',
            'delivery_status' => 'pending',
            'tracking_token' => (string) Str::uuid(),
        ], null);
        $notificationService->queueSaleEvent($sale, 'marketplace_order_created');

        return response()->json([
            'data' => [
                'sale_number' => $sale->sale_number,
                'status' => $sale->status,
                'total' => $sale->total,
                'tracking_token' => $sale->tracking_token,
            ],
        ], 201);
    }

    public function trackOrder(string $trackingToken): JsonResponse
    {
        $sale = Sale::query()
            ->where('source', 'marketplace')
            ->where('tracking_token', $trackingToken)
            ->firstOrFail();

        return response()->json([
            'data' => [
                'sale_number' => $sale->sale_number,
                'status' => $sale->status,
                'delivery_status' => $sale->delivery_status,
                'updated_at' => $sale->updated_at,
            ],
        ]);
    }

    public function initializePayment(Request $request, string $trackingToken, PaymentCheckoutService $checkoutService): JsonResponse
    {
        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:255'],
            'provider_integration_id' => ['nullable', 'integer', 'exists:provider_integrations,id'],
        ]);
        $sale = Sale::query()
            ->where('source', 'marketplace')
            ->where('tracking_token', $trackingToken)
            ->firstOrFail();

        if ($sale->status !== 'pending') {
            return response()->json(['message' => 'Only pending orders can start a payment.'], 422);
        }

        $email = $data['email'] ?? $sale->customer_email;
        $result = $checkoutService->start(
            $sale,
            $email,
            $data['provider_integration_id'] ?? null,
        );

        return response()->json(['data' => $result], 201);
    }
}
