<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SaleItem;
use App\Models\SaleReturnItem;
use App\Services\CurrencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaxReturnReportController extends Controller
{
    public function __invoke(Request $request, CurrencyService $currencyService): JsonResponse
    {
        $data = $request->validate([
            'period_start' => ['required', 'date_format:Y-m-d'],
            'period_end' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_start', 'before_or_equal:today'],
        ]);
        $rows = [];

        $saleItems = SaleItem::query()
            ->with('sale:id,status,exchange_rate')
            ->whereHas('sale', fn ($query) => $query
                ->whereIn('status', ['paid', 'partially_refunded', 'refunded'])
                ->whereDate('created_at', '>=', $data['period_start'])
                ->whereDate('created_at', '<=', $data['period_end']))
            ->get();

        foreach ($saleItems as $item) {
            $breakdown = $item->tax_breakdown ?? [];
            if ($breakdown === [] && (float) $item->tax_total > 0) {
                $this->addTaxAmounts(
                    $rows,
                    'UNALLOCATED',
                    'Unallocated tax',
                    null,
                    0,
                    $this->cents($item->tax_total),
                    (float) $item->sale->exchange_rate,
                    false,
                );
                continue;
            }

            foreach ($breakdown as $tax) {
                $taxCents = $this->cents($tax['amount'] ?? 0);
                $rate = isset($tax['rate']) ? (float) $tax['rate'] : null;
                $taxableCents = isset($tax['taxable_base'])
                    ? $this->cents($tax['taxable_base'])
                    : ($rate && $rate > 0 ? (int) round($taxCents * 100 / $rate) : 0);
                $this->addTaxAmounts(
                    $rows,
                    (string) ($tax['code'] ?? 'UNALLOCATED'),
                    (string) ($tax['name'] ?? 'Unallocated tax'),
                    $rate,
                    $taxableCents,
                    $taxCents,
                    (float) $item->sale->exchange_rate,
                    false,
                );
            }
        }

        $returnItems = SaleReturnItem::query()
            ->with(['saleReturn.sale:id,exchange_rate', 'saleItem'])
            ->whereHas('saleReturn', fn ($query) => $query
                ->where('status', 'completed')
                ->whereNotNull('completed_at')
                ->whereDate('completed_at', '>=', $data['period_start'])
                ->whereDate('completed_at', '<=', $data['period_end']))
            ->get();

        foreach ($returnItems as $item) {
            $saleItem = $item->saleItem;
            $originalTaxCents = $this->cents($saleItem?->tax_total);
            $returnTaxCents = $this->cents($item->tax_total);
            $breakdown = $saleItem?->tax_breakdown ?? [];
            if ($breakdown === [] && $returnTaxCents > 0) {
                $this->addTaxAmounts(
                    $rows,
                    'UNALLOCATED',
                    'Unallocated tax',
                    null,
                    0,
                    $returnTaxCents,
                    (float) $item->saleReturn->sale->exchange_rate,
                    true,
                );
                continue;
            }
            if ($originalTaxCents <= 0 || $returnTaxCents <= 0) {
                continue;
            }

            $remainingTaxCents = $returnTaxCents;
            foreach (array_values($breakdown) as $index => $tax) {
                $originalComponentTax = $this->cents($tax['amount'] ?? 0);
                $componentReturnTax = $index === count($breakdown) - 1
                    ? $remainingTaxCents
                    : (int) round($returnTaxCents * $originalComponentTax / $originalTaxCents);
                $componentReturnTax = min($remainingTaxCents, max(0, $componentReturnTax));
                $remainingTaxCents -= $componentReturnTax;
                $originalTaxable = isset($tax['taxable_base'])
                    ? $this->cents($tax['taxable_base'])
                    : ((float) ($tax['rate'] ?? 0) > 0
                        ? (int) round($originalComponentTax * 100 / (float) $tax['rate'])
                        : 0);
                $componentReturnTaxable = $originalComponentTax > 0
                    ? (int) round($originalTaxable * $componentReturnTax / $originalComponentTax)
                    : 0;

                $this->addTaxAmounts(
                    $rows,
                    (string) ($tax['code'] ?? 'UNALLOCATED'),
                    (string) ($tax['name'] ?? 'Unallocated tax'),
                    isset($tax['rate']) ? (float) $tax['rate'] : null,
                    $componentReturnTaxable,
                    $componentReturnTax,
                    (float) $item->saleReturn->sale->exchange_rate,
                    true,
                );
            }
        }

        ksort($rows);
        $result = collect($rows)->map(function (array $row) {
            $row['rates'] = array_values(array_unique($row['rates']));
            sort($row['rates']);
            $row['taxable_base'] = $this->amount($row['sales_taxable_base'] - $row['returns_taxable_base']);
            $row['output_tax'] = $this->amount($row['sales_tax'] - $row['returns_tax']);
            $row['tax_due'] = $row['output_tax'];
            $row['sales_taxable_base'] = $this->amount($row['sales_taxable_base']);
            $row['returns_taxable_base'] = $this->amount($row['returns_taxable_base']);
            $row['sales_tax'] = $this->amount($row['sales_tax']);
            $row['returns_tax'] = $this->amount($row['returns_tax']);

            return $row;
        })->values();

        return response()->json([
            'data' => [
                'period_start' => $data['period_start'],
                'period_end' => $data['period_end'],
                'currency' => $currencyService->baseCurrency()->code,
                'sales_taxable_base' => $this->amount($result->sum(fn ($row) => (int) round((float) $row['sales_taxable_base'] * 100))),
                'returns_taxable_base' => $this->amount($result->sum(fn ($row) => (int) round((float) $row['returns_taxable_base'] * 100))),
                'net_taxable_base' => $this->amount($result->sum(fn ($row) => (int) round((float) $row['taxable_base'] * 100))),
                'sales_tax' => $this->amount($result->sum(fn ($row) => (int) round((float) $row['sales_tax'] * 100))),
                'returns_tax' => $this->amount($result->sum(fn ($row) => (int) round((float) $row['returns_tax'] * 100))),
                'net_tax_due' => $this->amount($result->sum(fn ($row) => (int) round((float) $row['tax_due'] * 100))),
                'rates' => $result,
                'gra_submission' => 'not_submitted',
                'note' => 'This report summarizes stored sales tax snapshots and completed returns; it does not submit a tax return to GRA.',
            ],
        ]);
    }

    private function addTaxAmounts(
        array &$rows,
        string $code,
        string $name,
        ?float $rate,
        int $taxableCents,
        int $taxCents,
        float $exchangeRate,
        bool $isReturn,
    ): void {
        $key = strtoupper($code);
        $rows[$key] ??= [
            'code' => $key,
            'name' => $name,
            'rates' => [],
            'sales_taxable_base' => 0,
            'returns_taxable_base' => 0,
            'sales_tax' => 0,
            'returns_tax' => 0,
        ];
        if ($rate !== null) {
            $rows[$key]['rates'][] = number_format($rate, 3, '.', '');
        }

        $baseTaxableCents = (int) round($taxableCents * $exchangeRate);
        $baseTaxCents = (int) round($taxCents * $exchangeRate);
        if ($isReturn) {
            $rows[$key]['returns_taxable_base'] += $baseTaxableCents;
            $rows[$key]['returns_tax'] += $baseTaxCents;
        } else {
            $rows[$key]['sales_taxable_base'] += $baseTaxableCents;
            $rows[$key]['sales_tax'] += $baseTaxCents;
        }
    }

    private function cents(string|int|float|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private function amount(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
