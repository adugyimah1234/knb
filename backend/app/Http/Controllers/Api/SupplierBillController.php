<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SupplierBill;
use App\Services\AccountingPostingService;
use App\Services\SupplierBillService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SupplierBillController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['draft', 'approved', 'partially_paid', 'paid', 'settled'])],
            'supplier_id' => ['sometimes', 'integer', 'exists:suppliers,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $bills = SupplierBill::query()
            ->with(['supplier:id,name', 'purchaseOrder:id,order_number', 'creator:id,name', 'approver:id,name', 'settlements', 'debitNotes'])
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->when(isset($data['supplier_id']), fn ($query) => $query->where('supplier_id', $data['supplier_id']))
            ->latest('bill_date')
            ->latest('id')
            ->paginate(min($request->integer('per_page', 25), 100));
        $bills->getCollection()->transform(fn (SupplierBill $bill) => $this->presentBill($bill));

        return response()->json(['data' => $bills]);
    }

    public function store(Request $request, SupplierBillService $billService): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'purchase_order_id' => ['required', 'integer', 'exists:purchase_orders,id'],
            'supplier_invoice_number' => [
                'required',
                'string',
                'max:128',
                Rule::unique('supplier_bills', 'supplier_invoice_number')
                    ->where('supplier_id', $request->input('supplier_id')),
            ],
            'bill_date' => ['required', 'date'],
            'due_date' => ['required', 'date', 'after_or_equal:bill_date'],
            'tax_total' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.purchase_receipt_item_id' => ['required', 'integer', 'distinct', 'exists:purchase_receipt_items,id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
        ]);

        return response()->json(['data' => $billService->createDraft($data, $request->user())], 201);
    }

    public function show(SupplierBill $supplierBill): JsonResponse
    {
        return response()->json([
            'data' => $this->presentBill($supplierBill->load([
                'supplier:id,name',
                'purchaseOrder:id,order_number',
                'creator:id,name',
                'approver:id,name',
                'lines.receiptItem.product:id,name,sku',
                'lines.receiptItem.variant:id,sku',
                'lines.receiptItem.receipt:id,receipt_number,purchase_order_id,received_at',
                'settlements.ledgerAccount:id,code,name',
                'settlements.creator:id,name',
                'settlements',
                'debitNotes.counterAccount:id,code,name',
                'debitNotes.creator:id,name',
                'debitNotes.approver:id,name',
            ])),
        ]);
    }

    public function debitNotes(Request $request, SupplierBill $supplierBill): JsonResponse
    {
        $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return response()->json([
            'data' => $supplierBill->debitNotes()
                ->with(['counterAccount:id,code,name', 'creator:id,name', 'approver:id,name'])
                ->latest('issued_on')
                ->paginate(min($request->integer('per_page', 25), 100)),
        ]);
    }

    public function storeDebitNote(
        Request $request,
        SupplierBill $supplierBill,
        SupplierBillService $billService,
    ): JsonResponse {
        $data = $request->validate([
            'supplier_reference' => [
                'required',
                'string',
                'max:128',
                Rule::unique('supplier_debit_notes', 'supplier_reference')
                    ->where('supplier_bill_id', $supplierBill->id),
            ],
            'counter_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
            'issued_on' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        return response()->json([
            'data' => $billService->createDebitNote($supplierBill, $data, $request->user()),
        ], 201);
    }

    public function approveDebitNote(
        Request $request,
        SupplierBill $supplierBill,
        \App\Models\SupplierDebitNote $supplierDebitNote,
        SupplierBillService $billService,
        AccountingPostingService $postingService,
    ): JsonResponse {
        $note = $billService->approveDebitNote($supplierBill, $supplierDebitNote, $request->user(), $postingService);

        return response()->json(['data' => $note]);
    }

    public function approve(
        Request $request,
        SupplierBill $supplierBill,
        SupplierBillService $billService,
        AccountingPostingService $postingService,
    ): JsonResponse {
        $bill = $billService->approve($supplierBill, $request->user(), $postingService);

        return response()->json([
            'data' => $this->presentBill($bill, includePostingEvent: true),
        ]);
    }

    public function settle(
        Request $request,
        SupplierBill $supplierBill,
        SupplierBillService $billService,
        AccountingPostingService $postingService,
    ): JsonResponse {
        $data = $request->validate([
            'settled_on' => ['required', 'date'],
            'method' => ['required', Rule::in(['bank_transfer', 'cash', 'mobile_money', 'card', 'other'])],
            'reference' => ['nullable', 'string', 'max:128', 'unique:supplier_bill_settlements,reference'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'ledger_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
        ]);
        $settlement = $billService->settle($supplierBill, $data, $request->user(), $postingService);

        return response()->json([
            'data' => $settlement,
            'meta' => ['posting_event' => $settlement->postingEvent],
        ], 201);
    }

    public function settlements(Request $request, SupplierBill $supplierBill): JsonResponse
    {
        $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return response()->json([
            'data' => $supplierBill->settlements()
                ->with(['ledgerAccount:id,code,name', 'creator:id,name'])
                ->latest('settled_on')
                ->paginate(min($request->integer('per_page', 25), 100)),
        ]);
    }

    public function aging(): JsonResponse
    {
        $today = today()->startOfDay();
        $bills = SupplierBill::query()
            ->with(['supplier:id,name', 'settlements', 'debitNotes'])
            ->whereIn('status', ['approved', 'partially_paid'])
            ->orderBy('supplier_id')
            ->orderBy('due_date')
            ->get()
            ->map(function (SupplierBill $bill) use ($today) {
                $outstandingCents = (int) round((float) $bill->total * 100)
                    - (int) round((float) $bill->settlements->where('status', 'completed')->sum('amount') * 100)
                    - (int) round((float) $bill->debitNotes->where('status', 'approved')->sum('amount') * 100);
                $paidCents = (int) round((float) $bill->settlements->where('status', 'completed')->sum('amount') * 100);
                $creditedCents = (int) round((float) $bill->debitNotes->where('status', 'approved')->sum('amount') * 100);
                $daysPastDue = max(0, $bill->due_date->startOfDay()->diffInDays($today, false));
                $bucket = match (true) {
                    $daysPastDue === 0 => 'current',
                    $daysPastDue <= 30 => 'days_1_30',
                    $daysPastDue <= 60 => 'days_31_60',
                    $daysPastDue <= 90 => 'days_61_90',
                    default => 'days_over_90',
                };

                return [
                    'supplier_bill_id' => $bill->id,
                    'bill_number' => $bill->bill_number,
                    'supplier_invoice_number' => $bill->supplier_invoice_number,
                    'supplier_id' => $bill->supplier_id,
                    'supplier_name' => $bill->supplier->name,
                    'bill_date' => $bill->bill_date->toDateString(),
                    'due_date' => $bill->due_date->toDateString(),
                    'currency_code' => $bill->currency_code,
                    'total' => $bill->total,
                    'paid' => number_format($paidCents / 100, 2, '.', ''),
                    'credited' => number_format($creditedCents / 100, 2, '.', ''),
                    'outstanding' => number_format($outstandingCents / 100, 2, '.', ''),
                    'days_past_due' => $daysPastDue,
                    'bucket' => $bucket,
                ];
            })
            ->filter(fn (array $bill) => (float) $bill['outstanding'] > 0)
            ->values();
        $totals = $bills->groupBy('currency_code')->map(function ($currencyBills, $currency) {
            $buckets = [
                'current' => 0,
                'days_1_30' => 0,
                'days_31_60' => 0,
                'days_61_90' => 0,
                'days_over_90' => 0,
            ];
            foreach ($currencyBills as $bill) {
                $buckets[$bill['bucket']] += (int) round((float) $bill['outstanding'] * 100);
            }

            return [
                'currency_code' => $currency,
                'current' => number_format($buckets['current'] / 100, 2, '.', ''),
                'days_1_30' => number_format($buckets['days_1_30'] / 100, 2, '.', ''),
                'days_31_60' => number_format($buckets['days_31_60'] / 100, 2, '.', ''),
                'days_61_90' => number_format($buckets['days_61_90'] / 100, 2, '.', ''),
                'days_over_90' => number_format($buckets['days_over_90'] / 100, 2, '.', ''),
                'total' => number_format(array_sum($buckets) / 100, 2, '.', ''),
            ];
        })->values();

        return response()->json(['data' => ['bills' => $bills, 'totals' => $totals, 'as_of' => $today->toDateString()]]);
    }

    private function presentBill(SupplierBill $bill, bool $includePostingEvent = false): array
    {
        $settledCents = (int) round((float) $bill->settlements->where('status', 'completed')->sum('amount') * 100);
        $creditedCents = (int) round((float) $bill->debitNotes->where('status', 'approved')->sum('amount') * 100);
        $data = [
            ...$bill->toArray(),
            'amount_paid' => number_format($settledCents / 100, 2, '.', ''),
            'amount_credited' => number_format($creditedCents / 100, 2, '.', ''),
            'amount_due' => number_format(((int) round((float) $bill->total * 100) - $settledCents - $creditedCents) / 100, 2, '.', ''),
        ];
        if ($includePostingEvent) {
            $data['posting_event'] = $bill->postingEvent;
        }

        return $data;
    }
}
