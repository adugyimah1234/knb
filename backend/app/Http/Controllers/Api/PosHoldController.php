<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashierShift;
use App\Models\PosHold;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StoreLocation;
use App\Models\User;
use App\Services\CashierShiftService;
use App\Services\CurrencyService;
use App\Services\InventoryStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PosHoldController extends Controller
{
    public function index(Request $request, CashierShiftService $shiftService): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['held', 'completed', 'cancelled'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = PosHold::query()
            ->with(['cashier:id,name', 'location:id,name,code', 'customer:id,name,phone', 'sale:id,sale_number', 'items'])
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->latest();
        if (! $shiftService->canManageAll($request->user())) {
            $query->where('cashier_id', $request->user()->id);
        }

        return response()->json([
            'data' => $query->paginate(min($request->integer('per_page', 25), 100)),
        ]);
    }

    public function store(
        Request $request,
        CashierShiftService $shiftService,
        CurrencyService $currencyService,
        InventoryStockService $stockService,
    ): JsonResponse {
        $data = $request->validate([
            'store_location_id' => ['sometimes', 'integer', 'exists:store_locations,id'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'currency' => [
                'sometimes',
                'string',
                'size:3',
                'alpha',
                'uppercase',
                Rule::exists('currencies', 'code')->where('is_active', true),
            ],
            'note' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.product_variant_id' => ['sometimes', 'nullable', 'integer', 'exists:product_variants,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
        ]);

        $cashier = $request->user();
        $shift = CashierShift::query()
            ->where('cashier_id', $cashier->id)
            ->where('status', 'open')
            ->first();
        if ($cashier->role === 'cashier' && ! $shift) {
            throw ValidationException::withMessages([
                'cashier_shift' => ['Open a cashier shift before holding a POS sale.'],
            ]);
        }

        $locationId = $data['store_location_id'] ?? $shift?->store_location_id;
        $location = $locationId
            ? StoreLocation::query()->whereKey($locationId)->where('is_active', true)->first()
            : $stockService->primaryLocation();
        if (! $location) {
            throw ValidationException::withMessages([
                'store_location_id' => ['Choose an active store location.'],
            ]);
        }
        if ($shift?->store_location_id && (int) $shift->store_location_id !== (int) $location->id) {
            throw ValidationException::withMessages([
                'store_location_id' => ['A cashier hold must use the location assigned to the open shift.'],
            ]);
        }

        $currency = $data['currency'] ?? $currencyService->baseCurrency()->code;
        $itemKeys = [];
        $items = [];
        foreach ($data['items'] as $item) {
            $product = Product::query()->where('is_active', true)->findOrFail($item['product_id']);
            $variant = isset($item['product_variant_id'])
                ? ProductVariant::query()
                    ->where('product_id', $product->id)
                    ->where('is_active', true)
                    ->findOrFail($item['product_variant_id'])
                : null;
            $key = $product->id.':'.($variant?->id ?? 'base');
            if (isset($itemKeys[$key])) {
                throw ValidationException::withMessages([
                    'items' => ['A product or variant may only appear once in a held basket.'],
                ]);
            }
            $itemKeys[$key] = true;
            $items[] = [
                'product_id' => $product->id,
                'product_variant_id' => $variant?->id,
                'product_name' => $product->name.($variant ? ' - '.$variant->sku : ''),
                'sku' => $variant?->sku ?? $product->sku,
                'quantity' => $item['quantity'],
            ];
        }

        $hold = DB::transaction(function () use ($cashier, $location, $data, $currency, $items) {
            $hold = PosHold::create([
                'hold_number' => 'HLD-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
                'cashier_id' => $cashier->id,
                'store_location_id' => $location->id,
                'customer_id' => $data['customer_id'] ?? null,
                'currency' => $currency,
                'note' => $data['note'] ?? null,
                'status' => 'held',
            ]);
            $hold->items()->createMany($items);

            return $hold;
        });

        return response()->json([
            'data' => $hold->load(['cashier:id,name', 'location:id,name,code', 'customer:id,name,phone', 'items']),
        ], 201);
    }

    public function show(Request $request, PosHold $posHold, CashierShiftService $shiftService): JsonResponse
    {
        $this->authorizeHold($request->user(), $posHold, $shiftService);

        return response()->json([
            'data' => $posHold->load(['cashier:id,name', 'location:id,name,code', 'customer:id,name,phone', 'sale:id,sale_number', 'items']),
        ]);
    }

    public function cancel(Request $request, PosHold $posHold, CashierShiftService $shiftService): JsonResponse
    {
        $cancelledHold = DB::transaction(function () use ($request, $posHold, $shiftService) {
            $lockedHold = PosHold::query()->lockForUpdate()->findOrFail($posHold->id);
            $this->authorizeHold($request->user(), $lockedHold, $shiftService);
            if ($lockedHold->status !== 'held') {
                throw ValidationException::withMessages([
                    'hold' => ['Only an active held basket can be cancelled.'],
                ]);
            }
            $lockedHold->update(['status' => 'cancelled']);

            return $lockedHold->refresh();
        });

        return response()->json(['data' => $cancelledHold]);
    }

    private function authorizeHold(User $user, PosHold $hold, CashierShiftService $shiftService): void
    {
        abort_unless(
            (int) $hold->cashier_id === (int) $user->id || $shiftService->canManageAll($user),
            403,
        );
    }
}
