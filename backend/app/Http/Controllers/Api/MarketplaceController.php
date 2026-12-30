<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerPaymentMethod;
use App\Models\Product;
use App\Models\ProviderIntegration;
use App\Models\Sale;
use App\Services\CustomerNotificationService;
use App\Services\InventoryStockService;
use App\Services\PaymentCheckoutService;
use App\Services\PaymentConfirmationService;
use App\Services\SaleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MarketplaceController extends Controller
{
    public function products(Request $request, InventoryStockService $stockService): JsonResponse
    {
        $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'q' => ['sometimes', 'string', 'max:120'],
            'category' => ['sometimes', 'string', 'max:120'],
            'featured' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'in:featured,newest,name,price_asc,price_desc'],
        ]);
        $primaryLocation = $stockService->primaryLocation();

        $products = Product::query()
            ->where('is_active', true)
            ->where('is_web_visible', true)
            ->with([
                'taxRates' => fn ($query) => $query
                    ->where('is_active', true)
                    ->orderBy('position')
                    ->orderBy('name'),
                'locationStocks',
                'variants' => fn ($query) => $query->where('is_active', true)->orderBy('sku'),
            ])
            ->when($request->filled('q'), function ($query) use ($request) {
                $term = '%'.$request->string('q').'%';
                $query->where(fn ($search) => $search
                    ->where('name', 'like', $term)
                    ->orWhere('sku', 'like', $term)
                    ->orWhere('barcode', 'like', $term));
            })
            ->when($request->filled('category'), function ($query) use ($request) {
                $category = trim($request->string('category')->toString());
                $categoryId = DB::table('categories')->where('slug', $category)->value('id');

                $query->where(function ($matches) use ($category, $categoryId) {
                    $matches->where('category', $category);
                    if ($categoryId) {
                        $matches->orWhere('category_id', $categoryId);
                    }
                });
            })
            ->when($request->boolean('featured'), fn ($query) => $query->where('is_featured', true))
            ->when($request->input('sort') === 'newest', fn ($query) => $query->orderByDesc('created_at'))
            ->when($request->input('sort') === 'name', fn ($query) => $query->orderBy('name'))
            ->when($request->input('sort') === 'price_asc', fn ($query) => $query->orderBy('price'))
            ->when($request->input('sort') === 'price_desc', fn ($query) => $query->orderByDesc('price'))
            ->when(
                ! in_array($request->input('sort'), ['newest', 'name', 'price_asc', 'price_desc'], true),
                fn ($query) => $query->orderByDesc('is_featured')->orderBy('name'),
            )
            ->paginate(min($request->integer('per_page', 25), 100))
            ->through(fn (Product $product) => $this->marketplaceProduct(
                $product,
                $primaryLocation->id,
                $primaryLocation->currency ?: 'GHS',
            ));

        return response()->json(['data' => $products]);
    }

    public function product(string $identifier, InventoryStockService $stockService): JsonResponse
    {
        $primaryLocation = $stockService->primaryLocation();
        $product = Product::query()
            ->where('is_active', true)
            ->where('is_web_visible', true)
            ->with([
                'taxRates' => fn ($query) => $query
                    ->where('is_active', true)
                    ->orderBy('position')
                    ->orderBy('name'),
                'locationStocks',
                'variants' => fn ($query) => $query->where('is_active', true)->orderBy('sku'),
            ])
            ->where(function ($query) use ($identifier) {
                if (ctype_digit($identifier)) {
                    $query->whereKey((int) $identifier);

                    return;
                }

                $query->where('slug', $identifier);
                if (preg_match('/^product-(\d+)$/', $identifier, $matches)) {
                    $query->orWhere('id', (int) $matches[1]);
                }
            })
            ->firstOrFail();

        return response()->json([
            'data' => $this->marketplaceProduct(
                $product,
                $primaryLocation->id,
                $primaryLocation->currency ?: 'GHS',
            ),
        ]);
    }

    public function paymentProvider(): JsonResponse
    {
        $integration = ProviderIntegration::query()
            ->where('category', 'payment')
            ->where('is_enabled', true)
            ->where('is_default', true)
            ->first();

        if (! $integration) {
            return response()->json(['message' => 'No enabled default payment provider is configured.'], 422);
        }

        $feeDisclosure = trim((string) ($integration->configuration['fee_disclosure'] ?? ''));
        if ($feeDisclosure === '') {
            return response()->json(['message' => 'The default payment provider fee disclosure is not configured.'], 422);
        }

        return response()->json([
            'data' => [
                'id' => $integration->id,
                'name' => $integration->name,
                'driver' => $integration->driver,
                'fee_disclosure' => $feeDisclosure,
            ],
        ]);
    }

    private function marketplaceProduct(Product $product, int $primaryLocationId, string $currency): array
    {
        $category = $product->category_id
            ? DB::table('categories')->where('id', $product->category_id)->first(['id', 'name', 'slug'])
            : null;
        $images = DB::table('product_media')
            ->where('product_id', $product->id)
            ->where('media_type', 'image')
            ->orderBy('sort_order')
            ->get(['disk', 'path', 'alt_text'])
            ->map(function (object $media) use ($product) {
                $url = Storage::disk($media->disk)->url($media->path);
                if (! Str::startsWith($url, ['http://', 'https://'])) {
                    $url = url($url);
                }

                return [
                    'url' => $url,
                    'alt' => $media->alt_text ?: $product->name,
                ];
            })
            ->values();

        return [
            'id' => $product->id,
            'name' => $product->name,
            'slug' => $product->slug ?: 'product-'.$product->id,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'category' => $category
                ? ['id' => $category->id, 'name' => $category->name, 'slug' => $category->slug]
                : ($product->category ? [
                    'id' => null,
                    'name' => $product->category,
                    'slug' => Str::slug($product->category),
                ] : null),
            'unit' => $product->unit,
            'price' => $product->price,
            'currency' => $currency,
            'available_stock' => $this->marketplaceAvailableStock($product, $primaryLocationId),
            'short_description' => $this->plainText($product->short_description),
            'description' => $this->plainText($product->description),
            'images' => $images,
            'variants' => $product->variants->map(fn ($variant) => [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'barcode' => $variant->barcode,
                'price' => $variant->price ?? $product->price,
            ])->values(),
            'is_featured' => (bool) $product->is_featured,
            'created_at' => $product->created_at,
            'tax_rates' => $product->taxRates->map(fn ($taxRate) => [
                'name' => $taxRate->name,
                'code' => $taxRate->code,
                'rate' => $taxRate->rate,
                'is_compound' => $taxRate->is_compound,
            ]),
        ];
    }

    private function plainText(?string $content): ?string
    {
        if ($content === null) {
            return null;
        }

        $text = html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\s+/', ' ', $text);

        return $text === null ? null : trim($text);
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
    ): JsonResponse {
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
            ->with(['items', 'rider:id,name'])
            ->firstOrFail();
        $payment = $sale->paymentTransactions()->latest('id')->first();

        return response()->json([
            'data' => [
                'sale_number' => $sale->sale_number,
                'tracking_token' => $sale->tracking_token,
                'status' => $sale->status,
                'payment_status' => $payment?->status,
                'subtotal' => $sale->subtotal,
                'tax_total' => $sale->tax_total,
                'shipping_total' => $sale->shipping_total,
                'discount_total' => $sale->discount_total,
                'total' => $sale->total,
                'currency' => $sale->currency,
                'delivery_status' => $sale->delivery_status,
                'carrier_name' => $sale->carrier_name,
                'carrier_tracking_number' => $sale->carrier_tracking_number,
                'rider_name' => $sale->rider?->name,
                'created_at' => $sale->created_at,
                'updated_at' => $sale->updated_at,
                'items' => $sale->items->map(fn ($item) => [
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'name' => $item->product_name,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'line_total' => $item->line_total,
                ]),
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

    public function initializeSavedPayment(
        Request $request,
        string $trackingToken,
        PaymentCheckoutService $checkoutService,
    ): JsonResponse {
        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:255'],
            'payment_method_id' => ['required', 'integer', 'exists:customer_payment_methods,id'],
        ]);
        $sale = Sale::query()
            ->where('source', 'marketplace')
            ->where('tracking_token', $trackingToken)
            ->firstOrFail();
        $method = CustomerPaymentMethod::query()
            ->whereKey($data['payment_method_id'])
            ->where('customer_id', $sale->customer_id)
            ->firstOrFail();

        $result = $checkoutService->startSaved(
            $sale,
            $method,
            $data['email'] ?? $sale->customer_email,
        );

        return response()->json(['data' => $result], 201);
    }

    public function verifyPayment(
        Request $request,
        string $trackingToken,
        PaymentConfirmationService $confirmationService,
    ): JsonResponse {
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:128'],
        ]);
        $sale = Sale::query()
            ->where('source', 'marketplace')
            ->where('tracking_token', $trackingToken)
            ->firstOrFail();
        $transaction = $sale->paymentTransactions()
            ->where(function ($query) use ($data) {
                $query->where(function ($paystack) use ($data) {
                    $paystack->where('provider', 'paystack')
                        ->where('provider_reference', $data['reference']);
                })->orWhere(function ($expressPay) use ($data) {
                    $expressPay->where('provider', 'expresspay')
                        ->where('provider_transaction_id', $data['reference']);
                });
            })
            ->first();

        if (! $transaction) {
            return response()->json(['message' => 'This payment reference does not belong to the order.'], 404);
        }

        if ($transaction->provider === 'paystack') {
            $confirmationService->confirmPaystackReference(
                $transaction->provider_reference,
                (int) $transaction->provider_integration_id,
            );
        } elseif ($transaction->provider === 'expresspay') {
            $confirmationService->confirmExpressPayToken(
                $data['reference'],
                (int) $transaction->provider_integration_id,
            );
        }
        $transaction->refresh();
        $sale->refresh();

        return response()->json([
            'data' => [
                'sale_number' => $sale->sale_number,
                'status' => $sale->status,
                'payment_status' => $transaction->status,
                'reference' => $transaction->provider_reference,
                'total' => $sale->total,
                'currency' => $sale->currency,
            ],
        ]);
    }
}
