<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseOrder;
use App\Models\StoreLocation;
use App\Models\SupplierProduct;
use App\Services\InventoryStockService;
use App\Services\AccountingPostingService;
use App\Services\CurrencyService;
use App\Services\SmtpEmailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class PurchaseOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', Rule::in(['draft', 'ordered', 'partially_received', 'received', 'cancelled'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'data' => PurchaseOrder::query()
                ->with(['supplier:id,name', 'creator:id,name', 'location:id,name,code'])
                ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
                ->latest()
                ->paginate(min($request->integer('per_page', 25), 100)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'store_location_id' => ['sometimes', 'integer', 'exists:store_locations,id'],
            'currency' => ['sometimes', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.product_variant_id' => ['sometimes', 'nullable', 'integer', 'exists:product_variants,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
        ]);
        $itemKeys = collect($data['items'])->map(fn ($item) => $item['product_id'].':'.($item['product_variant_id'] ?? 'base'));
        if ($itemKeys->unique()->count() !== $itemKeys->count()) {
            throw ValidationException::withMessages([
                'items' => ['A product or variant may only appear once on a purchase order.'],
            ]);
        }
        $stockService = app(InventoryStockService::class);
        $locationId = $data['store_location_id'] ?? $stockService->primaryLocation()->id;
        if (! StoreLocation::query()->whereKey($locationId)->where('is_active', true)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'store_location_id' => ['Choose an active store location.'],
            ]);
        }

        $currencyService = app(CurrencyService::class);
        $currencyCode = strtoupper($data['currency'] ?? $currencyService->baseCurrency()->code);
        $exchangeRate = $currencyService->rateToBase($currencyCode);
        $order = DB::transaction(function () use ($data, $request, $locationId, $currencyCode, $exchangeRate) {
            $lines = collect($data['items'])->map(function (array $item) {
                $product = Product::findOrFail($item['product_id']);
                if (! empty($item['product_variant_id'])) {
                    $variantIsValid = ProductVariant::query()
                        ->where('product_id', $product->id)
                        ->where('is_active', true)
                        ->whereKey($item['product_variant_id'])
                        ->exists();
                    if (! $variantIsValid) {
                        throw ValidationException::withMessages([
                            'items' => ['Each variant must belong to its product and be active.'],
                        ]);
                    }
                }
                $cents = (int) round((float) $item['unit_cost'] * (float) $item['quantity'] * 100);

                return [
                    ...$item,
                    'name' => $product->name,
                    'line_total' => $cents,
                ];
            });
            $subtotalCents = (int) $lines->sum('line_total');
            $order = PurchaseOrder::create([
                'order_number' => 'PO-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
                'supplier_id' => $data['supplier_id'],
                'store_location_id' => $locationId,
                'currency' => $currencyCode,
                'exchange_rate' => number_format($exchangeRate, 8, '.', ''),
                'created_by' => $request->user()->id,
                'status' => 'draft',
                'subtotal' => number_format($subtotalCents / 100, 2, '.', ''),
                'tax_total' => '0.00',
                'total' => number_format($subtotalCents / 100, 2, '.', ''),
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($lines as $item) {
                $order->items()->create([
                    'product_id' => $item['product_id'],
                    'product_variant_id' => $item['product_variant_id'] ?? null,
                    'quantity_ordered' => $item['quantity'],
                    'quantity_received' => 0,
                    'unit_cost' => $item['unit_cost'],
                    'line_total' => number_format($item['line_total'] / 100, 2, '.', ''),
                ]);
                $supplierProductQuery = SupplierProduct::query()
                    ->where('supplier_id', $order->supplier_id)
                    ->where('product_id', $item['product_id']);
                $variantId = $item['product_variant_id'] ?? null;
                $variantId
                    ? $supplierProductQuery->where('product_variant_id', $variantId)
                    : $supplierProductQuery->whereNull('product_variant_id');
                $supplierProduct = $supplierProductQuery->first();
                if ($supplierProduct) {
                    $supplierProduct->update(['unit_cost' => $item['unit_cost']]);
                } else {
                    SupplierProduct::create([
                        'supplier_id' => $order->supplier_id,
                        'product_id' => $item['product_id'],
                        'product_variant_id' => $variantId,
                        'supplier_sku' => null,
                        'unit_cost' => $item['unit_cost'],
                        'minimum_order_quantity' => 1,
                        'is_preferred' => false,
                        'is_active' => true,
                    ]);
                }
            }

            return $order->load([
                'items.product:id,name,sku',
                'items.product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
                'items.variant:id,product_id,sku',
                'supplier:id,name',
                'creator:id,name',
                'location:id,name,code',
            ]);
        });

        return response()->json(['data' => $order], 201);
    }

    public function show(PurchaseOrder $purchaseOrder): JsonResponse
    {
        return response()->json([
            'data' => $purchaseOrder->load([
                'items.product',
                'items.product.media',
                'items.variant',
                'supplier',
                'creator:id,name',
                'location:id,name,code',
                'receipts.items.product',
                'receipts.items.product.media',
                'receipts.items.variant',
            ]),
        ]);
    }

    public function send(PurchaseOrder $purchaseOrder, SmtpEmailService $emailService): JsonResponse
    {
        if ($purchaseOrder->status !== 'draft') {
            throw ValidationException::withMessages(['status' => ['Only draft orders can be sent to a supplier.']]);
        }

        $purchaseOrder->update(['status' => 'ordered', 'ordered_at' => now()]);
        $portalAccount = $purchaseOrder->supplier->portalAccount;
        $notification = ['sent' => false, 'message' => null];
        if ($portalAccount?->is_active && $portalAccount->is_activated) {
            try {
                $notification['sent'] = $emailService->sendSupplierPurchaseOrder($portalAccount, $purchaseOrder);
                $notification['message'] = $notification['sent']
                    ? null
                    : 'No enabled SMTP integration is configured; the order is available in the supplier portal.';
            } catch (Throwable $exception) {
                report($exception);
                $notification['message'] = 'The order was marked as sent, but email notification failed. Please contact the supplier or retry after checking email settings.';
            }
        }

        $data = $purchaseOrder->refresh()->toArray();
        $data['supplier_notification'] = $notification;

        return response()->json(['data' => $data]);
    }

    public function receive(
        Request $request,
        PurchaseOrder $purchaseOrder,
        InventoryStockService $stockService,
        AccountingPostingService $accountingPostingService,
    ): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.purchase_order_item_id' => [
                'required',
                'integer',
                'distinct',
                'exists:purchase_order_items,id',
            ],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $receipt = DB::transaction(function () use ($purchaseOrder, $data, $request, $stockService, $accountingPostingService) {
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($purchaseOrder->id);
            if (! in_array($order->status, ['ordered', 'partially_received'], true)) {
                throw ValidationException::withMessages(['status' => ['Only ordered purchase orders can be received.']]);
            }

            $locationId = $order->store_location_id ?? $stockService->primaryLocation()->id;
            if (! StoreLocation::query()->whereKey($locationId)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages([
                    'store_location_id' => ['The purchase order location is inactive. Choose an active receiving location.'],
                ]);
            }

            $receipt = PurchaseReceipt::create([
                'receipt_number' => 'GRN-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
                'purchase_order_id' => $order->id,
                'store_location_id' => $locationId,
                'received_by' => $request->user()->id,
                'received_at' => now(),
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($data['items'] as $receivedLine) {
                $item = $order->items()
                    ->lockForUpdate()
                    ->findOrFail($receivedLine['purchase_order_item_id']);
                $item->loadMissing(['product:id,name,sku', 'variant:id,product_id,sku']);
                $remaining = (int) round(((float) $item->quantity_ordered - (float) $item->quantity_received) * 1000);
                $receivedMilliUnits = (int) round((float) $receivedLine['quantity'] * 1000);

                if ($receivedMilliUnits > $remaining) {
                    throw ValidationException::withMessages([
                        'items' => ["Cannot receive more than the remaining quantity of {$item->product->name}."],
                    ]);
                }

                $product = $stockService->lockProduct($item->product_id);
                $quantity = $stockService->formatMilli($receivedMilliUnits);
                $balance = $stockService->add($product, $locationId, $receivedMilliUnits, $item->product_variant_id);
                $item->increment('quantity_received', $quantity);
                $receipt->items()->create([
                    'purchase_order_item_id' => $item->id,
                    'product_id' => $product->id,
                    'product_variant_id' => $item->product_variant_id,
                    'quantity' => $quantity,
                    'unit_cost' => $item->unit_cost,
                ]);
                $stockService->recordMovement(
                    $product,
                    $request->user()->id,
                    $locationId,
                    'purchase_receipt',
                    $receivedMilliUnits,
                    $receipt->receipt_number,
                    "Received purchase order {$order->order_number} from {$order->supplier->name}",
                    $balance,
                    $item->product_variant_id,
                );
            }

            $items = $order->items()->get();
            $fullyReceived = $items->every(fn ($item) => (int) round((float) $item->quantity_received * 1000) >= (int) round((float) $item->quantity_ordered * 1000));
            $partiallyReceived = $items->contains(fn ($item) => (float) $item->quantity_received > 0);

            $order->update([
                'status' => $fullyReceived ? 'received' : ($partiallyReceived ? 'partially_received' : 'ordered'),
                'received_at' => $fullyReceived ? now() : null,
            ]);
            $accountingPostingService->recordPurchaseReceipt($receipt);

            return $receipt->load([
                'items.product',
                'items.product.media',
                'items.variant',
                'location:id,name,code',
                'receiver:id,name',
            ]);
        });

        return response()->json([
            'data' => $purchaseOrder->refresh()->load([
                'items.product',
                'items.product.media',
                'items.variant',
                'supplier',
                'location:id,name,code',
            ]),
            'receipt' => $receipt,
        ]);
    }
}
