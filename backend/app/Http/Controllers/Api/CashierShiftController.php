<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashierShift;
use App\Services\CashierShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CashierShiftController extends Controller
{
    public function index(Request $request, CashierShiftService $shiftService): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['open', 'closed'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = CashierShift::query()
            ->with(['cashier:id,name', 'closedBy:id,name'])
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->latest('opened_at');

        if (! $shiftService->canManageAll($request->user())) {
            $query->where('cashier_id', $request->user()->id);
        }

        $shifts = $query->paginate(min($request->integer('per_page', 25), 100));
        $summaries = $shiftService->cashSummariesFor($shifts->getCollection());
        $shifts->getCollection()->transform(function (CashierShift $shift) use ($shiftService, $summaries) {
            return [
                ...$shift->toArray(),
                'cash_summary' => $shiftService->publicCashSummary($summaries[$shift->id]),
            ];
        });

        return response()->json(['data' => $shifts]);
    }

    public function store(Request $request, CashierShiftService $shiftService): JsonResponse
    {
        $data = $request->validate([
            'opening_float' => ['required', 'numeric', 'gte:0', 'max:9999999999.99', 'decimal:0,2'],
            'store_location_id' => ['nullable', 'integer', 'exists:store_locations,id'],
        ]);

        $shift = $shiftService->open($request->user(), $data);

        return response()->json([
            'data' => [
                'shift' => $shift,
                'cash_summary' => $shiftService->publicCashSummary($shiftService->cashSummary($shift)),
            ],
        ], 201);
    }

    public function close(Request $request, CashierShift $cashierShift, CashierShiftService $shiftService): JsonResponse
    {
        $data = $request->validate([
            'counted_cash' => ['required', 'numeric', 'gte:0', 'max:9999999999.99', 'decimal:0,2'],
            'closing_note' => ['nullable', 'string', 'max:2000'],
        ]);

        abort_unless(
            $cashierShift->cashier_id === $request->user()->id || $shiftService->canManageAll($request->user()),
            403,
        );

        return response()->json(['data' => $shiftService->close($cashierShift, $data, $request->user())]);
    }

    public function recordMovement(
        Request $request,
        CashierShift $cashierShift,
        CashierShiftService $shiftService,
    ): JsonResponse {
        $data = $request->validate([
            'type' => ['required', Rule::in(['cash_in', 'cash_out'])],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999.99', 'decimal:0,2'],
            'reference' => ['nullable', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:1000'],
        ]);

        abort_unless(
            $cashierShift->cashier_id === $request->user()->id || $shiftService->canManageAll($request->user()),
            403,
        );

        return response()->json([
            'data' => $shiftService->recordMovement($cashierShift, $data, $request->user()),
        ], 201);
    }
}
