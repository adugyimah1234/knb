<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CurrencyRevaluationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CurrencyRevaluationController extends Controller
{
    public function index(CurrencyRevaluationService $service): JsonResponse
    {
        return response()->json(['data' => $service->listing()]);
    }

    public function store(Request $request, CurrencyRevaluationService $service): JsonResponse
    {
        $data = $request->validate([
            'as_of' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'fx_gain_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
            'fx_loss_account_id' => ['required', 'integer', 'different:fx_gain_account_id', 'exists:ledger_accounts,id'],
        ]);

        $run = $service->createDraft(
            $data['as_of'],
            $data['fx_gain_account_id'],
            $data['fx_loss_account_id'],
            $request->user(),
        );

        return response()->json(['data' => $run], 201);
    }
}
