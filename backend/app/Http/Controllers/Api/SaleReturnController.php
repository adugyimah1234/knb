<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Refund;
use App\Models\Sale;
use App\Services\CashierShiftService;
use App\Services\PaymentRefundService;
use App\Services\SaleReturnService;
use App\Services\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SaleReturnController extends Controller
{
    public function store(Request $request, Sale $sale, SaleReturnService $returnService): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'refund_method' => ['required', Rule::in(['cash', 'mobile_money', 'card'])],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.sale_item_id' => ['required', 'integer', 'distinct', 'exists:sale_items,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'items.*.restock' => ['required', 'boolean'],
        ]);

        $saleReturn = $returnService->create($sale, $data, $request->user());

        return response()->json(['data' => $saleReturn], 201);
    }

    public function completeRefund(
        Request $request,
        Refund $refund,
        SaleReturnService $returnService,
        CashierShiftService $cashierShiftService,
        PaymentRefundService $paymentRefundService,
        LoyaltyService $loyaltyService,
    ): JsonResponse
    {
        $data = $request->validate([
            'reference' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        $completed = $returnService->completeRefund(
            $refund,
            $data,
            $request->user(),
            $cashierShiftService,
            $paymentRefundService,
            $loyaltyService,
        );

        return response()->json(['data' => $completed]);
    }
}
