<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyProgramSetting;
use App\Services\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LoyaltyController extends Controller
{
    public function settings(): JsonResponse
    {
        return response()->json(['data' => LoyaltyProgramSetting::query()->findOrFail(1)]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'is_enabled' => ['sometimes', 'boolean'],
            'points_per_base_currency' => ['sometimes', 'numeric', 'gte:0', 'max:1000000', 'decimal:0,3'],
            'redemption_points_per_base_currency' => ['sometimes', 'numeric', 'gte:0', 'max:1000000', 'decimal:0,3'],
        ]);
        if ($data === []) {
            return response()->json(['message' => 'Provide a loyalty setting to update.'], 422);
        }

        $settings = LoyaltyProgramSetting::query()->findOrFail(1);
        $settings->update($data);

        return response()->json(['data' => $settings->refresh()]);
    }

    public function customerAccount(Request $request, Customer $customer): JsonResponse
    {
        $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $account = LoyaltyAccount::query()
            ->where('customer_id', $customer->id)
            ->with('customer:id,name,phone')
            ->first();

        return response()->json([
            'data' => [
                'account' => $account,
                'transactions' => $account
                    ? $account->transactions()->with('sale:id,sale_number')->latest()->paginate(min($request->integer('per_page', 25), 100))
                    : [],
            ],
        ]);
    }

    public function posSummary(Customer $customer): JsonResponse
    {
        $settings = LoyaltyProgramSetting::query()->findOrFail(1);
        $account = LoyaltyAccount::query()
            ->where('customer_id', $customer->id)
            ->first();

        return response()->json([
            'data' => [
                'is_enabled' => $settings->is_enabled,
                'redemption_points_per_base_currency' => $settings->redemption_points_per_base_currency,
                'points_balance' => $account?->points_balance ?? '0.000',
            ],
        ]);
    }

    public function adjust(Request $request, Customer $customer, LoyaltyService $loyaltyService): JsonResponse
    {
        $data = $request->validate([
            'points' => ['required', 'numeric', 'not_in:0', 'between:-999999999.999,999999999.999', 'decimal:0,3'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $transaction = $loyaltyService->adjust($customer, (float) $data['points'], $data['reason']);

        return response()->json(['data' => $transaction->load('account')], 201);
    }
}
