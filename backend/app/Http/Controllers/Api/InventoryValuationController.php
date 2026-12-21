<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\InventoryValuationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InventoryValuationController extends Controller
{
    public function __invoke(Request $request, InventoryValuationService $service): JsonResponse
    {
        $data = $request->validate([
            'ledger_account_ids' => ['sometimes', 'array', 'min:1', 'max:50'],
            'ledger_account_ids.*' => ['required', 'integer', 'distinct', 'exists:ledger_accounts,id'],
        ]);

        return response()->json(['data' => $service->report($data['ledger_account_ids'] ?? null)]);
    }

    public function settings(InventoryValuationService $service): JsonResponse
    {
        return response()->json(['data' => $service->settings()]);
    }

    public function updateSettings(Request $request, InventoryValuationService $service): JsonResponse
    {
        $data = $request->validate([
            'ledger_account_ids' => ['required', 'array', 'min:1', 'max:50'],
            'ledger_account_ids.*' => ['required', 'integer', 'distinct', 'exists:ledger_accounts,id'],
        ]);

        return response()->json([
            'data' => $service->configure($data['ledger_account_ids'], $request->user()),
        ]);
    }

    public function reconciliations(InventoryValuationService $service): JsonResponse
    {
        return response()->json(['data' => $service->recentReconciliations()]);
    }
}
