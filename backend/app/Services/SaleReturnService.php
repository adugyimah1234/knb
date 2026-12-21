<?php

namespace App\Services;

use App\Models\CashierShift;
use App\Models\Refund;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\User;
use App\Services\InventoryStockService;
use App\Services\LoyaltyService;
use App\Services\PaymentRefundService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SaleReturnService
{
    public function create(Sale $sale, array $attributes, ?User $actor): SaleReturn
    {
        return DB::transaction(function () use ($sale, $attributes, $actor) {
            $lockedSale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            if (! in_array($lockedSale->status, ['paid', 'partially_refunded'], true)) {
                throw ValidationException::withMessages([
                    'sale' => ['Only paid sales can be returned.'],
                ]);
            }

            if ($lockedSale->payment_method === 'online' && $attributes['refund_method'] === 'cash') {
                throw ValidationException::withMessages([
                    'sale' => ['Online payments cannot be refunded to cash. Use card or mobile money provider refund handling.'],
                ]);
            }

            $returnItems = [];
            $subtotalCents = 0;
            $taxCents = 0;
            foreach ($attributes['items'] as $line) {
                $saleItem = $lockedSale->items()
                    ->lockForUpdate()
                    ->findOrFail($line['sale_item_id']);
                $soldMilli = (int) round((float) $saleItem->quantity * 1000);
                $returnMilli = (int) round((float) $line['quantity'] * 1000);
                $previous = DB::table('sale_return_items')
                    ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
                    ->where('sale_returns.sale_id', $lockedSale->id)
                    ->where('sale_return_items.sale_item_id', $saleItem->id)
                    ->selectRaw('COALESCE(SUM(sale_return_items.quantity), 0) as quantity')
                    ->selectRaw('COALESCE(SUM(sale_return_items.line_total), 0) as line_total')
                    ->selectRaw('COALESCE(SUM(sale_return_items.tax_total), 0) as tax_total')
                    ->first();
                $previousMilli = (int) round((float) $previous->quantity * 1000);
                if ($previousMilli + $returnMilli > $soldMilli) {
                    throw ValidationException::withMessages([
                        'items' => ["The return quantity exceeds the quantity sold for {$saleItem->product_name}."],
                    ]);
                }

                $cumulativeMilli = $previousMilli + $returnMilli;
                $originalLineCents = (int) round((float) $saleItem->line_total * 100);
                $originalTaxCents = (int) round((float) $saleItem->tax_total * 100);
                $lineCents = (int) round($originalLineCents * $cumulativeMilli / $soldMilli)
                    - (int) round((float) $previous->line_total * 100);
                $lineTaxCents = (int) round($originalTaxCents * $cumulativeMilli / $soldMilli)
                    - (int) round((float) $previous->tax_total * 100);

                $returnItems[] = [
                    'sale_item' => $saleItem,
                    'quantity' => number_format($returnMilli / 1000, 3, '.', ''),
                    'restock' => $line['restock'],
                    'line_cents' => $lineCents,
                    'tax_cents' => $lineTaxCents,
                ];
                $subtotalCents += $lineCents;
                $taxCents += $lineTaxCents;
            }

            $refundCents = $subtotalCents + $taxCents;
            $reservedRefundCents = (int) round((float) Refund::query()
                ->where('sale_id', $lockedSale->id)
                ->whereIn('status', ['pending', 'completed'])
                ->sum('amount') * 100);
            $paidCents = (int) round((float) $lockedSale->amount_paid * 100);
            if ($refundCents < 1 || $reservedRefundCents + $refundCents > $paidCents) {
                throw ValidationException::withMessages([
                    'items' => ['The return value must be positive and cannot exceed the remaining amount paid.'],
                ]);
            }
            $loyaltyRedemptionCents = (int) round((float) \App\Models\SalePayment::query()
                ->where('sale_id', $lockedSale->id)
                ->where('method', 'loyalty_redemption')
                ->sum('amount') * 100);
            $alreadyAllocatedLoyaltyRefundCents = (int) round((float) Refund::query()
                ->where('sale_id', $lockedSale->id)
                ->where('method', 'loyalty_points')
                ->whereIn('status', ['pending', 'completed'])
                ->sum('amount') * 100);
            $targetLoyaltyRefundCents = $paidCents > 0
                ? (int) round($loyaltyRedemptionCents * ($reservedRefundCents + $refundCents) / $paidCents)
                : 0;
            $loyaltyRefundCents = min(
                $refundCents,
                max(0, $targetLoyaltyRefundCents - $alreadyAllocatedLoyaltyRefundCents),
            );
            $paymentRefundCents = $refundCents - $loyaltyRefundCents;

            $saleReturn = SaleReturn::create([
                'return_number' => 'RET-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
                'sale_id' => $lockedSale->id,
                'customer_id' => $lockedSale->customer_id,
                'processed_by' => $actor?->id,
                'reason' => $attributes['reason'],
                'notes' => $attributes['notes'] ?? null,
                'status' => 'pending',
                'subtotal' => number_format($subtotalCents / 100, 2, '.', ''),
                'tax_total' => number_format($taxCents / 100, 2, '.', ''),
                'total' => number_format($refundCents / 100, 2, '.', ''),
            ]);

            foreach ($returnItems as $line) {
                $saleItem = $line['sale_item'];
                $saleReturn->items()->create([
                    'sale_item_id' => $saleItem->id,
                    'product_id' => $saleItem->product_id,
                    'quantity' => $line['quantity'],
                    'restock' => $line['restock'],
                    'unit_price' => $saleItem->unit_price,
                    'tax_total' => number_format($line['tax_cents'] / 100, 2, '.', ''),
                    'line_total' => number_format($line['line_cents'] / 100, 2, '.', ''),
                ]);

                if ($line['restock']) {
                    $stockService = app(InventoryStockService::class);
                    $product = $stockService->lockProduct($saleItem->product_id);
                    $locationId = $lockedSale->store_location_id ?? $stockService->primaryLocation()->id;
                    $quantityMilli = $stockService->milli($line['quantity']);
                    $balance = $stockService->add($product, $locationId, $quantityMilli, $saleItem->product_variant_id);
                    $stockService->recordMovement(
                        $product,
                        $actor?->id,
                        $locationId,
                        'return',
                        $quantityMilli,
                        $saleReturn->return_number,
                        "Restocked return for sale {$lockedSale->sale_number}",
                        $balance,
                        $saleItem->product_variant_id,
                    );
                }
            }

            $refunds = [];
            if ($paymentRefundCents > 0) {
                $refunds[] = [
                    'refund_number' => 'RF-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
                    'sale_id' => $lockedSale->id,
                    'processed_by' => $actor->id,
                    'method' => $attributes['refund_method'],
                    'amount' => number_format($paymentRefundCents / 100, 2, '.', ''),
                    'status' => 'pending',
                ];
            }
            if ($loyaltyRefundCents > 0) {
                $refunds[] = [
                    'refund_number' => 'RF-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
                    'sale_id' => $lockedSale->id,
                    'processed_by' => $actor->id,
                    'method' => 'loyalty_points',
                    'amount' => number_format($loyaltyRefundCents / 100, 2, '.', ''),
                    'status' => 'pending',
                ];
            }
            $saleReturn->refunds()->createMany($refunds);

            return $saleReturn->load(['items.product:id,name,sku', 'refunds']);
        });
    }

    public function completeRefund(
        Refund $refund,
        array $attributes,
        User $actor,
        CashierShiftService $cashierShiftService,
        PaymentRefundService $paymentRefundService,
        LoyaltyService $loyaltyService,
    ): Refund
    {
        return DB::transaction(function () use ($refund, $attributes, $actor, $cashierShiftService, $paymentRefundService, $loyaltyService) {
            $lockedRefund = Refund::query()->lockForUpdate()->findOrFail($refund->id);
            if ($lockedRefund->status !== 'pending' || ! $lockedRefund->sale_return_id) {
                throw ValidationException::withMessages([
                    'refund' => ['Only pending sale-return refunds can be completed.'],
                ]);
            }

            $sale = Sale::query()->lockForUpdate()->findOrFail($lockedRefund->sale_id);
            $providerResult = null;
            if ($sale->payment_method === 'online' && $lockedRefund->method !== 'loyalty_points') {
                $providerResult = $paymentRefundService->initiate($lockedRefund);
            }

            if ($providerResult && ! $providerResult['processed']) {
                $lockedRefund->update([
                    'reference' => $providerResult['provider_reference'],
                    'provider_data' => [
                        'provider' => $providerResult['provider'],
                        'status' => $providerResult['provider_status'],
                        'response' => $providerResult['payload'],
                    ],
                    'processed_by' => $actor->id,
                ]);

                return $lockedRefund->refresh()->load('saleReturn');
            }

            $cashierShift = null;
            if ($lockedRefund->method === 'cash') {
                $cashierShift = CashierShift::query()
                    ->where('cashier_id', $actor->id)
                    ->where('status', 'open')
                    ->lockForUpdate()
                    ->first();

                if ($actor->role === 'cashier' && ! $cashierShift) {
                    throw ValidationException::withMessages([
                        'cashier_shift' => ['Open a cashier shift before completing a cash refund.'],
                    ]);
                }
                if ($cashierShift) {
                    $cashierShiftService->assertCashAvailable(
                        $cashierShift,
                        $lockedRefund->amount,
                        'Cash refund cannot exceed the expected drawer balance.',
                    );
                }
            }

            $lockedRefund->update([
                'status' => 'completed',
                'reference' => $providerResult['provider_reference'] ?? $attributes['reference'] ?? null,
                'processed_by' => $actor->id,
                'cashier_shift_id' => $cashierShift?->id,
                'provider_data' => $providerResult ? [
                    'provider' => $providerResult['provider'],
                    'status' => $providerResult['provider_status'],
                    'response' => $providerResult['payload'],
                ] : $lockedRefund->provider_data,
            ]);
            $saleReturn = $lockedRefund->saleReturn()->lockForUpdate()->firstOrFail();
            $allReturnRefundsCompleted = ! $saleReturn->refunds()
                ->where('status', '!=', 'completed')
                ->exists();
            if ($allReturnRefundsCompleted) {
                $saleReturn->update(['status' => 'completed', 'completed_at' => now()]);
                if ($saleReturn->refunds()->where('method', 'loyalty_points')->exists()) {
                    $loyaltyService->reinstateRedeemedPoints($sale);
                }
                $loyaltyService->reverseForRefund($lockedRefund);
                app(AccountingPostingService::class)->recordCompletedSaleReturn($saleReturn->refresh());
            }

            $refundedCents = (int) round((float) Refund::query()
                ->where('sale_id', $sale->id)
                ->where('status', 'completed')
                ->sum('amount') * 100);
            $paidCents = (int) round((float) $sale->amount_paid * 100);
            $sale->update([
                'status' => $refundedCents >= $paidCents ? 'refunded' : 'partially_refunded',
            ]);

            return $lockedRefund->refresh()->load('saleReturn');
        });
    }
}
