<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\ExchangeRate;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class CurrencyService
{
    public function baseCurrency(): Currency
    {
        $currency = Currency::query()->where('is_base', true)->first();
        if (! $currency) {
            throw new \LogicException('A base currency has not been configured.');
        }

        return $currency;
    }

    public function rateToBase(string $currencyCode, ?Carbon $at = null): float
    {
        $currency = Currency::query()
            ->where('code', strtoupper($currencyCode))
            ->where('is_active', true)
            ->first();

        if (! $currency) {
            throw ValidationException::withMessages([
                'currency' => ['Choose an active currency.'],
            ]);
        }

        if ($currency->is_base) {
            return 1.0;
        }

        $rate = ExchangeRate::query()
            ->where('currency_code', $currency->code)
            ->where('effective_at', '<=', $at ?? now())
            ->latest('effective_at')
            ->first();

        if (! $rate) {
            throw ValidationException::withMessages([
                'currency' => ["No effective exchange rate is configured for {$currency->code}."],
            ]);
        }

        return (float) $rate->rate_to_base;
    }
}
