<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FixedAsset;
use App\Models\FixedAssetDepreciationRun;
use App\Services\FixedAssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FixedAssetController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['draft', 'active', 'disposed'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'data' => FixedAsset::query()
                ->with(['assetAccount:id,code,name', 'costCentre:id,code,name', 'creator:id,name', 'approver:id,name'])
                ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
                ->orderBy('asset_number')
                ->paginate(min($request->integer('per_page', 25), 100)),
        ]);
    }

    public function store(Request $request, FixedAssetService $fixedAssetService): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'acquisition_date' => ['required', 'date'],
            'cost' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'residual_value' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'useful_life_months' => ['required', 'integer', 'min:1', 'max:1200'],
            'depreciation_method' => ['required', Rule::in(['straight_line', 'reducing_balance'])],
            'reducing_balance_rate' => [
                Rule::requiredIf($request->input('depreciation_method') === 'reducing_balance'),
                'nullable',
                'numeric',
                'gt:0',
                'lte:1',
                'decimal:0,8',
            ],
            'currency_code' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'fixed_asset_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
            'accumulated_depreciation_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
            'depreciation_expense_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
            'funding_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
            'cost_centre_id' => ['nullable', 'integer', 'exists:cost_centres,id'],
        ]);

        return response()->json(['data' => $fixedAssetService->createDraft($data, $request->user())], 201);
    }

    public function show(FixedAsset $fixedAsset): JsonResponse
    {
        return response()->json([
            'data' => $fixedAsset->load([
                'assetAccount:id,code,name',
                'accumulatedDepreciationAccount:id,code,name',
                'depreciationExpenseAccount:id,code,name',
                'fundingAccount:id,code,name',
                'costCentre:id,code,name',
                'acquisitionJournal:id,entry_number,entry_date,status',
                'disposalJournal:id,entry_number,entry_date,status',
                'creator:id,name',
                'approver:id,name',
                'depreciationItems.run:id,period_end,status,journal_entry_id',
            ]),
        ]);
    }

    public function approve(Request $request, FixedAsset $fixedAsset, FixedAssetService $fixedAssetService): JsonResponse
    {
        return response()->json(['data' => $fixedAssetService->approve($fixedAsset, $request->user())]);
    }

    public function depreciationRuns(Request $request): JsonResponse
    {
        $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return response()->json([
            'data' => FixedAssetDepreciationRun::query()
                ->with(['journalEntry:id,entry_number,entry_date,status', 'creator:id,name'])
                ->withCount('items')
                ->latest('period_end')
                ->paginate(min($request->integer('per_page', 25), 100)),
        ]);
    }

    public function runDepreciation(Request $request, FixedAssetService $fixedAssetService): JsonResponse
    {
        $data = $request->validate(['period_end' => ['required', 'date']]);

        return response()->json([
            'data' => $fixedAssetService->depreciate($data['period_end'], $request->user()),
        ], 201);
    }

    public function dispose(Request $request, FixedAsset $fixedAsset, FixedAssetService $fixedAssetService): JsonResponse
    {
        $data = $request->validate([
            'disposed_on' => ['required', 'date'],
            'proceeds' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'proceeds_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
            'gain_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
            'loss_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
        ]);

        return response()->json(['data' => $fixedAssetService->dispose($fixedAsset, $data, $request->user())]);
    }
}
