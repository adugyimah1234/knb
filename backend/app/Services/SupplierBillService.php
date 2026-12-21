<?php

namespace App\Services;

use App\Models\AccountingPostingEvent;
use App\Models\BankAccount;
use App\Models\FiscalPeriod;
use App\Models\JournalEntryLine;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceiptItem;
use App\Models\SupplierBill;
use App\Models\SupplierBillSettlement;
use App\Models\SupplierDebitNote;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SupplierBillService
{
    public function createDraft(array $data, User $user): SupplierBill
    {
        return DB::transaction(function () use ($data, $user) {
            $order = PurchaseOrder::query()
                ->where('supplier_id', $data['supplier_id'])
                ->lockForUpdate()
                ->findOrFail($data['purchase_order_id']);
            if (! in_array($order->status, ['partially_received', 'received'], true)) {
                throw ValidationException::withMessages([
                    'purchase_order_id' => ['Supplier bills must be matched to goods already received against the purchase order.'],
                ]);
            }

            $seenReceiptItems = [];
            $lines = [];
            $subtotalCents = 0;
            foreach ($data['lines'] as $inputLine) {
                $receiptItemId = (int) $inputLine['purchase_receipt_item_id'];
                if (isset($seenReceiptItems[$receiptItemId])) {
                    throw ValidationException::withMessages([
                        'lines' => ['Each goods-received line may appear only once on a supplier bill.'],
                    ]);
                }
                $seenReceiptItems[$receiptItemId] = true;
                $receiptItem = PurchaseReceiptItem::query()
                    ->whereHas('receipt', fn ($query) => $query->where('purchase_order_id', $order->id))
                    ->lockForUpdate()
                    ->findOrFail($receiptItemId);
                $requestedMilli = (int) round((float) $inputLine['quantity'] * 1000);
                $alreadyBilledMilli = (int) round((float) $receiptItem->billLines()
                    ->whereHas('bill', fn ($query) => $query->where('status', '!=', 'void'))
                    ->sum('quantity') * 1000);
                $receivedMilli = (int) round((float) $receiptItem->quantity * 1000);
                if ($requestedMilli + $alreadyBilledMilli > $receivedMilli) {
                    throw ValidationException::withMessages([
                        'lines' => ["The bill quantity exceeds the uninvoiced received quantity for receipt line {$receiptItem->id}."],
                    ]);
                }

                $lineCents = (int) round((float) $receiptItem->unit_cost * $requestedMilli / 1000 * 100);
                $subtotalCents += $lineCents;
                $lines[] = [
                    'receipt_item' => $receiptItem,
                    'quantity' => number_format($requestedMilli / 1000, 3, '.', ''),
                    'unit_cost' => $receiptItem->unit_cost,
                    'subtotal' => number_format($lineCents / 100, 2, '.', ''),
                ];
            }
            if ($subtotalCents <= 0) {
                throw ValidationException::withMessages(['lines' => ['The supplier bill subtotal must be greater than zero.']]);
            }

            $subtotal = $subtotalCents;
            $tax = (int) round((float) ($data['tax_total'] ?? 0) * 100);
            $total = $subtotal + $tax;
            $bill = SupplierBill::create([
                'bill_number' => 'BILL-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
                'supplier_invoice_number' => $data['supplier_invoice_number'],
                'supplier_id' => $order->supplier_id,
                'purchase_order_id' => $order->id,
                'bill_date' => $data['bill_date'],
                'due_date' => $data['due_date'],
                'currency_code' => $order->currency,
                'exchange_rate' => $order->exchange_rate,
                'subtotal' => number_format($subtotal / 100, 2, '.', ''),
                'tax_total' => number_format($tax / 100, 2, '.', ''),
                'total' => number_format($total / 100, 2, '.', ''),
                'status' => 'draft',
                'created_by' => $user->id,
            ]);
            foreach ($lines as $line) {
                $bill->lines()->create([
                    'purchase_receipt_item_id' => $line['receipt_item']->id,
                    'quantity' => $line['quantity'],
                    'unit_cost' => $line['unit_cost'],
                    'subtotal' => $line['subtotal'],
                ]);
            }

            return $bill->load(['supplier:id,name', 'purchaseOrder:id,order_number', 'creator:id,name', 'lines.receiptItem.receipt']);
        });
    }

    public function approve(SupplierBill $supplierBill, User $user, AccountingPostingService $postingService): SupplierBill
    {
        return DB::transaction(function () use ($supplierBill, $user, $postingService) {
            $bill = SupplierBill::query()->lockForUpdate()->findOrFail($supplierBill->id);
            if ($bill->status !== 'draft') {
                throw ValidationException::withMessages(['status' => ['Only draft supplier bills can be approved.']]);
            }
            if ($bill->created_by === $user->id) {
                throw ValidationException::withMessages([
                    'supplier_bill' => ['The person who entered a supplier bill cannot approve it.'],
                ]);
            }
            $bill->update([
                'status' => 'approved',
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);
            $postingEvent = $postingService->recordApprovedSupplierBill($bill->refresh());

            return $bill->refresh()->load([
                'supplier:id,name',
                'purchaseOrder:id,order_number',
                'creator:id,name',
                'approver:id,name',
                'lines.receiptItem.receipt',
            ])->setRelation('postingEvent', $postingEvent);
        });
    }

    public function settle(
        SupplierBill $supplierBill,
        array $data,
        User $user,
        AccountingPostingService $postingService,
    ): SupplierBillSettlement {
        return DB::transaction(function () use ($supplierBill, $data, $user, $postingService) {
            $bill = SupplierBill::query()->lockForUpdate()->findOrFail($supplierBill->id);
            if (! in_array($bill->status, ['approved', 'partially_paid'], true)) {
                throw ValidationException::withMessages(['status' => ['Only approved unpaid supplier bills can be settled.']]);
            }
            $period = FiscalPeriod::query()
                ->where('status', 'open')
                ->whereDate('starts_on', '<=', $data['settled_on'])
                ->whereDate('ends_on', '>=', $data['settled_on'])
                ->lockForUpdate()
                ->first();
            if (! $period) {
                throw ValidationException::withMessages([
                    'settled_on' => ['Payments must be dated within an open fiscal period.'],
                ]);
            }

            $account = \App\Models\LedgerAccount::query()
                ->whereKey($data['ledger_account_id'])
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();
            if (! $account || $account->type !== 'asset' || $account->currency !== $bill->currency_code) {
                throw ValidationException::withMessages([
                    'ledger_account_id' => ['Choose an active asset account in the supplier bill currency.'],
                ]);
            }
            if ($account->is_cash_equivalent === false && ! BankAccount::query()
                ->where('ledger_account_id', $account->id)
                ->where('is_active', true)
                ->exists()) {
                throw ValidationException::withMessages([
                    'ledger_account_id' => ['Payments must use a cash-equivalent account or an active linked bank account.'],
                ]);
            }

            $settledCents = (int) round((float) $bill->settlements()->where('status', 'completed')->sum('amount') * 100);
            $creditedCents = (int) round((float) $bill->debitNotes()->where('status', 'approved')->sum('amount') * 100);
            $amountCents = (int) round((float) $data['amount'] * 100);
            $outstandingCents = (int) round((float) $bill->total * 100) - $settledCents - $creditedCents;
            if ($amountCents <= 0 || $amountCents > $outstandingCents) {
                throw ValidationException::withMessages([
                    'amount' => ['Settlement amount must be positive and cannot exceed the supplier bill balance.'],
                ]);
            }

            $settlement = $bill->settlements()->create([
                'ledger_account_id' => $account->id,
                'created_by' => $user->id,
                'settled_on' => $data['settled_on'],
                'method' => $data['method'],
                'reference' => $data['reference'] ?? null,
                'amount' => number_format($amountCents / 100, 2, '.', ''),
                'amount_base' => number_format($amountCents * (float) $bill->exchange_rate / 100, 2, '.', ''),
                'status' => 'completed',
            ]);
            $newSettledCents = $settledCents + $amountCents;
            $remainingCents = (int) round((float) $bill->total * 100) - $newSettledCents - $creditedCents;
            $bill->update([
                'status' => $remainingCents <= 0
                    ? ($creditedCents > 0 ? 'settled' : 'paid')
                    : ($newSettledCents > 0 ? 'partially_paid' : 'approved'),
            ]);
            $postingEvent = $postingService->recordSupplierBillSettlement($settlement->refresh()->load('bill'));

            return $settlement->refresh()->load('bill', 'ledgerAccount:id,code,name')->setRelation('postingEvent', $postingEvent);
        });
    }

    public function createDebitNote(SupplierBill $supplierBill, array $data, User $user): SupplierDebitNote
    {
        return DB::transaction(function () use ($supplierBill, $data, $user) {
            $bill = SupplierBill::query()->lockForUpdate()->findOrFail($supplierBill->id);
            if (! in_array($bill->status, ['approved', 'partially_paid'], true)) {
                throw ValidationException::withMessages([
                    'supplier_bill' => ['Debit notes can only be raised against an outstanding approved bill.'],
                ]);
            }
            $account = \App\Models\LedgerAccount::query()
                ->whereKey($data['counter_account_id'])
                ->where('is_active', true)
                ->where('currency', $bill->currency_code)
                ->first();
            if (! $account) {
                throw ValidationException::withMessages([
                    'counter_account_id' => ['Choose an active ledger account in the supplier bill currency.'],
                ]);
            }

            $reservedCents = (int) round((float) $bill->settlements()->where('status', 'completed')->sum('amount') * 100)
                + (int) round((float) $bill->debitNotes()->whereIn('status', ['draft', 'approved'])->sum('amount') * 100);
            $amountCents = (int) round((float) $data['amount'] * 100);
            if ($amountCents <= 0 || $reservedCents + $amountCents > (int) round((float) $bill->total * 100)) {
                throw ValidationException::withMessages([
                    'amount' => ['Debit note amount must be positive and cannot exceed the uncredited bill balance.'],
                ]);
            }

            return $bill->debitNotes()->create([
                'debit_note_number' => 'DN-'.now()->format('ymd').'-'.Str::upper(Str::random(6)),
                'supplier_reference' => $data['supplier_reference'],
                'counter_account_id' => $account->id,
                'currency_code' => $bill->currency_code,
                'exchange_rate' => $bill->exchange_rate,
                'amount' => number_format($amountCents / 100, 2, '.', ''),
                'issued_on' => $data['issued_on'],
                'reason' => $data['reason'],
                'status' => 'draft',
                'created_by' => $user->id,
            ])->load(['bill:id,bill_number,total', 'counterAccount:id,code,name', 'creator:id,name']);
        });
    }

    public function approveDebitNote(
        SupplierBill $supplierBill,
        SupplierDebitNote $supplierDebitNote,
        User $user,
        AccountingPostingService $postingService,
    ): SupplierDebitNote {
        return DB::transaction(function () use ($supplierBill, $supplierDebitNote, $user, $postingService) {
            $bill = SupplierBill::query()->lockForUpdate()->findOrFail($supplierBill->id);
            if (! in_array($bill->status, ['approved', 'partially_paid'], true)) {
                throw ValidationException::withMessages(['supplier_bill' => ['This supplier bill is no longer outstanding.']]);
            }
            $note = $bill->debitNotes()->lockForUpdate()->findOrFail($supplierDebitNote->id);
            if ($note->status !== 'draft') {
                throw ValidationException::withMessages(['status' => ['Only draft debit notes can be approved.']]);
            }
            if ($note->created_by === $user->id) {
                throw ValidationException::withMessages(['debit_note' => ['The person who created a debit note cannot approve it.']]);
            }
            $settledCents = (int) round((float) $bill->settlements()->where('status', 'completed')->sum('amount') * 100);
            $approvedCents = (int) round((float) $bill->debitNotes()->where('status', 'approved')->sum('amount') * 100);
            $noteCents = (int) round((float) $note->amount * 100);
            if ($settledCents + $approvedCents + $noteCents > (int) round((float) $bill->total * 100)) {
                throw ValidationException::withMessages(['amount' => ['The debit note exceeds the remaining supplier bill balance.']]);
            }

            $note->update([
                'status' => 'approved',
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);
            $postingEvent = $postingService->recordApprovedSupplierDebitNote($note->refresh());
            $newCreditCents = $approvedCents + $noteCents;
            $remainingCents = (int) round((float) $bill->total * 100) - $settledCents - $newCreditCents;
            $bill->update([
                'status' => $remainingCents <= 0
                    ? 'settled'
                    : ($settledCents > 0 ? 'partially_paid' : 'approved'),
            ]);

            return $note->refresh()
                ->load(['bill:id,bill_number,total', 'counterAccount:id,code,name', 'creator:id,name', 'approver:id,name'])
                ->setRelation('postingEvent', $postingEvent);
        });
    }
}
