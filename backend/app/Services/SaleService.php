<?php

namespace App\Services;

use App\Models\CashierShift;
use App\Models\OfflineStockConflict;
use App\Models\PosHold;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockReservation;
use App\Models\StoreLocation;
use App\Models\User;
use App\Services\InventoryStockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SaleService
{
    public function create(array $attributes, ?User $cashier): Sale
    {
        return DB::transaction(function () use ($attributes, $cashier) {
            $source = $attributes['source'] ?? 'pos';
            $posHold = null;
            if (isset($attributes['pos_hold_id'])) {
                if ($source !== 'pos' || ! $cashier) {
                    throw ValidationException::withMessages([
                        'pos_hold_id' => ['A held basket can only be checked out by an authenticated POS user.'],
                    ]);
                }

                $posHold = PosHold::query()
                    ->with('items')
                    ->lockForUpdate()
                    ->findOrFail($attributes['pos_hold_id']);
                if ($posHold->status !== 'held') {
                    throw ValidationException::withMessages([
                        'pos_hold_id' => ['This held basket is no longer available for checkout.'],
                    ]);
                }
                if (
                    (int) $posHold->cashier_id !== (int) $cashier->id
                    && ! app(CashierShiftService::class)->canManageAll($cashier)
                ) {
                    abort(403);
                }
                if (
                    isset($attributes['store_location_id'])
                    && (int) $attributes['store_location_id'] !== (int) $posHold->store_location_id
                ) {
                    throw ValidationException::withMessages([
                        'store_location_id' => ['Checkout must use the location saved with the held basket.'],
                    ]);
                }
                if (
                    array_key_exists('customer_id', $attributes)
                    && (int) ($attributes['customer_id'] ?? 0) !== (int) ($posHold->customer_id ?? 0)
                ) {
                    throw ValidationException::withMessages([
                        'customer_id' => ['Checkout must use the customer saved with the held basket.'],
                    ]);
                }
                if (
                    isset($attributes['currency'])
                    && strtoupper($attributes['currency']) !== strtoupper($posHold->currency)
                ) {
                    throw ValidationException::withMessages([
                        'currency' => ['Checkout must use the currency saved with the held basket.'],
                    ]);
                }
                $heldItems = $posHold->items->map(fn ($item) => [
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'quantity' => $item->quantity,
                ])->all();
                if ($heldItems === []) {
                    throw ValidationException::withMessages([
                        'pos_hold_id' => ['This held basket has no available items.'],
                    ]);
                }
                $attributes['items'] = $heldItems;
                $attributes['store_location_id'] = $posHold->store_location_id;
                $attributes['customer_id'] = $posHold->customer_id;
                $attributes['currency'] = $posHold->currency;
            }

            $stockService = app(InventoryStockService::class);
            $location = isset($attributes['store_location_id'])
                ? StoreLocation::query()
                    ->whereKey($attributes['store_location_id'])
                    ->when(($attributes['source'] ?? 'pos') !== 'offline_pos', fn ($query) => $query->where('is_active', true))
                    ->first()
                : $stockService->primaryLocation();
            if (! $location) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'store_location_id' => ['Choose an active store location.'],
                ]);
            }

            $status = $attributes['status'] ?? 'paid';
            $currencyCode = strtoupper($attributes['currency'] ?? app(\App\Services\CurrencyService::class)->baseCurrency()->code);
            $exchangeRate = app(\App\Services\CurrencyService::class)->rateToBase($currencyCode);
            $lines = [];
            $subtotalCents = 0;
            $taxTotalCents = 0;
            $itemKeys = [];

            foreach ($attributes['items'] as $item) {
                $productQuery = Product::query();
                if ($source !== 'offline_pos') {
                    $productQuery->where('is_active', true);
                }
                $product = $productQuery
                    ->lockForUpdate()
                    ->findOrFail($item['product_id']);
                $variant = isset($item['product_variant_id'])
                    ? ProductVariant::query()
                        ->where('product_id', $product->id)
                        ->when($source !== 'offline_pos', fn ($query) => $query->where('is_active', true))
                        ->lockForUpdate()
                        ->findOrFail($item['product_variant_id'])
                    : null;
                $itemKey = $product->id.':'.($variant?->id ?? 'base');
                if (isset($itemKeys[$itemKey])) {
                    throw ValidationException::withMessages([
                        'items' => ['A product or variant may only appear once in the basket.'],
                    ]);
                }
                $itemKeys[$itemKey] = true;
                $quantity = (float) $item['quantity'];
                $balance = $stockService->balanceForUpdate($product, $location->id, $variant?->id);
                $availableMilli = $stockService->milli($balance->stock)
                    - $stockService->milli($balance->reserved_stock);
                $quantityMilli = $stockService->milli($quantity);

                if ($availableMilli < $quantityMilli && $source !== 'offline_pos') {
                    throw ValidationException::withMessages([
                        'items' => ["Not enough available stock for {$product->name} at {$location->name}."],
                    ]);
                }

                $catalogSnapshotItem = $item['catalog_snapshot_item'] ?? null;
                $baseCurrencyCode = app(\App\Services\CurrencyService::class)->baseCurrency()->code;
                $unitPrice = $catalogSnapshotItem['unit_price']
                    ?? (($variant?->price ?? $product->price) / ($currencyCode === $baseCurrencyCode ? 1 : $exchangeRate));
                $unitCost = $variant?->cost_price ?? $product->cost_price;
                $unitPriceCents = (int) round((float) $unitPrice * 100);
                $lineTotalCents = (int) round($unitPriceCents * $quantity);
                $discountCents = (int) round((float) ($item['discount_amount'] ?? 0) * 100);
                $taxableLineTotalCents = max(0, $lineTotalCents - $discountCents);
                $lineTaxCents = 0;
                $taxBreakdown = [];
                $taxRates = $catalogSnapshotItem !== null
                    ? collect($catalogSnapshotItem['tax_rates'])
                    : $product->taxRates()
                        ->where('is_active', true)
                        ->orderBy('position')
                        ->orderBy('id')
                        ->get(['name', 'code', 'rate', 'is_compound']);

                foreach ($taxRates as $taxRate) {
                    $rate = (float) data_get($taxRate, 'rate');
                    $isCompound = (bool) data_get($taxRate, 'is_compound');
                    $taxBaseCents = $taxableLineTotalCents + ($isCompound ? $lineTaxCents : 0);
                    $taxAmountCents = (int) round($taxBaseCents * $rate / 100);
                    $lineTaxCents += $taxAmountCents;
                    $taxBreakdown[] = [
                        'name' => data_get($taxRate, 'name'),
                        'code' => data_get($taxRate, 'code'),
                        'rate' => data_get($taxRate, 'rate'),
                        'taxable_base' => number_format($taxBaseCents / 100, 2, '.', ''),
                        'amount' => number_format($taxAmountCents / 100, 2, '.', ''),
                    ];
                }

                $subtotalCents += $lineTotalCents;
                $taxTotalCents += $lineTaxCents;
                $lines[] = [
                    'product' => $product,
                    'product_name' => $catalogSnapshotItem['name'] ?? ($variant ? $product->name.' - '.$variant->sku : $product->name),
                    'product_variant_id' => $variant?->id,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'unit_cost' => $unitCost,
                    'line_total' => number_format($lineTotalCents / 100, 2, '.', ''),
                    'tax_total' => number_format($lineTaxCents / 100, 2, '.', ''),
                    'tax_breakdown' => $taxBreakdown,
                    'available_before_milli' => $availableMilli,
                    'shortfall_milli' => max(0, $quantityMilli - $availableMilli),
                ];
            }

            $paymentLines = $attributes['payments'] ?? [];
            $paymentMethod = $attributes['payment_method'] ?? 'online';
            $subtotal = number_format($subtotalCents / 100, 2, '.', '');
            $taxTotal = number_format($taxTotalCents / 100, 2, '.', '');
            $discount = (float) ($attributes['discount_total'] ?? 0);
            $shipping = (float) ($attributes['shipping_total'] ?? 0);
            $discountCents = (int) round($discount * 100);
            $shippingCents = (int) round($shipping * 100);
            $total = number_format(max(0, $subtotalCents - $discountCents + $taxTotalCents + $shippingCents) / 100, 2, '.', '');
            $totalBaseCents = (int) round((max(0, $subtotalCents - $discountCents + $taxTotalCents + $shippingCents)) * $exchangeRate);
            $redemption = null;
            if (isset($attributes['points_to_redeem'])) {
                if ($source !== 'pos' || $status !== 'paid' || empty($attributes['customer_id'])) {
                    throw ValidationException::withMessages([
                        'points_to_redeem' => ['Loyalty points can only be redeemed on a paid POS sale with a customer.'],
                    ]);
                }

                $redemption = app(LoyaltyService::class)->quoteRedemption(
                    (int) $attributes['customer_id'],
                    (float) $attributes['points_to_redeem'],
                    $exchangeRate,
                    $totalBaseCents,
                );
            }
            if ($status === 'paid') {
                if ($paymentLines !== []) {
                    $paymentsBaseCents = 0;
                    $currencyService = app(CurrencyService::class);
                    foreach ($paymentLines as &$payment) {
                        $paymentCurrency = strtoupper($payment['currency_code'] ?? $currencyCode);
                        $paymentRate = $currencyService->rateToBase($paymentCurrency);
                        $paymentBaseCents = (int) round((float) $payment['amount'] * 100 * $paymentRate);
                        $payment['currency_code'] = $paymentCurrency;
                        $payment['exchange_rate'] = number_format($paymentRate, 8, '.', '');
                        $payment['amount_base'] = number_format($paymentBaseCents / 100, 2, '.', '');
                        $paymentsBaseCents += $paymentBaseCents;
                    }
                    unset($payment);

                    if ($redemption !== null) {
                        $paymentsBaseCents += $redemption['amount_base_cents'];
                    }
                    if ($paymentsBaseCents !== $totalBaseCents) {
                        throw ValidationException::withMessages([
                            'payments' => ['Payment amounts, converted at their configured rates and including any loyalty redemption, must equal the sale total including tax.'],
                        ]);
                    }

                    if ($redemption !== null) {
                        $paymentLines[] = [
                            'method' => 'loyalty_redemption',
                            'amount' => $redemption['amount'],
                            'currency_code' => $currencyCode,
                            'exchange_rate' => number_format($exchangeRate, 8, '.', ''),
                            'amount_base' => $redemption['amount_base'],
                        ];
                    }
                } else {
                    $remainingCents = $subtotalCents + $taxTotalCents - (int) round((float) ($redemption['amount'] ?? 0) * 100);
                    $remainingBaseCents = $totalBaseCents - ($redemption['amount_base_cents'] ?? 0);
                    $paymentLines = [];
                    if ($remainingCents > 0) {
                        if (! isset($attributes['payment_method'])) {
                            throw ValidationException::withMessages([
                                'payments' => ['Provide payment details for the balance remaining after loyalty redemption.'],
                            ]);
                        }
                        $paymentLines[] = [
                            'method' => $paymentMethod,
                            'amount' => number_format($remainingCents / 100, 2, '.', ''),
                            'currency_code' => $currencyCode,
                            'exchange_rate' => number_format($exchangeRate, 8, '.', ''),
                            'amount_base' => number_format($remainingBaseCents / 100, 2, '.', ''),
                        ];
                    }
                    if ($redemption !== null) {
                        $paymentLines[] = [
                            'method' => 'loyalty_redemption',
                            'amount' => $redemption['amount'],
                            'currency_code' => $currencyCode,
                            'exchange_rate' => number_format($exchangeRate, 8, '.', ''),
                            'amount_base' => $redemption['amount_base'],
                        ];
                    }
                }
                $paymentMethod = count($paymentLines) > 1 ? 'split' : $paymentLines[0]['method'];
            }

            $cashierShift = null;
            if (in_array($source, ['pos', 'offline_pos'], true) && $cashier) {
                $cashierShift = CashierShift::query()
                    ->where('cashier_id', $cashier->id)
                    ->where('status', 'open')
                    ->lockForUpdate()
                    ->first();

                if ($cashier->role === 'cashier' && ! $cashierShift && $source === 'pos') {
                    throw ValidationException::withMessages([
                        'cashier_shift' => ['Open a cashier shift before completing a POS sale.'],
                    ]);
                }
            }

            $sale = Sale::create([
                'sale_number' => 'SL-'.$this->saleSuffix(),
                'client_order_id' => $attributes['client_order_id'] ?? null,
                'client_payload_hash' => $attributes['client_payload_hash'] ?? null,
                'client_completed_at' => $attributes['client_completed_at'] ?? null,
                'offline_synced_at' => $source === 'offline_pos' ? now() : null,
                'has_inventory_conflict' => $source === 'offline_pos'
                    && collect($lines)->contains(fn (array $line) => $line['shortfall_milli'] > 0),
                'cashier_id' => $cashier?->id,
                'store_location_id' => $location->id,
                'sales_channel_id' => $attributes['sales_channel_id'] ?? null,
                'external_order_id' => $attributes['external_order_id'] ?? null,
                'external_payload_hash' => $attributes['external_payload_hash'] ?? null,
                'customer_id' => $attributes['customer_id'] ?? null,
                'coupon_id' => $attributes['coupon_id'] ?? null,
                'customer_name' => $attributes['customer_name'] ?? null,
                'customer_phone' => $attributes['customer_phone'] ?? null,
                'customer_email' => $attributes['customer_email'] ?? null,
                'billing_address' => $attributes['billing_address'] ?? null,
                'shipping_address' => $attributes['shipping_address'] ?? null,
                'discount_total' => number_format($discountCents / 100, 2, '.', ''),
                'shipping_total' => number_format($shippingCents / 100, 2, '.', ''),
                'subtotal' => $subtotal,
                'tax_total' => $taxTotal,
                'total' => $total,
                'currency' => $currencyCode,
                'exchange_rate' => number_format($exchangeRate, 8, '.', ''),
                'base_subtotal' => number_format((int) round($subtotalCents * $exchangeRate) / 100, 2, '.', ''),
                'base_tax_total' => number_format((int) round($taxTotalCents * $exchangeRate) / 100, 2, '.', ''),
                'base_total' => number_format($totalBaseCents / 100, 2, '.', ''),
                'amount_paid' => $status === 'paid' ? $total : '0.00',
                'balance_due' => $status === 'paid' ? '0.00' : $total,
                'payment_method' => $paymentMethod,
                'status' => $status,
                'source' => $source,
                'delivery_status' => $attributes['delivery_status'] ?? null,
                'tracking_token' => $attributes['tracking_token'] ?? null,
                'carrier_name' => $attributes['carrier_name'] ?? null,
                'carrier_tracking_number' => $attributes['carrier_tracking_number'] ?? null,
            ]);

            foreach ($lines as $line) {
                $product = $line['product'];
                $quantityMilli = $stockService->milli($line['quantity']);
                $variantId = $line['product_variant_id'];
                if ($source === 'channel') {
                    $stockService->reserve($product, $location->id, $quantityMilli, $variantId);
                    StockReservation::create([
                        'store_location_id' => $location->id,
                        'product_id' => $product->id,
                        'product_variant_id' => $variantId,
                        'reference_type' => Sale::class,
                        'reference_id' => $sale->id,
                        'quantity' => $line['quantity'],
                        'expires_at' => now()->addMinutes(30),
                        'status' => 'reserved',
                    ]);
                    $balance = $stockService->balanceForUpdate($product, $location->id, $variantId);
                } else {
                    $balance = $source === 'offline_pos'
                        ? $stockService->removeForOfflineSale($product, $location->id, $quantityMilli, $variantId)
                        : $stockService->remove($product, $location->id, $quantityMilli, $variantId);
                }

                $saleItem = $sale->items()->create([
                    'product_id' => $product->id,
                    'product_variant_id' => $variantId,
                    'product_name' => $line['product_name'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'unit_cost' => $line['unit_cost'],
                    'line_total' => $line['line_total'],
                    'tax_total' => $line['tax_total'],
                    'tax_breakdown' => $line['tax_breakdown'],
                ]);

                if ($source !== 'channel') {
                    $stockService->recordMovement(
                        $product,
                        $cashier?->id,
                        $location->id,
                        $source === 'marketplace' ? 'website_sale' : 'sale',
                        -$quantityMilli,
                        $sale->sale_number,
                        match ($source) {
                            'marketplace' => 'Website order',
                            'offline_pos' => 'Synced offline POS checkout',
                            default => 'POS checkout',
                        },
                        $balance,
                        $variantId,
                    );
                }

                if ($source === 'offline_pos' && $line['shortfall_milli'] > 0) {
                    OfflineStockConflict::create([
                        'sale_id' => $sale->id,
                        'sale_item_id' => $saleItem->id,
                        'product_id' => $product->id,
                        'product_variant_id' => $variantId,
                        'store_location_id' => $location->id,
                        'quantity_sold' => $stockService->formatMilli($quantityMilli),
                        'available_before' => $stockService->formatMilli($line['available_before_milli']),
                        'shortfall' => $stockService->formatMilli($line['shortfall_milli']),
                        'status' => 'open',
                    ]);
                }
            }

            foreach ($paymentLines as $payment) {
                $sale->payments()->create([
                    'cashier_shift_id' => $cashierShift?->id,
                    'method' => $payment['method'],
                    'amount' => $payment['amount'],
                    'currency_code' => $payment['currency_code'] ?? $currencyCode,
                    'exchange_rate' => $payment['exchange_rate'] ?? number_format($exchangeRate, 8, '.', ''),
                    'amount_base' => $payment['amount_base'] ?? number_format((float) $payment['amount'] * $exchangeRate, 2, '.', ''),
                    'reference' => $payment['reference'] ?? null,
                ]);
            }

            if ($redemption !== null) {
                app(LoyaltyService::class)->redeemForSale($sale, $redemption);
            }

            if ($sale->status === 'paid') {
                app(AccountingPostingService::class)->recordPaidSale($sale);
                app(LoyaltyService::class)->awardForSale($sale);
            }

            if ($source === 'channel') {
                app(ChannelWebhookService::class)->queueEvent('order.status_changed', [
                    'external_order_id' => $sale->external_order_id,
                    'sale_number' => $sale->sale_number,
                    'status' => $sale->status,
                    'delivery_status' => $sale->delivery_status,
                ], $sale->sales_channel_id);
            }
            if ($posHold) {
                $posHold->update([
                    'status' => 'completed',
                    'sale_id' => $sale->id,
                    'completed_at' => now(),
                ]);
            }

            return $sale->load(['items', 'payments', 'cashier', 'offlineStockConflicts.product']);
        });
    }

    private function saleSuffix(): string
    {
        return now()->format('ymd').'-'.Str::upper(Str::random(6));
    }
}
