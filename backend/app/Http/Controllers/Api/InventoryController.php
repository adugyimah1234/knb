<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryMovement;
use App\Models\LocationStock;
use App\Models\OfflineStockConflict;
use App\Models\StoreLocation;
use App\Services\InventoryStockService;
use App\Services\AccountingPostingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InventoryController extends Controller
{
    public function conflicts(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', 'in:open,resolved'],
            'store_location_id' => ['sometimes', 'integer', 'exists:store_locations,id'],
            'product_id' => ['sometimes', 'integer', 'exists:products,id'],
            'product_variant_id' => ['sometimes', 'integer', 'exists:product_variants,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $conflicts = OfflineStockConflict::query()
            ->with([
                'sale:id,sale_number,client_order_id,client_completed_at',
                'saleItem:id,sale_id,product_id,quantity',
                'product:id,name,sku',
                'product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
                'variant:id,product_id,sku',
                'location:id,name,code',
                'resolver:id,name',
            ])
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->when($request->filled('store_location_id'), fn ($query) => $query->where('store_location_id', $request->integer('store_location_id')))
            ->when($request->filled('product_id'), fn ($query) => $query->where('product_id', $request->integer('product_id')))
            ->when($request->filled('product_variant_id'), fn ($query) => $query->where('product_variant_id', $request->integer('product_variant_id')))
            ->latest()
            ->paginate(min($request->integer('per_page', 25), 100));

        return response()->json(['data' => $conflicts]);
    }

    public function resolveConflict(Request $request, OfflineStockConflict $conflict): JsonResponse
    {
        $data = $request->validate([
            'resolution_note' => ['required', 'string', 'max:2000'],
        ]);

        $resolvedConflict = DB::transaction(function () use ($conflict, $data, $request) {
            $lockedConflict = OfflineStockConflict::query()->lockForUpdate()->findOrFail($conflict->id);
            if ($lockedConflict->status !== 'open') {
                throw ValidationException::withMessages([
                    'status' => ['Only open offline stock conflicts can be resolved.'],
                ]);
            }

            $lockedConflict->update([
                'status' => 'resolved',
                'resolved_by' => $request->user()->id,
                'resolved_at' => now(),
                'resolution_note' => $data['resolution_note'],
            ]);

            return $lockedConflict->refresh();
        });

        return response()->json(['data' => $resolvedConflict->load(['sale', 'product', 'variant', 'location', 'resolver:id,name'])]);
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'product_id' => ['sometimes', 'integer', 'exists:products,id'],
            'product_variant_id' => ['sometimes', 'integer', 'exists:product_variants,id'],
            'store_location_id' => ['sometimes', 'integer', 'exists:store_locations,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $movements = InventoryMovement::query()
            ->with([
                'product:id,name,sku',
                'product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
                'variant:id,product_id,sku',
                'user:id,name',
                'location:id,name,code',
            ])
            ->when($request->filled('product_id'), fn ($query) => $query->where('product_id', $request->integer('product_id')))
            ->when($request->filled('product_variant_id'), fn ($query) => $query->where('product_variant_id', $request->integer('product_variant_id')))
            ->when($request->filled('store_location_id'), fn ($query) => $query->where('store_location_id', $request->integer('store_location_id')))
            ->latest()
            ->paginate(min($request->integer('per_page', 25), 100));

        return response()->json(['data' => $movements]);
    }

    public function stock(Request $request): JsonResponse
    {
        $request->validate([
            'store_location_id' => ['sometimes', 'integer', 'exists:store_locations,id'],
            'product_id' => ['sometimes', 'integer', 'exists:products,id'],
            'product_variant_id' => ['sometimes', 'integer', 'exists:product_variants,id'],
            'include_variants' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $stock = LocationStock::query()
            ->with([
                'product:id,name,sku,unit',
                'product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
                'variant:id,product_id,sku',
                'location:id,name,code',
            ])
            ->when(
                $request->filled('product_variant_id'),
                fn ($query) => $query->where('product_variant_id', $request->integer('product_variant_id')),
                fn ($query) => $request->boolean('include_variants')
                    ? $query
                    : $query->whereNull('product_variant_id'),
            )
            ->when($request->filled('store_location_id'), fn ($query) => $query->where('store_location_id', $request->integer('store_location_id')))
            ->when($request->filled('product_id'), fn ($query) => $query->where('product_id', $request->integer('product_id')))
            ->orderBy('store_location_id')
            ->orderBy('product_id')
            ->paginate(min($request->integer('per_page', 25), 100));

        return response()->json(['data' => $stock]);
    }

    public function adjust(
        Request $request,
        InventoryStockService $stockService,
        AccountingPostingService $accountingPostingService,
    ): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'product_variant_id' => ['sometimes', 'nullable', 'integer', 'exists:product_variants,id'],
            'store_location_id' => ['sometimes', 'integer', 'exists:store_locations,id'],
            'quantity_change' => ['required', 'numeric', 'not_in:0', 'decimal:0,3'],
            'type' => ['required', 'in:purchase,adjustment,return,damage,expiry'],
            'note' => ['required', 'string', 'max:1000'],
        ]);

        $quantityMilli = $stockService->milli($data['quantity_change']);
        if (
            (in_array($data['type'], ['purchase', 'return'], true) && $quantityMilli < 0)
            || (in_array($data['type'], ['damage', 'expiry'], true) && $quantityMilli > 0)
        ) {
            throw ValidationException::withMessages([
                'quantity_change' => ['Purchases and returns add stock; damage and expiry remove stock.'],
            ]);
        }

        $locationId = $data['store_location_id'] ?? $stockService->primaryLocation()->id;
        $location = StoreLocation::query()
            ->whereKey($locationId)
            ->where('is_active', true)
            ->first();
        if (! $location) {
            throw ValidationException::withMessages([
                'store_location_id' => ['Choose an active store location.'],
            ]);
        }

        $movement = DB::transaction(function () use ($data, $locationId, $quantityMilli, $request, $stockService, $accountingPostingService) {
            $product = $stockService->lockProduct($data['product_id']);
            if ($quantityMilli > 0) {
                $balance = $stockService->add($product, $locationId, $quantityMilli, $data['product_variant_id'] ?? null);
            } else {
                $balance = $stockService->remove($product, $locationId, abs($quantityMilli), $data['product_variant_id'] ?? null);
            }

            $movement = $stockService->recordMovement(
                $product,
                $request->user()->id,
                $locationId,
                $data['type'],
                $quantityMilli,
                'ADJ-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)),
                $data['note'],
                $balance,
                $data['product_variant_id'] ?? null,
                $stockService->unitCost($product, $data['product_variant_id'] ?? null),
            );
            $accountingPostingService->recordStockAdjustment($movement);

            return $movement;
        });

        return response()->json(['data' => $movement->load(['product', 'user', 'location'])], 201);
    }
}
