<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TaxRate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TaxRateController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => TaxRate::query()->orderBy('name')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:32', 'alpha_dash', 'unique:tax_rates,code'],
            'rate' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,3'],
            'is_compound' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => TaxRate::create($data)], 201);
    }

    public function update(Request $request, TaxRate $taxRate): JsonResponse
    {
        $taxRate->update($request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'code' => ['sometimes', 'required', 'string', 'max:32', 'alpha_dash', Rule::unique('tax_rates', 'code')->ignore($taxRate->id)],
            'rate' => ['sometimes', 'required', 'numeric', 'min:0', 'max:100', 'decimal:0,3'],
            'is_compound' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ]));

        return response()->json(['data' => $taxRate->refresh()]);
    }
}
