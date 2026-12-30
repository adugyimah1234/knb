<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Services\CurrencyService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()?->role !== 'rider', 403, 'Delivery riders use the deliveries workspace.');

        $baseCurrencyCode = app(CurrencyService::class)->baseCurrency()->code;
        $today = today();
        $startOfWeek = $today->copy()->startOfWeek();
        $endOfWeek = $today->copy()->endOfWeek();
        $previousWeekStart = $startOfWeek->copy()->subWeek();
        $previousWeekEnd = $endOfWeek->copy()->subWeek();

        $todaySales = Sale::query()
            ->where('status', 'paid')
            ->whereDate('created_at', $today)
            ->get(['base_total', 'customer_id']);
        $yesterdaySales = Sale::query()
            ->where('status', 'paid')
            ->whereDate('created_at', $today->copy()->subDay())
            ->get(['base_total', 'customer_id']);

        $weeklySales = Sale::query()
            ->where('status', 'paid')
            ->whereBetween('created_at', [$startOfWeek, $endOfWeek])
            ->get(['base_total', 'created_at'])
            ->groupBy(fn (Sale $sale) => $sale->created_at->format('D'));
        $currentWeekTotal = (float) $weeklySales->flatten(1)->sum('base_total');
        $previousWeekTotal = (float) Sale::query()
            ->where('status', 'paid')
            ->whereBetween('created_at', [$previousWeekStart, $previousWeekEnd])
            ->sum('base_total');
        $todayTotal = (float) $todaySales->sum('base_total');
        $yesterdayTotal = (float) $yesterdaySales->sum('base_total');
        $todayAverage = $todaySales->isEmpty() ? 0 : $todayTotal / $todaySales->count();
        $yesterdayAverage = $yesterdaySales->isEmpty() ? 0 : $yesterdayTotal / $yesterdaySales->count();
        $recentSales = Sale::query()
            ->with(['cashier:id,name'])
            ->latest()
            ->limit(5)
            ->get()
            ->map(fn (Sale $sale) => [
                'id' => $sale->id,
                'saleNumber' => $sale->sale_number,
                'customer' => $sale->customer_name ?? 'Walk-in customer',
                'cashier' => $sale->cashier?->name ?? 'Website',
                'paymentMethod' => $sale->payment_method,
                'amount' => (float) $sale->total,
                'currency' => $sale->currency,
                'status' => $sale->status,
                'createdAt' => $sale->created_at->toIso8601String(),
            ]);
        $topProducts = SaleItem::query()
            ->with([
                'product:id,name,category',
                'product.media' => fn ($query) => $query
                    ->where('media_type', 'image')
                    ->orderBy('sort_order')
                    ->orderBy('id'),
                'sale:id,exchange_rate',
            ])
            ->whereHas('sale', fn ($query) => $query
                ->where('status', 'paid')
                ->whereBetween('created_at', [$startOfWeek, $endOfWeek]))
            ->get()
            ->groupBy('product_id')
            ->map(fn ($items) => [
                'id' => $items->first()->product_id,
                'name' => $items->first()->product_name,
                'category' => $items->first()->product?->category ?? 'Other',
                'image' => $items->first()->product?->media->first()
                    ? [
                        'url' => $items->first()->product->media->first()->url,
                        'alt_text' => $items->first()->product->media->first()->alt_text ?: $items->first()->product->name,
                    ]
                    : null,
                'quantitySold' => round((float) $items->sum('quantity'), 3),
                'revenue' => round((float) $items->sum(
                    fn (SaleItem $item) => (float) $item->line_total * (float) ($item->sale?->exchange_rate ?? 1),
                ), 2),
            ])
            ->sortByDesc('revenue')
            ->take(4)
            ->values();
        $stockAlerts = Product::query()
            ->where('is_active', true)
            ->whereColumn('stock', '<=', 'reorder_level')
            ->orderBy('stock')
            ->limit(3)
            ->with(['media' => fn ($query) => $query
                ->where('media_type', 'image')
                ->orderBy('sort_order')
                ->orderBy('id')])
            ->get(['id', 'name', 'category', 'unit', 'stock', 'reorder_level', 'expiry_date'])
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'image' => $product->media->first()
                    ? [
                        'url' => $product->media->first()->url,
                        'alt_text' => $product->media->first()->alt_text ?: $product->name,
                    ]
                    : null,
                'category' => $product->category,
                'unit' => $product->unit,
                'stock' => (float) $product->stock,
                'reorderLevel' => (float) $product->reorder_level,
                'expiryDate' => $product->expiry_date?->toDateString(),
            ]);
        $expiringSoon = Product::query()
            ->where('is_active', true)
            ->whereNotNull('expiry_date')
            ->whereBetween('expiry_date', [$today, $today->copy()->addDays(7)])
            ->orderBy('expiry_date')
            ->limit(3)
            ->with(['media' => fn ($query) => $query
                ->where('media_type', 'image')
                ->orderBy('sort_order')
                ->orderBy('id')])
            ->get(['id', 'name', 'category', 'unit', 'stock', 'reorder_level', 'expiry_date']);

        return response()->json([
            'data' => [
                'baseCurrency' => $baseCurrencyCode,
                'salesToday' => round($todayTotal, 2),
                'transactionsToday' => $todaySales->count(),
                'averageBasket' => round($todayAverage, 2),
                'customersToday' => $this->customersServed($todaySales),
                'salesChange' => $this->percentageChange($yesterdayTotal, $todayTotal),
                'transactionsChange' => $this->percentageChange($yesterdaySales->count(), $todaySales->count()),
                'averageBasketChange' => $this->percentageChange($yesterdayAverage, $todayAverage),
                'customersChange' => $this->percentageChange(
                    $this->customersServed($yesterdaySales),
                    $this->customersServed($todaySales),
                ),
                'weeklySalesTotal' => round($currentWeekTotal, 2),
                'previousWeekSalesTotal' => round($previousWeekTotal, 2),
                'weeklySalesChange' => $this->percentageChange($previousWeekTotal, $currentWeekTotal),
                'recentSales' => $recentSales,
                'topProducts' => $topProducts,
                'stockAlerts' => $stockAlerts,
                'expiringSoon' => $expiringSoon->map(fn (Product $product) => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'image' => $product->media->first()
                        ? [
                            'url' => $product->media->first()->url,
                            'alt_text' => $product->media->first()->alt_text ?: $product->name,
                        ]
                        : null,
                    'category' => $product->category,
                    'unit' => $product->unit,
                    'stock' => (float) $product->stock,
                    'expiryDate' => $product->expiry_date->toDateString(),
                    'daysUntilExpiry' => (int) today()->diffInDays($product->expiry_date, false),
                ]),
                'weeklySales' => collect(range(0, 6))->map(function (int $offset) use ($startOfWeek, $weeklySales) {
                    $day = $startOfWeek->copy()->addDays($offset)->format('D');

                    return [
                        'day' => $day,
                        'total' => round((float) $weeklySales->get($day, collect())->sum('base_total'), 2),
                    ];
                })->all(),
            ],
        ]);
    }

    private function percentageChange(float|int $previous, float|int $current): ?float
    {
        if ((float) $previous === 0.0) {
            return null;
        }

        return round((($current - $previous) / $previous) * 100, 1);
    }

    private function customersServed(Collection $sales): int
    {
        return $sales->pluck('customer_id')->filter()->unique()->count()
            + $sales->whereNull('customer_id')->count();
    }
}
