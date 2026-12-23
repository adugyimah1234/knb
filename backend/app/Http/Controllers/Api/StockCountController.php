<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StockCount;
use App\Models\StockCountItem;
use App\Models\ProductVariant;
use App\Models\StoreLocation;
use App\Services\InventoryStockService;
use App\Services\AccountingPostingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StockCountController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', Rule::in(['draft', 'counting', 'submitted', 'approved', 'cancelled'])],
            'store_location_id' => ['sometimes', 'integer', 'exists:store_locations,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $counts = StockCount::query()
            ->with(['location:id,name,code', 'creator:id,name', 'approver:id,name'])
            ->withCount('items')
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->when($request->filled('store_location_id'), fn ($query) => $query->where('store_location_id', $request->integer('store_location_id')))
            ->latest()
            ->paginate(min($request->integer('per_page', 25), 100));

        return response()->json(['data' => $counts]);
    }

    public function store(Request $request, InventoryStockService $stockService): JsonResponse
    {
        $data = $request->validate([
            'store_location_id' => ['required', 'integer', 'exists:store_locations,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.product_variant_id' => ['sometimes', 'nullable', 'integer', 'exists:product_variants,id'],
        ]);
        $keys = collect($data['items'])->map(fn ($item) => $item['product_id'].':'.($item['product_variant_id'] ?? 'base'));
        if ($keys->unique()->count() !== $keys->count()) {
            throw ValidationException::withMessages([
                'items' => ['A product or variant may only appear once in a stock count.'],
            ]);
        }

        if (! StoreLocation::query()->whereKey($data['store_location_id'])->where('is_active', true)->exists()) {
            throw ValidationException::withMessages([
                'store_location_id' => ['Choose an active store location.'],
            ]);
        }

        $count = DB::transaction(function () use ($data, $request, $stockService) {
            $count = StockCount::create([
                'store_location_id' => $data['store_location_id'],
                'created_by' => $request->user()->id,
                'count_number' => 'SC-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
                'status' => 'draft',
                'notes' => $data['notes'] ?? null,
            ]);

            $items = collect($data['items'])
                ->sortBy(fn ($item) => sprintf('%010d:%010d', $item['product_id'], $item['product_variant_id'] ?? 0));
            foreach ($items as $line) {
                $product = $stockService->lockProduct((int) $line['product_id']);
                $variantId = $line['product_variant_id'] ?? null;
                if ($variantId !== null) {
                    $variantIsValid = ProductVariant::query()
                        ->where('product_id', $product->id)
                        ->where('is_active', true)
                        ->whereKey($variantId)
                        ->exists();
                    if (! $variantIsValid) {
                        throw ValidationException::withMessages([
                            'items' => ['Each variant must belong to its product and be active.'],
                        ]);
                    }
                }
                $balance = $stockService->balanceForUpdate($product, $count->store_location_id, $variantId);
                $systemQuantity = $stockService->milli($balance->stock);
                $count->items()->create([
                    'product_id' => $product->id,
                    'product_variant_id' => $variantId,
                    'system_quantity' => $stockService->formatMilli($systemQuantity),
                    'counted_quantity' => $stockService->formatMilli($systemQuantity),
                    'difference' => '0.000',
                ]);
            }

            return $count->load([
                'location:id,name,code',
                'creator:id,name',
                'items.product:id,name,sku,unit',
                'items.product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
                'items.variant:id,product_id,sku',
            ]);
        });

        return response()->json(['data' => $count], 201);
    }

    public function show(StockCount $stockCount): JsonResponse
    {
        return response()->json([
            'data' => $stockCount->load([
                'location:id,name,code',
                'creator:id,name',
                'approver:id,name',
                'items.product:id,name,sku,unit',
                'items.product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
                'items.variant:id,product_id,sku',
            ]),
        ]);
    }

    public function start(StockCount $stockCount, InventoryStockService $stockService): JsonResponse
    {
        $count = DB::transaction(function () use ($stockCount, $stockService) {
            $count = StockCount::query()->lockForUpdate()->findOrFail($stockCount->id);
            if ($count->status !== 'draft') {
                throw ValidationException::withMessages(['status' => ['Only draft counts can be started.']]);
            }

            foreach ($count->items()->orderBy('product_id')->orderBy('product_variant_id')->lockForUpdate()->get() as $item) {
                $product = $stockService->lockProduct($item->product_id);
                $balance = $stockService->balanceForUpdate($product, $count->store_location_id, $item->product_variant_id);
                $systemMilli = $stockService->milli($balance->stock);
                $item->update([
                    'system_quantity' => $stockService->formatMilli($systemMilli),
                    'counted_quantity' => $stockService->formatMilli($systemMilli),
                    'difference' => '0.000',
                    'counted_at' => null,
                ]);
            }

            $count->update(['status' => 'counting', 'started_at' => now()]);

            return $count->refresh();
        });

        return response()->json(['data' => $count->load([
            'location',
            'items.product',
            'items.product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
            'items.variant',
        ])]);
    }

    public function updateItem(
        Request $request,
        StockCount $stockCount,
        StockCountItem $stockCountItem,
        InventoryStockService $stockService,
    ): JsonResponse {
        $data = $request->validate([
            'counted_quantity' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $item = DB::transaction(function () use ($stockCount, $stockCountItem, $data, $stockService) {
            $count = StockCount::query()->lockForUpdate()->findOrFail($stockCount->id);
            if ($count->status !== 'counting') {
                throw ValidationException::withMessages(['status' => ['Items can only be updated while a count is in progress.']]);
            }

            $item = $count->items()->lockForUpdate()->findOrFail($stockCountItem->id);
            $product = $stockService->lockProduct($item->product_id);
            $balance = $stockService->balanceForUpdate($product, $count->store_location_id, $item->product_variant_id);
            $countedMilli = $stockService->milli($data['counted_quantity']);
            $systemMilli = $stockService->milli($balance->stock);
            $item->update([
                'system_quantity' => $stockService->formatMilli($systemMilli),
                'counted_quantity' => $stockService->formatMilli($countedMilli),
                'difference' => $stockService->formatMilli($countedMilli - $systemMilli),
                'note' => $data['note'] ?? null,
                'counted_at' => now(),
            ]);

            return $item->refresh()->load([
                'product:id,name,sku,unit',
                'product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
                'variant:id,product_id,sku',
            ]);
        });

        return response()->json(['data' => $item]);
    }

    public function submit(StockCount $stockCount): JsonResponse
    {
        $count = DB::transaction(function () use ($stockCount) {
            $count = StockCount::query()->lockForUpdate()->findOrFail($stockCount->id);
            if ($count->status !== 'counting') {
                throw ValidationException::withMessages(['status' => ['Only active counts can be submitted.']]);
            }

            $items = $count->items()->lockForUpdate()->get();
            if ($items->isEmpty() || $items->contains(fn ($item) => $item->counted_at === null)) {
                throw ValidationException::withMessages([
                    'items' => ['Record a physical count for every item before submitting.'],
                ]);
            }

            $count->update(['status' => 'submitted', 'completed_at' => now()]);

            return $count->refresh();
        });

        return response()->json(['data' => $count->load([
            'location',
            'items.product',
            'items.product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
            'items.variant',
        ])]);
    }

    public function approve(
        Request $request,
        StockCount $stockCount,
        InventoryStockService $stockService,
        AccountingPostingService $accountingPostingService,
    ): JsonResponse {
        $count = DB::transaction(function () use ($request, $stockCount, $stockService, $accountingPostingService) {
            $count = StockCount::query()->lockForUpdate()->findOrFail($stockCount->id);
            if ($count->status !== 'submitted') {
                throw ValidationException::withMessages(['status' => ['Only submitted counts can be approved.']]);
            }
            if ($count->created_by === $request->user()->id) {
                throw ValidationException::withMessages([
                    'approver' => ['A different authorized user must approve this stock count.'],
                ]);
            }

            foreach ($count->items()->orderBy('product_id')->orderBy('product_variant_id')->lockForUpdate()->get() as $item) {
                $differenceMilli = $stockService->milli($item->difference);
                if ($differenceMilli === 0) {
                    continue;
                }

                $product = $stockService->lockProduct($item->product_id);
                $balance = $stockService->balanceForUpdate($product, $count->store_location_id, $item->product_variant_id);
                if ($stockService->milli($balance->stock) !== $stockService->milli($item->system_quantity)) {
                    throw ValidationException::withMessages([
                        'items' => ["Stock changed after {$item->product->name} was counted. Recount it before approval."],
                    ]);
                }

                if ($differenceMilli > 0) {
                    $balance = $stockService->add($product, $count->store_location_id, $differenceMilli, $item->product_variant_id);
                } else {
                    $balance = $stockService->remove($product, $count->store_location_id, abs($differenceMilli), $item->product_variant_id);
                }
                $movement = $stockService->recordMovement(
                    $product,
                    $request->user()->id,
                    $count->store_location_id,
                    'stock_count_adjustment',
                    $differenceMilli,
                    $count->count_number,
                    $item->note ?: "Approved stock count variance for {$count->count_number}",
                    $balance,
                    $item->product_variant_id,
                    $stockService->unitCost($product, $item->product_variant_id),
                );
                $accountingPostingService->recordStockAdjustment($movement);
            }

            $count->update([
                'status' => 'approved',
                'approved_by' => $request->user()->id,
            ]);

            return $count->refresh();
        });

        return response()->json(['data' => $count->load([
            'location',
            'creator:id,name',
            'approver:id,name',
            'items.product',
            'items.product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
            'items.variant',
        ])]);
    }

    public function cancel(Request $request, StockCount $stockCount): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        $count = DB::transaction(function () use ($stockCount, $data) {
            $count = StockCount::query()->lockForUpdate()->findOrFail($stockCount->id);
            if (in_array($count->status, ['approved', 'cancelled'], true)) {
                throw ValidationException::withMessages(['status' => ['Approved or cancelled counts cannot be cancelled.']]);
            }

            $count->update([
                'status' => 'cancelled',
                'cancellation_reason' => $data['reason'],
                'cancelled_at' => now(),
            ]);

            return $count->refresh();
        });

        return response()->json(['data' => $count->load([
            'location',
            'items.product',
            'items.product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
            'items.variant',
        ])]);
    }
}
