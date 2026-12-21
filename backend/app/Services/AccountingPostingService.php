<?php

namespace App\Services;

use App\Models\AccountingPostingEvent;
use App\Models\AccountingPostingRule;
use App\Models\FiscalPeriod;
use App\Models\InventoryMovement;
use App\Models\InventoryTransfer;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\PurchaseReceipt;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\SupplierBill;
use App\Models\SupplierBillSettlement;
use App\Models\SupplierDebitNote;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AccountingPostingService
{
    public function recordStockAdjustment(InventoryMovement $movement): ?AccountingPostingEvent
    {
        if (! $movement->id || ! in_array($movement->type, ['adjustment', 'damage', 'expiry', 'stock_count_adjustment'], true)) {
            return null;
        }

        $quantityMilli = abs((int) round((float) $movement->quantity_change * 1000));
        $costCents = $this->stockCostCents($quantityMilli, $movement->unit_cost_snapshot);
        $isGain = (float) $movement->quantity_change > 0;
        $eventKey = $isGain ? 'stock_adjustment_gain' : 'stock_adjustment_loss';
        $amountKeys = $isGain
            ? ['inventory_asset', 'inventory_adjustment_gain']
            : ['inventory_asset', 'inventory_shrinkage_expense'];
        $amount = $this->amount($costCents);
        $baseCurrencyCode = app(CurrencyService::class)->baseCurrency()->code;
        $event = $this->storeEvent(
            $eventKey,
            InventoryMovement::class,
            $movement->id,
            $movement->created_at?->toDateString() ?? today()->toDateString(),
            $baseCurrencyCode,
            1,
            array_fill_keys($amountKeys, $amount),
        );

        if ($costCents === 0 && (float) $movement->unit_cost_snapshot <= 0) {
            $event->update(['last_error' => 'A unit-cost snapshot is required to value this stock adjustment.']);

            return $event->refresh();
        }

        return $event;
    }

    public function recordInventoryTransferVariance(InventoryTransfer $transfer): ?AccountingPostingEvent
    {
        if (! $transfer->id || $transfer->status !== 'received') {
            return null;
        }

        $transfer->loadMissing(['items.product']);
        $varianceCents = 0;
        $missingCost = false;
        $hasShortage = false;
        foreach ($transfer->items as $item) {
            $shortageMilli = max(
                0,
                (int) round(((float) $item->dispatched_quantity - (float) $item->received_quantity) * 1000),
            );
            if ($shortageMilli === 0) {
                continue;
            }
            $hasShortage = true;

            $unitCost = $item->unit_cost_snapshot;
            if ($unitCost === null || (float) $unitCost <= 0) {
                $unitCost = app(InventoryStockService::class)->unitCost($item->product, $item->product_variant_id);
                $missingCost = true;
            }
            $varianceCents += $this->stockCostCents($shortageMilli, $unitCost);
        }
        if (! $hasShortage) {
            return null;
        }

        $baseCurrencyCode = app(CurrencyService::class)->baseCurrency()->code;
        $event = $this->storeEvent(
            'inventory_transfer_variance',
            InventoryTransfer::class,
            $transfer->id,
            $transfer->received_at?->toDateString() ?? today()->toDateString(),
            $baseCurrencyCode,
            1,
            [
                'inventory_asset' => $this->amount($varianceCents),
                'inventory_shrinkage_expense' => $this->amount($varianceCents),
            ],
        );
        if ($missingCost || $varianceCents === 0) {
            $reason = $varianceCents === 0
                ? 'A valid unit-cost snapshot is required to value this transfer shortage.'
                : 'One or more legacy transfer items have no dispatch-time unit-cost snapshot; current cost was used.';
            $event->update(['last_error' => $reason]);
        }

        return $event->refresh();
    }

    public function recordApprovedSupplierBill(SupplierBill $bill): ?AccountingPostingEvent
    {
        if ($bill->status !== 'approved' || ! $bill->id) {
            return null;
        }

        return $this->storeEvent(
            'supplier_bill_approved',
            SupplierBill::class,
            $bill->id,
            $bill->bill_date->toDateString(),
            $bill->currency_code,
            (float) $bill->exchange_rate,
            [
                'goods_received_not_invoiced' => $bill->subtotal,
                'recoverable_purchase_tax' => $bill->tax_total,
                'accounts_payable' => $bill->total,
            ],
        );
    }

    public function recordSupplierBillSettlement(SupplierBillSettlement $settlement): ?AccountingPostingEvent
    {
        $settlement->loadMissing('bill');
        $bill = $settlement->bill;
        if ($settlement->status !== 'completed' || ! $bill || ! $settlement->id) {
            return null;
        }

        return $this->storeEvent(
            'supplier_bill_settled',
            SupplierBillSettlement::class,
            $settlement->id,
            $settlement->settled_on->toDateString(),
            $bill->currency_code,
            (float) $bill->exchange_rate,
            [
                'accounts_payable' => $settlement->amount,
                'supplier_payment' => $settlement->amount,
            ],
        );
    }

    public function recordApprovedSupplierDebitNote(SupplierDebitNote $debitNote): ?AccountingPostingEvent
    {
        $debitNote->loadMissing('bill');
        $bill = $debitNote->bill;
        if ($debitNote->status !== 'approved' || ! $bill || ! $debitNote->id) {
            return null;
        }

        return $this->storeEvent(
            'supplier_debit_note_approved',
            SupplierDebitNote::class,
            $debitNote->id,
            $debitNote->issued_on->toDateString(),
            $debitNote->currency_code,
            (float) $debitNote->exchange_rate,
            [
                'accounts_payable' => $debitNote->amount,
                'supplier_debit_note_credit' => $debitNote->amount,
            ],
        );
    }

    public function recordPurchaseReceipt(PurchaseReceipt $receipt): ?AccountingPostingEvent
    {
        $receipt->loadMissing(['purchaseOrder', 'items']);
        $order = $receipt->purchaseOrder;
        if (! $order || ! $receipt->id) {
            return null;
        }

        $foreignCents = (int) $receipt->items->sum(
            fn ($item) => (int) round((float) $item->unit_cost * (float) $item->quantity * 100),
        );
        if ($foreignCents <= 0) {
            return null;
        }
        $exchangeRate = (float) $order->exchange_rate;
        if ($exchangeRate <= 0) {
            return null;
        }
        $amounts = [
            'goods_received_not_invoiced' => $this->amount($foreignCents),
            'inventory_asset' => $this->amount((int) round($foreignCents * $exchangeRate)),
        ];

        return $this->storeEvent(
            'purchase_receipt',
            PurchaseReceipt::class,
            $receipt->id,
            $receipt->received_at->toDateString(),
            $order->currency,
            $exchangeRate,
            $amounts,
        );
    }

    public function recordCompletedSaleReturn(SaleReturn $saleReturn): ?AccountingPostingEvent
    {
        if ($saleReturn->status !== 'completed' || ! $saleReturn->id) {
            return null;
        }
        $saleReturn->loadMissing(['sale', 'items.saleItem', 'refunds']);
        $sale = $saleReturn->sale;
        if (! $sale) {
            return null;
        }
        $restockedCostCents = (int) $saleReturn->items
            ->where('restock', true)
            ->sum(fn ($item) => (int) round((float) $item->saleItem->unit_cost * (float) $item->quantity * 100));
        $refunds = $saleReturn->refunds
            ->where('status', 'completed')
            ->groupBy('method')
            ->map(fn ($items) => $this->amount((int) round((float) $items->sum('amount') * 100)));
        $baseAmounts = [
            'sales_returns' => $this->amount((int) round((float) $saleReturn->subtotal * 100)),
            'sales_tax_refund' => $this->amount((int) round((float) $saleReturn->tax_total * 100)),
            'refund_cash' => $refunds->get('cash', '0.00'),
            'refund_mobile_money' => $refunds->get('mobile_money', '0.00'),
            'refund_card' => $refunds->get('card', '0.00'),
            'refund_loyalty_points' => $refunds->get('loyalty_points', '0.00'),
            'cost_of_goods_sold' => $this->amount($restockedCostCents),
            'inventory_asset' => $this->amount($restockedCostCents),
        ];

        return $this->storeEvent(
            'sale_return_completed',
            SaleReturn::class,
            $saleReturn->id,
            today()->toDateString(),
            $sale->currency,
            (float) $sale->exchange_rate,
            $baseAmounts,
        );
    }

    public function recordPaidPayrollRun(PayrollRun $payrollRun): ?AccountingPostingEvent
    {
        if ($payrollRun->status !== 'paid' || ! $payrollRun->id) {
            return null;
        }

        $items = $payrollRun->items()->with('payout')->get();
        $amounts = [
            'payroll_gross' => number_format((float) $items->sum('gross_pay'), 2, '.', ''),
            'payroll_employee_deductions' => number_format((float) $items->sum('total_deductions'), 2, '.', ''),
            'payroll_employer_contributions_expense' => number_format((float) $items->sum('total_employer_contributions'), 2, '.', ''),
            'payroll_employer_contribution_payable' => number_format((float) $items->sum('total_employer_contributions'), 2, '.', ''),
            'payroll_net_paid' => number_format((float) $items->sum(fn ($item) => (float) ($item->payout?->amount_base ?? 0)), 2, '.', ''),
        ];
        $baseCurrencyCode = app(CurrencyService::class)->baseCurrency()->code;

        return DB::transaction(function () use ($payrollRun, $amounts, $baseCurrencyCode) {
            $event = AccountingPostingEvent::query()->firstOrCreate(
                [
                    'event_key' => 'payroll_paid',
                    'source_type' => PayrollRun::class,
                    'source_id' => $payrollRun->id,
                ],
                [
                    'occurred_on' => $payrollRun->pay_date->toDateString(),
                    'currency_code' => $baseCurrencyCode,
                    'exchange_rate' => 1,
                    'amounts' => $amounts,
                    'status' => 'pending',
                ],
            );
            if ($event->amounts !== $amounts) {
                throw new \LogicException('A payroll accounting event already exists with different amounts.');
            }

            return $this->attempt($event, $baseCurrencyCode);
        });
    }

    public function recordPaidSale(Sale $sale): ?AccountingPostingEvent
    {
        if ($sale->status !== 'paid' || ! $sale->id) {
            return null;
        }

        $paymentBaseTotals = $sale->payments()
            ->selectRaw('method, SUM(amount_base) as total')
            ->groupBy('method')
            ->pluck('total', 'method');
        $exchangeRate = (float) $sale->exchange_rate;
        $payments = $paymentBaseTotals->map(
            fn ($total) => number_format(round((float) $total / $exchangeRate, 2), 2, '.', ''),
        );
        $costOfGoodsSold = (int) round($sale->items()
            ->get()
            ->sum(fn ($item) => (float) ($item->unit_cost ?? 0) * (float) $item->quantity) * 100);
        $amounts = [
            'payment_cash' => number_format((float) $payments->get('cash', 0), 2, '.', ''),
            'payment_mobile_money' => number_format((float) $payments->get('mobile_money', 0), 2, '.', ''),
            'payment_card' => number_format((float) $payments->get('card', 0), 2, '.', ''),
            'payment_online' => number_format((float) $payments->get('online', 0), 2, '.', ''),
            'payment_loyalty_redemption' => number_format((float) $payments->get('loyalty_redemption', 0), 2, '.', ''),
            'accounts_receivable' => number_format((float) $sale->balance_due, 2, '.', ''),
            'sales_subtotal' => number_format((float) $sale->subtotal, 2, '.', ''),
            'sales_tax' => number_format((float) $sale->tax_total, 2, '.', ''),
            'cost_of_goods_sold' => number_format($costOfGoodsSold / 100, 2, '.', ''),
            'inventory_asset' => number_format($costOfGoodsSold / 100, 2, '.', ''),
        ];
        $baseCurrencyCode = app(CurrencyService::class)->baseCurrency()->code;
        $event = DB::transaction(function () use ($sale, $amounts, $baseCurrencyCode) {
            $event = AccountingPostingEvent::query()->firstOrCreate(
                [
                    'event_key' => 'sale_paid',
                    'source_type' => Sale::class,
                    'source_id' => $sale->id,
                ],
                [
                    'occurred_on' => $sale->created_at?->toDateString() ?? today()->toDateString(),
                    'currency_code' => $sale->currency ?? 'GHS',
                    'exchange_rate' => $sale->exchange_rate,
                    'amounts' => $amounts,
                    'status' => 'pending',
                ],
            );
            if ($event->amounts !== $amounts) {
                throw new \LogicException('A sale accounting event already exists with different amounts.');
            }

            return $this->attempt($event, $baseCurrencyCode);
        });

        return $event;
    }

    public function retry(AccountingPostingEvent $postingEvent): AccountingPostingEvent
    {
        return DB::transaction(function () use ($postingEvent) {
            $event = AccountingPostingEvent::query()->lockForUpdate()->findOrFail($postingEvent->id);

            return $this->attempt($event, app(CurrencyService::class)->baseCurrency()->code);
        });
    }

    private function storeEvent(
        string $eventKey,
        string $sourceType,
        int $sourceId,
        string $occurredOn,
        string $currencyCode,
        float $exchangeRate,
        array $amounts,
    ): AccountingPostingEvent {
        $baseCurrencyCode = app(CurrencyService::class)->baseCurrency()->code;

        return DB::transaction(function () use ($eventKey, $sourceType, $sourceId, $occurredOn, $currencyCode, $exchangeRate, $amounts, $baseCurrencyCode) {
            $event = AccountingPostingEvent::query()->firstOrCreate(
                [
                    'event_key' => $eventKey,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                ],
                [
                    'occurred_on' => $occurredOn,
                    'currency_code' => $currencyCode,
                    'exchange_rate' => $exchangeRate,
                    'amounts' => $amounts,
                    'status' => 'pending',
                ],
            );
            if ($event->amounts !== $amounts) {
                throw new \LogicException('An accounting event already exists with different amounts.');
            }

            return $this->attempt($event, $baseCurrencyCode);
        });
    }

    private function attempt(AccountingPostingEvent $event, string $baseCurrencyCode): AccountingPostingEvent
    {
        if ($event->status === 'posted') {
            return $event->load('journalEntry');
        }

        $rules = AccountingPostingRule::query()
            ->with('account')
            ->where('event_key', $event->event_key)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();
        if ($rules->isEmpty()) {
            return $this->pend($event, 'No active posting rules are configured for this event.');
        }
        if ($event->exchange_rate === null) {
            return $this->pend($event, 'A verified exchange-rate snapshot is required before posting this foreign-currency sale.');
        }

        $missingAmounts = collect($event->amounts)
            ->filter(fn ($amount) => $this->cents($amount) > 0)
            ->keys()
            ->diff($rules->pluck('amount_key')->unique());
        if ($missingAmounts->isNotEmpty()) {
            return $this->pend($event, 'Missing posting rules for: '.$missingAmounts->implode(', ').'.');
        }

        $period = FiscalPeriod::query()
            ->where('status', 'open')
            ->whereDate('starts_on', '<=', $event->occurred_on->toDateString())
            ->whereDate('ends_on', '>=', $event->occurred_on->toDateString())
            ->lockForUpdate()
            ->first();
        if (! $period) {
            return $this->pend($event, 'No open fiscal period contains the event date.');
        }

        $lines = $this->journalLines(
            $rules,
            $event->amounts,
            $event->currency_code,
            $baseCurrencyCode,
            (float) $event->exchange_rate,
        );
        if ($lines->count() < 2) {
            return $this->pend($event, 'Posting rules did not produce at least two non-zero journal lines.');
        }
        $debits = $lines->sum(fn ($line) => $this->cents($line['debit_base']));
        $credits = $lines->sum(fn ($line) => $this->cents($line['credit_base']));
        if ($debits !== $credits) {
            return $this->pend($event, 'Configured posting rules do not balance this financial event.');
        }

        $entry = JournalEntry::create([
            'entry_number' => 'JRN-'.now()->format('ymd').'-'.\Illuminate\Support\Str::upper(\Illuminate\Support\Str::random(6)),
            'fiscal_period_id' => $period->id,
            'entry_date' => $event->occurred_on,
            'status' => 'posted',
            'source_type' => AccountingPostingEvent::class,
            'source_id' => $event->id,
            'idempotency_key' => 'accounting-event:'.$event->id,
            'payload_hash' => hash('sha256', json_encode($event->amounts, JSON_THROW_ON_ERROR)),
            'description' => 'Automatic posting for '.$event->event_key.' '.$event->source_type.'#'.$event->source_id,
            'posted_at' => now(),
        ]);
        $entry->lines()->createMany($lines->all());
        $event->update([
            'status' => 'posted',
            'journal_entry_id' => $entry->id,
            'last_error' => null,
            'attempts' => $event->attempts + 1,
            'posted_at' => now(),
        ]);

        return $event->refresh()->load('journalEntry');
    }

    private function journalLines(
        Collection $rules,
        array $amounts,
        string $currencyCode,
        string $baseCurrencyCode,
        float $exchangeRate,
    ): Collection
    {
        return $rules->filter(fn (AccountingPostingRule $rule) => $this->cents($amounts[$rule->amount_key] ?? 0) > 0)
            ->map(function (AccountingPostingRule $rule) use ($amounts, $currencyCode, $baseCurrencyCode, $exchangeRate) {
                $amount = $this->cents($amounts[$rule->amount_key]);
                $isBaseAmount = in_array($rule->amount_key, ['cost_of_goods_sold', 'inventory_asset'], true);
                $lineCurrencyCode = $isBaseAmount ? $baseCurrencyCode : $currencyCode;
                $lineExchangeRate = $isBaseAmount ? 1 : $exchangeRate;
                $baseAmount = (int) round($amount * $lineExchangeRate);

                return [
                    'ledger_account_id' => $rule->ledger_account_id,
                    'cost_centre_id' => $rule->cost_centre_id,
                    'currency_code' => $lineCurrencyCode,
                    'exchange_rate' => number_format($lineExchangeRate, 8, '.', ''),
                    'debit' => $rule->side === 'debit' ? $this->amount($amount) : '0.00',
                    'credit' => $rule->side === 'credit' ? $this->amount($amount) : '0.00',
                    'debit_base' => $rule->side === 'debit' ? $this->amount($baseAmount) : '0.00',
                    'credit_base' => $rule->side === 'credit' ? $this->amount($baseAmount) : '0.00',
                ];
            })
            ->values();
    }

    private function pend(AccountingPostingEvent $event, string $reason): AccountingPostingEvent
    {
        $event->update([
            'status' => 'pending',
            'last_error' => $reason,
            'attempts' => $event->attempts + 1,
        ]);

        return $event->refresh();
    }

    private function cents(string|int|float|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private function amount(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private function stockCostCents(int $quantityMilli, string|int|float|null $unitCost): int
    {
        if ($unitCost === null || (float) $unitCost <= 0) {
            return 0;
        }

        $costTenThousandths = (int) round((float) $unitCost * 10000);

        return (int) round($quantityMilli * $costTenThousandths / 100000);
    }
}
