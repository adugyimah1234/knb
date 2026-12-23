<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryTransfer;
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

class InventoryTransferController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', Rule::in(['requested', 'approved', 'in_transit', 'received', 'cancelled'])],
            'store_location_id' => ['sometimes', 'integer', 'exists:store_locations,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $transfers = InventoryTransfer::query()
            ->with([
                'fromLocation:id,name,code',
                'toLocation:id,name,code',
                'creator:id,name',
                'items.product:id,name,sku',
                'items.product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
                'items.variant:id,product_id,sku',
            ])
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->when($request->filled('store_location_id'), function ($query) use ($request) {
                $locationId = $request->integer('store_location_id');
                $query->where(fn ($locations) => $locations
                    ->where('from_location_id', $locationId)
                    ->orWhere('to_location_id', $locationId));
            })
            ->latest()
            ->paginate(min($request->integer('per_page', 25), 100));

        return response()->json(['data' => $transfers]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from_location_id' => ['required', 'integer', 'exists:store_locations,id', 'different:to_location_id'],
            'to_location_id' => ['required', 'integer', 'exists:store_locations,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.product_variant_id' => ['sometimes', 'nullable', 'integer', 'exists:product_variants,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
        ]);
        $itemKeys = collect($data['items'])->map(fn ($item) => $item['product_id'].':'.($item['product_variant_id'] ?? 'base'));
        if ($itemKeys->unique()->count() !== $itemKeys->count()) {
            throw ValidationException::withMessages([
                'items' => ['A product or variant may only appear once in a transfer.'],
            ]);
        }

        $activeLocationIds = StoreLocation::query()
            ->whereIn('id', [$data['from_location_id'], $data['to_location_id']])
            ->where('is_active', true)
            ->pluck('id')
            ->all();
        if (count($activeLocationIds) !== 2) {
            throw ValidationException::withMessages([
                'from_location_id' => ['Both transfer locations must be active.'],
            ]);
        }

        $transfer = DB::transaction(function () use ($data, $request) {
            $transfer = InventoryTransfer::create([
                'transfer_number' => 'TR-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
                'from_location_id' => $data['from_location_id'],
                'to_location_id' => $data['to_location_id'],
                'created_by' => $request->user()->id,
                'status' => 'requested',
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($data['items'] as $line) {
                if (! empty($line['product_variant_id'])) {
                    $variantIsValid = ProductVariant::query()
                        ->where('product_id', $line['product_id'])
                        ->where('is_active', true)
                        ->whereKey($line['product_variant_id'])
                        ->exists();
                    if (! $variantIsValid) {
                        throw ValidationException::withMessages([
                            'items' => ['Each variant must belong to its product and be active.'],
                        ]);
                    }
                }
                $transfer->items()->create([
                    'product_id' => $line['product_id'],
                    'product_variant_id' => $line['product_variant_id'] ?? null,
                    'requested_quantity' => $line['quantity'],
                    'dispatched_quantity' => 0,
                    'received_quantity' => 0,
                ]);
            }

            return $transfer->load([
                'fromLocation:id,name,code',
                'toLocation:id,name,code',
                'creator:id,name',
                'items.product:id,name,sku',
                'items.product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
                'items.variant:id,product_id,sku',
            ]);
        });

        return response()->json(['data' => $transfer], 201);
    }

    public function show(InventoryTransfer $inventoryTransfer): JsonResponse
    {
        return response()->json([
            'data' => $inventoryTransfer->load([
                'fromLocation:id,name,code',
                'toLocation:id,name,code',
                'creator:id,name',
                'approver:id,name',
                'dispatcher:id,name',
                'receiver:id,name',
                'items.product:id,name,sku,unit',
                'items.product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
                'items.variant:id,product_id,sku',
            ]),
        ]);
    }

    public function approve(
        Request $request,
        InventoryTransfer $inventoryTransfer,
        InventoryStockService $stockService,
    ): JsonResponse {
        $transfer = DB::transaction(function () use ($request, $inventoryTransfer, $stockService) {
            $transfer = InventoryTransfer::query()->lockForUpdate()->findOrFail($inventoryTransfer->id);
            if ($transfer->status !== 'requested') {
                throw ValidationException::withMessages(['status' => ['Only requested transfers can be approved.']]);
            }

            $items = $transfer->items()->orderBy('product_id')->orderBy('product_variant_id')->lockForUpdate()->get();
            foreach ($items as $item) {
                $product = $stockService->lockProduct($item->product_id);
                $stockService->reserve(
                    $product,
                    $transfer->from_location_id,
                    $stockService->milli($item->requested_quantity),
                    $item->product_variant_id,
                );
            }

            $transfer->update([
                'status' => 'approved',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);

            return $transfer->refresh();
        });

        return response()->json(['data' => $transfer->load([
            'items.product',
            'items.product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
            'items.variant',
            'fromLocation',
            'toLocation',
        ])]);
    }

    public function dispatch(
        Request $request,
        InventoryTransfer $inventoryTransfer,
        InventoryStockService $stockService,
    ): JsonResponse {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.inventory_transfer_item_id' => [
                'required',
                'integer',
                'distinct',
                'exists:inventory_transfer_items,id',
            ],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
        ]);

        $transfer = DB::transaction(function () use ($request, $inventoryTransfer, $data, $stockService) {
            $transfer = InventoryTransfer::query()->lockForUpdate()->findOrFail($inventoryTransfer->id);
            if ($transfer->status !== 'approved') {
                throw ValidationException::withMessages(['status' => ['Only approved transfers can be dispatched.']]);
            }

            $quantities = collect($data['items'])->keyBy('inventory_transfer_item_id');
            $items = $transfer->items()->orderBy('product_id')->orderBy('product_variant_id')->lockForUpdate()->get();
            if ($quantities->count() !== $items->count() || $items->contains(fn ($item) => ! $quantities->has($item->id))) {
                throw ValidationException::withMessages([
                    'items' => ['Dispatch quantities must be supplied for every transfer item.'],
                ]);
            }

            foreach ($items as $item) {
                $quantityMilli = $stockService->milli($quantities[$item->id]['quantity']);
                $requestedMilli = $stockService->milli($item->requested_quantity);
                if ($quantityMilli > $requestedMilli) {
                    throw ValidationException::withMessages([
                        'items' => ["Dispatched quantity cannot exceed the requested quantity for {$item->product->name}."],
                    ]);
                }

                $product = $stockService->lockProduct($item->product_id);
                $balance = $stockService->shipReserved(
                    $product,
                    $transfer->from_location_id,
                    $requestedMilli,
                    $quantityMilli,
                    $item->product_variant_id,
                );
                $unitCostSnapshot = $stockService->unitCost($product, $item->product_variant_id);
                $item->update([
                    'dispatched_quantity' => $stockService->formatMilli($quantityMilli),
                    'unit_cost_snapshot' => $unitCostSnapshot,
                ]);
                $stockService->recordMovement(
                    $product,
                    $request->user()->id,
                    $transfer->from_location_id,
                    'transfer_out',
                    -$quantityMilli,
                    $transfer->transfer_number,
                    'Dispatched to '.$transfer->toLocation()->value('name'),
                    $balance,
                    $item->product_variant_id,
                    $unitCostSnapshot,
                );
            }

            $transfer->update([
                'status' => 'in_transit',
                'dispatched_by' => $request->user()->id,
                'dispatched_at' => now(),
            ]);

            return $transfer->refresh();
        });

        return response()->json(['data' => $transfer->load([
            'items.product',
            'items.product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
            'items.variant',
            'fromLocation',
            'toLocation',
        ])]);
    }

    public function receive(
        Request $request,
        InventoryTransfer $inventoryTransfer,
        InventoryStockService $stockService,
        AccountingPostingService $accountingPostingService,
    ): JsonResponse {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.inventory_transfer_item_id' => [
                'required',
                'integer',
                'distinct',
                'exists:inventory_transfer_items,id',
            ],
            'items.*.quantity' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
            'items.*.discrepancy_note' => ['nullable', 'string', 'max:1000'],
            'finalize' => ['sometimes', 'boolean'],
            'discrepancy_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $transfer = DB::transaction(function () use ($request, $inventoryTransfer, $data, $stockService, $accountingPostingService) {
            $transfer = InventoryTransfer::query()->lockForUpdate()->findOrFail($inventoryTransfer->id);
            if ($transfer->status !== 'in_transit') {
                throw ValidationException::withMessages(['status' => ['Only in-transit transfers can be received.']]);
            }

            $quantities = collect($data['items'])->keyBy('inventory_transfer_item_id');
            $items = $transfer->items()->orderBy('product_id')->orderBy('product_variant_id')->lockForUpdate()->get();
            $transferItemIds = $items->pluck('id')->all();
            if ($quantities->keys()->diff($transferItemIds)->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['Every received item must belong to this transfer.'],
                ]);
            }
            foreach ($items as $item) {
                if (! $quantities->has($item->id)) {
                    continue;
                }

                $quantityMilli = $stockService->milli($quantities[$item->id]['quantity']);
                $dispatchedMilli = $stockService->milli($item->dispatched_quantity);
                $receivedMilli = $stockService->milli($item->received_quantity);
                if ($quantityMilli > $dispatchedMilli - $receivedMilli) {
                    throw ValidationException::withMessages([
                        'items' => ["Received quantity cannot exceed the remaining dispatched quantity for {$item->product->name}."],
                    ]);
                }

                if ($quantityMilli > 0) {
                    $product = $stockService->lockProduct($item->product_id);
                    $balance = $stockService->add($product, $transfer->to_location_id, $quantityMilli, $item->product_variant_id);
                    $stockService->recordMovement(
                        $product,
                        $request->user()->id,
                        $transfer->to_location_id,
                        'transfer_in',
                        $quantityMilli,
                        $transfer->transfer_number,
                        'Received from '.$transfer->fromLocation()->value('name'),
                        $balance,
                        $item->product_variant_id,
                    );
                }

                $item->update([
                    'received_quantity' => $stockService->formatMilli($receivedMilli + $quantityMilli),
                    'discrepancy_note' => $quantities[$item->id]['discrepancy_note'] ?? $item->discrepancy_note,
                ]);
            }

            $items = $transfer->items()->orderBy('product_id')->orderBy('product_variant_id')->lockForUpdate()->get();
            $outstanding = $items->filter(
                fn ($item) => $stockService->milli($item->received_quantity) < $stockService->milli($item->dispatched_quantity),
            );
            $finalize = (bool) ($data['finalize'] ?? false);
            if ($finalize && $outstanding->isNotEmpty()) {
                foreach ($outstanding as $item) {
                    if (! $item->discrepancy_note && empty($data['discrepancy_notes'])) {
                        throw ValidationException::withMessages([
                            'discrepancy_notes' => ['Explain shortages before finalizing a transfer with missing items.'],
                        ]);
                    }
                    if (! $item->discrepancy_note) {
                        $item->update(['discrepancy_note' => $data['discrepancy_notes']]);
                    }
                }
            }

            if ($outstanding->isEmpty() || $finalize) {
                $transfer->update([
                    'status' => 'received',
                    'received_by' => $request->user()->id,
                    'received_at' => now(),
                    'discrepancy_notes' => $data['discrepancy_notes'] ?? null,
                ]);
                if ($outstanding->isNotEmpty()) {
                    $accountingPostingService->recordInventoryTransferVariance($transfer->fresh());
                }
            }

            return $transfer->refresh();
        });

        return response()->json(['data' => $transfer->load([
            'items.product',
            'items.product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
            'items.variant',
            'fromLocation',
            'toLocation',
        ])]);
    }

    public function cancel(
        Request $request,
        InventoryTransfer $inventoryTransfer,
        InventoryStockService $stockService,
    ): JsonResponse {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        $transfer = DB::transaction(function () use ($request, $inventoryTransfer, $stockService, $data) {
            $transfer = InventoryTransfer::query()->lockForUpdate()->findOrFail($inventoryTransfer->id);
            if (! in_array($transfer->status, ['requested', 'approved'], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Only requested or approved transfers can be cancelled.'],
                ]);
            }

            if ($transfer->status === 'approved') {
                foreach ($transfer->items()->orderBy('product_id')->orderBy('product_variant_id')->lockForUpdate()->get() as $item) {
                    $product = $stockService->lockProduct($item->product_id);
                    $stockService->releaseReservation(
                        $product,
                        $transfer->from_location_id,
                        $stockService->milli($item->requested_quantity),
                        $item->product_variant_id,
                    );
                }
            }

            $transfer->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancellation_reason' => $data['reason'],
            ]);

            return $transfer->refresh();
        });

        return response()->json(['data' => $transfer->load([
            'items.product',
            'items.product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
            'items.variant',
            'fromLocation',
            'toLocation',
        ])]);
    }
}
