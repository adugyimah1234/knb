<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CurrencyController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Currency::query()->orderByDesc('is_base')->orderBy('code')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'size:3', 'alpha', 'uppercase', 'unique:currencies,code'],
            'name' => ['required', 'string', 'max:100'],
            'symbol' => ['required', 'string', 'max:16'],
            'decimal_places' => ['sometimes', 'integer', Rule::in([2])],
        ]);

        $currency = Currency::create([
            ...$data,
            'code' => strtoupper($data['code']),
            'decimal_places' => $data['decimal_places'] ?? 2,
            'exchange_rate' => 1,
            'is_base' => false,
            'is_active' => true,
        ]);

        return response()->json(['data' => $currency], 201);
    }

    public function update(Request $request, Currency $currency): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'symbol' => ['sometimes', 'required', 'string', 'max:16'],
            'decimal_places' => ['sometimes', 'integer', Rule::in([2])],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (($data['is_active'] ?? true) === false && $currency->is_base) {
            throw ValidationException::withMessages([
                'is_active' => ['The base currency cannot be deactivated.'],
            ]);
        }

        $currency->update($data);

        return response()->json(['data' => $currency->refresh()]);
    }

    public function rates(Currency $currency): JsonResponse
    {
        return response()->json([
            'data' => $currency->exchangeRates()->with('creator:id,name')->latest('effective_at')->paginate(50),
        ]);
    }

    public function storeRate(Request $request, Currency $currency): JsonResponse
    {
        if ($currency->is_base) {
            throw ValidationException::withMessages([
                'currency' => ['The base currency always has an exchange rate of 1.'],
            ]);
        }

        $data = $request->validate([
            'rate_to_base' => ['required', 'numeric', 'gt:0', 'decimal:0,8'],
            'effective_at' => ['required', 'date'],
        ]);
        $effectiveAt = \Illuminate\Support\Carbon::parse($data['effective_at']);
        if ($effectiveAt->greaterThan(now())) {
            throw ValidationException::withMessages([
                'effective_at' => ['Exchange rates cannot be future-dated.'],
            ]);
        }

        $rate = DB::transaction(function () use ($currency, $data, $effectiveAt, $request) {
            $lockedCurrency = Currency::query()->lockForUpdate()->findOrFail($currency->id);
            if (ExchangeRate::query()
                ->where('currency_code', $lockedCurrency->code)
                ->where('effective_at', $effectiveAt)
                ->exists()) {
                throw ValidationException::withMessages([
                    'effective_at' => ['An exchange rate already exists for this effective time.'],
                ]);
            }

            $rate = ExchangeRate::create([
                'currency_code' => $lockedCurrency->code,
                'rate_to_base' => $data['rate_to_base'],
                'effective_at' => $effectiveAt,
                'source' => 'manual',
                'created_by' => $request->user()->id,
            ]);
            $lockedCurrency->update(['exchange_rate' => $data['rate_to_base']]);

            return $rate;
        });

        return response()->json(['data' => $rate], 201);
    }

    public function setBase(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'size:3', 'alpha', 'uppercase', Rule::exists('currencies', 'code')->where('is_active', true)],
        ]);

        $currency = DB::transaction(function () use ($data) {
            $hasFinancialActivity = Sale::query()->exists()
                || PurchaseOrder::query()->exists()
                || JournalEntry::query()->exists()
                || collect([
                    'purchase_receipts',
                    'sale_returns',
                    'refunds',
                    'expenses',
                    'payment_transactions',
                    'account_budgets',
                    'accounting_posting_events',
                ])->contains(fn (string $table) => DB::table($table)->exists());

            if ($hasFinancialActivity) {
                throw ValidationException::withMessages([
                    'code' => ['The base currency cannot change after sales, purchase orders, or journal entries exist.'],
                ]);
            }

            ExchangeRate::query()->delete();
            Currency::query()->update(['is_base' => false, 'exchange_rate' => 1]);
            $currency = Currency::query()->where('code', strtoupper($data['code']))->lockForUpdate()->firstOrFail();
            $currency->update(['is_base' => true]);

            return $currency;
        });

        return response()->json(['data' => $currency]);
    }
}
