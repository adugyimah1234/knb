<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashierShift;
use App\Models\Sale;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\AccountingPostingService;
use App\Services\ChannelWebhookService;
use App\Services\CouponRedemptionService;
use App\Services\CustomerNotificationService;
use App\Services\InventoryStockService;
use App\Services\LoyaltyService;
use App\Services\SaleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SaleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', Rule::in([
                'pending', 'processing', 'on-hold', 'completed', 'paid',
                'partially_refunded', 'refunded', 'cancelled', 'failed',
            ])],
            'source' => ['sometimes', Rule::in(['pos', 'marketplace', 'channel', 'offline_pos'])],
            'delivery_status' => ['sometimes', Rule::in(['pending', 'packed', 'out_for_delivery', 'delivered'])],
            'q' => ['sometimes', 'string', 'max:100'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $sales = Sale::query()
            ->with(['cashier:id,name', 'customer:id,name,phone', 'payments', 'rider:id,name'])
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->when($request->filled('source'), fn ($query) => $query->where('source', $request->string('source')))
            ->when($request->filled('delivery_status'), fn ($query) => $query->where('delivery_status', $request->string('delivery_status')))
            ->when($request->filled('q'), function ($query) use ($request) {
                $term = '%'.trim((string) $request->string('q')).'%';
                $query->where(function ($query) use ($term) {
                    $query->where('sale_number', 'like', $term)
                        ->orWhere('external_order_id', 'like', $term)
                        ->orWhere('customer_name', 'like', $term)
                        ->orWhere('customer_phone', 'like', $term)
                        ->orWhereHas('customer', fn ($customerQuery) => $customerQuery->where('name', 'like', $term));
                });
            })
            ->when($request->filled('from'), fn ($query) => $query->whereDate('created_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($query) => $query->whereDate('created_at', '<=', $request->date('to')))
            ->latest()
            ->paginate(min($request->integer('per_page', 25), 100));

        return response()->json(['data' => $sales]);
    }

    public function store(Request $request, SaleService $saleService): JsonResponse
    {
        $data = $request->validate([
            'store_location_id' => ['sometimes', 'integer', 'exists:store_locations,id'],
            'pos_hold_id' => ['sometimes', 'integer', 'exists:pos_holds,id'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:32'],
            'currency' => ['sometimes', 'string', 'size:3', 'alpha', 'uppercase', Rule::exists('currencies', 'code')->where('is_active', true)],
            'payment_method' => ['required_without_all:payments,points_to_redeem', 'nullable', Rule::in(['cash', 'mobile_money', 'card'])],
            'payments' => ['required_without_all:payment_method,points_to_redeem', 'array', 'min:1', 'max:10'],
            'payments.*.method' => ['required_with:payments', Rule::in(['cash', 'mobile_money', 'card'])],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'gt:0', 'decimal:0,2'],
            'payments.*.currency_code' => [
                'sometimes',
                'string',
                'size:3',
                'alpha',
                'uppercase',
                Rule::exists('currencies', 'code')->where('is_active', true),
            ],
            'payments.*.reference' => ['nullable', 'string', 'max:255'],
            'points_to_redeem' => ['sometimes', 'numeric', 'gt:0', 'max:999999999.999', 'decimal:0,3'],
            'items' => ['required_without:pos_hold_id', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required_with:items', 'integer', 'exists:products,id'],
            'items.*.product_variant_id' => ['sometimes', 'nullable', 'integer', 'exists:product_variants,id'],
            'items.*.quantity' => ['required_with:items', 'numeric', 'gt:0', 'decimal:0,3'],
        ]);

        $sale = $saleService->create($data, $request->user());

        return response()->json(['data' => $sale], 201);
    }

    public function show(Sale $sale): JsonResponse
    {
        return response()->json([
            'data' => $sale->load([
                'items',
                'payments',
                'cashier:id,name',
                'customer:id,name,phone',
                'rider:id,name',
                'returns.items',
                'returns.refunds',
                'addresses',
                'notes',
                'statusEvents',
            ]),
        ]);
    }

    public function storeNote(Request $request, Sale $sale): JsonResponse
    {
        $data = $request->validate([
            'note' => ['required', 'string', 'max:2000'],
            'is_customer_note' => ['sometimes', 'boolean'],
        ]);
        $note = $sale->notes()->create([
            'created_by' => $request->user()?->id,
            'is_customer_note' => $data['is_customer_note'] ?? false,
            'note' => $data['note'],
        ]);

        return response()->json(['data' => $note], 201);
    }

    public function updateDelivery(
        Request $request,
        Sale $sale,
        CustomerNotificationService $notificationService,
    ): JsonResponse {
        $data = $request->validate([
            'delivery_status' => ['required', Rule::in(['pending', 'packed', 'out_for_delivery', 'delivered'])],
            'rider_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'carrier_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'carrier_tracking_number' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        if (array_key_exists('rider_id', $data) && $data['rider_id'] !== null) {
            $isRider = User::query()
                ->whereKey($data['rider_id'])
                ->where('role', 'rider')
                ->where('is_active', true)
                ->exists();
            if (! $isRider) {
                throw ValidationException::withMessages(['rider_id' => ['Choose an active rider account.']]);
            }
        }

        if (
            $request->user()->role === 'rider'
            && array_key_exists('rider_id', $data)
            && (int) $data['rider_id'] !== $request->user()->id
        ) {
            abort(403, 'Riders cannot reassign shipments.');
        }

        $updatedSale = DB::transaction(function () use ($sale, $data, $notificationService, $request) {
            $lockedSale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            if ($request->user()->role === 'rider' && $lockedSale->rider_id !== $request->user()->id) {
                abort(403, 'You can only update shipments assigned to you.');
            }

            if (! in_array($lockedSale->source, ['marketplace', 'channel'], true) || $lockedSale->delivery_status === null) {
                throw ValidationException::withMessages([
                    'delivery_status' => ['Only delivery orders can be updated.'],
                ]);
            }

            $deliveryStatusChanged = $data['delivery_status'] !== $lockedSale->delivery_status;
            $effectiveCarrierName = array_key_exists('carrier_name', $data)
                ? $data['carrier_name']
                : $lockedSale->carrier_name;
            $effectiveTrackingNumber = array_key_exists('carrier_tracking_number', $data)
                ? $data['carrier_tracking_number']
                : $lockedSale->carrier_tracking_number;
            if ($deliveryStatusChanged) {
                $next = [
                    'pending' => 'packed',
                    'packed' => 'out_for_delivery',
                    'out_for_delivery' => 'delivered',
                ][$lockedSale->delivery_status] ?? null;

                if ($data['delivery_status'] !== $next) {
                    throw ValidationException::withMessages([
                        'delivery_status' => ['Delivery updates must follow pending, packed, out for delivery, delivered.'],
                    ]);
                }

                if (
                    $data['delivery_status'] === 'out_for_delivery'
                    && (empty($effectiveCarrierName) || empty($effectiveTrackingNumber))
                ) {
                    throw ValidationException::withMessages([
                        'carrier_tracking_number' => ['A carrier and tracking number are required before dispatch.'],
                    ]);
                }
            }

            if ($lockedSale->source === 'channel' && $data['delivery_status'] === 'out_for_delivery' && $deliveryStatusChanged) {
                $stockService = app(InventoryStockService::class);
                $reservations = StockReservation::query()
                    ->where('reference_type', Sale::class)
                    ->where('reference_id', $lockedSale->id)
                    ->where('status', 'reserved')
                    ->lockForUpdate()
                    ->get();

                foreach ($reservations as $reservation) {
                    $product = $stockService->lockProduct($reservation->product_id);
                    $quantityMilli = $stockService->milli($reservation->quantity);
                    $balance = $stockService->shipReserved(
                        $product,
                        $lockedSale->store_location_id,
                        $quantityMilli,
                        $quantityMilli,
                        $reservation->product_variant_id,
                    );
                    $stockService->recordMovement(
                        $product,
                        $request->user()->id,
                        $lockedSale->store_location_id,
                        'website_sale',
                        -$quantityMilli,
                        $lockedSale->sale_number,
                        'Channel order dispatched',
                        $balance,
                        $reservation->product_variant_id,
                    );
                    $reservation->update(['status' => 'shipped']);
                }
            }

            $lockedSale->update(array_intersect_key($data, array_flip([
                'delivery_status',
                'rider_id',
                'carrier_name',
                'carrier_tracking_number',
            ])));
            if ($deliveryStatusChanged && $lockedSale->sales_channel_id) {
                app(ChannelWebhookService::class)->queueEvent('order.status_changed', [
                    'external_order_id' => $lockedSale->external_order_id,
                    'sale_number' => $lockedSale->sale_number,
                    'status' => $lockedSale->status,
                    'delivery_status' => $lockedSale->delivery_status,
                ], $lockedSale->sales_channel_id);
                if ($lockedSale->delivery_status === 'out_for_delivery') {
                    app(ChannelWebhookService::class)->queueEvent('shipment.created', [
                        'external_order_id' => $lockedSale->external_order_id,
                        'carrier' => $lockedSale->carrier_name,
                        'tracking_number' => $lockedSale->carrier_tracking_number,
                        'delivery_status' => $lockedSale->delivery_status,
                    ], $lockedSale->sales_channel_id);
                }
            }
            if ($deliveryStatusChanged) {
                $notificationService->queueSaleEvent($lockedSale, match ($data['delivery_status']) {
                    'packed' => 'delivery_packed',
                    'out_for_delivery' => 'delivery_out_for_delivery',
                    'delivered' => 'delivery_delivered',
                    default => throw ValidationException::withMessages([
                        'delivery_status' => ['This delivery status does not trigger a customer notification.'],
                    ]),
                });
            }

            return $lockedSale;
        });

        return response()->json(['data' => $updatedSale->load(['rider:id,name', 'items'])]);
    }

    public function cancel(Request $request, Sale $sale): JsonResponse
    {
        DB::transaction(function () use ($sale, $request) {
            $stockService = app(InventoryStockService::class);
            $lockedSale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            if ($lockedSale->source !== 'marketplace' || $lockedSale->status !== 'pending') {
                throw ValidationException::withMessages(['sale' => ['Only pending website orders can be cancelled.']]);
            }

            foreach ($lockedSale->items as $item) {
                $product = $stockService->lockProduct($item->product_id);
                $locationId = $lockedSale->store_location_id ?? $stockService->primaryLocation()->id;
                $quantityMilli = $stockService->milli($item->quantity);
                $balance = $stockService->add($product, $locationId, $quantityMilli);
                $stockService->recordMovement(
                    $product,
                    $request->user()->id,
                    $locationId,
                    'sale_cancellation',
                    $quantityMilli,
                    $lockedSale->sale_number,
                    'Sale cancelled and stock restored',
                    $balance,
                );
            }

            $lockedSale->update(['status' => 'cancelled']);
        });

        return response()->json(['data' => $sale->refresh()]);
    }

    public function updateStatus(Request $request, Sale $sale): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([
                'pending', 'processing', 'on-hold', 'completed', 'paid',
                'partially_refunded', 'refunded', 'cancelled', 'failed',
            ])],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $updated = DB::transaction(function () use ($sale, $data, $request) {
            $locked = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            $allowed = [
                'pending' => ['processing', 'on-hold', 'cancelled', 'failed'],
                'processing' => ['on-hold', 'completed', 'cancelled', 'failed'],
                'on-hold' => ['processing', 'cancelled', 'failed'],
                'completed' => ['refunded', 'partially_refunded'],
                'paid' => ['processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'partially_refunded'],
                'partially_refunded' => ['refunded', 'completed'],
            ];
            if ($locked->status !== $data['status'] && ! in_array($data['status'], $allowed[$locked->status] ?? [], true)) {
                throw ValidationException::withMessages([
                    'status' => ["Cannot transition sale from {$locked->status} to {$data['status']}."],
                ]);
            }
            $from = $locked->status;
            $locked->update(['status' => $data['status']]);
            $locked->statusEvents()->create([
                'changed_by' => $request->user()?->id,
                'from_status' => $from,
                'to_status' => $data['status'],
                'note' => $data['note'] ?? null,
            ]);

            return $locked;
        });

        return response()->json(['data' => $updated->fresh()]);
    }

    public function markPaid(
        Request $request,
        Sale $sale,
        CustomerNotificationService $notificationService,
    ): JsonResponse {
        if ($sale->source !== 'marketplace' || $sale->status !== 'pending') {
            throw ValidationException::withMessages(['sale' => ['Only pending website orders can be marked paid.']]);
        }

        $payment = $request->validate([
            'payment_method' => ['required', Rule::in(['cash', 'mobile_money', 'card'])],
            'reference' => ['nullable', 'string', 'max:255'],
        ]);

        $paidSale = DB::transaction(function () use ($sale, $payment, $request, $notificationService) {
            $lockedSale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            if ($lockedSale->source !== 'marketplace' || $lockedSale->status !== 'pending') {
                throw ValidationException::withMessages(['sale' => ['Only pending website orders can be marked paid.']]);
            }

            $cashierShift = $payment['payment_method'] === 'cash'
                ? CashierShift::query()
                    ->where('cashier_id', $request->user()->id)
                    ->where('status', 'open')
                    ->lockForUpdate()
                    ->first()
                : null;
            if ($payment['payment_method'] === 'cash' && $request->user()->role === 'cashier' && ! $cashierShift) {
                throw ValidationException::withMessages([
                    'cashier_shift' => ['Open a cashier shift before recording a cash payment.'],
                ]);
            }

            app(CouponRedemptionService::class)->recordPaidSale($lockedSale);
            $lockedSale->update([
                'status' => 'paid',
                'payment_method' => $payment['payment_method'],
                'amount_paid' => $lockedSale->total,
                'balance_due' => '0.00',
            ]);
            $lockedSale->payments()->create([
                'cashier_shift_id' => $cashierShift?->id,
                'method' => $payment['payment_method'],
                'amount' => $lockedSale->total,
                'currency_code' => $lockedSale->currency,
                'exchange_rate' => $lockedSale->exchange_rate,
                'amount_base' => number_format((float) $lockedSale->total * (float) $lockedSale->exchange_rate, 2, '.', ''),
                'reference' => $payment['reference'] ?? null,
            ]);
            app(AccountingPostingService::class)->recordPaidSale($lockedSale);
            app(LoyaltyService::class)->awardForSale($lockedSale);
            $notificationService->queueSaleEvent($lockedSale, 'payment_confirmed');

            return $lockedSale;
        });

        return response()->json(['data' => $paidSale->load('payments')]);
    }
}
