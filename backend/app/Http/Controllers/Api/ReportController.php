<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturnItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function sales(Request $request): JsonResponse
    {
        $dates = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $from = $dates['from'] ?? today()->toDateString();
        $to = $dates['to'] ?? today()->toDateString();
        $sales = Sale::query()
            ->whereIn('status', ['paid', 'partially_refunded'])
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to);

        $rows = (clone $sales)->with('cashier:id,name')->get();
        $saleIds = $rows->modelKeys();
        $refundTotals = Refund::query()
            ->whereIn('sale_id', $saleIds)
            ->where('status', 'completed')
            ->selectRaw('sale_id, SUM(amount) as total')
            ->groupBy('sale_id')
            ->pluck('total', 'sale_id');
        $returnedTaxTotals = Sale::query()
            ->whereIn('id', $saleIds)
            ->withSum(['returns as returned_tax_total' => fn ($query) => $query->where('status', 'completed')], 'tax_total')
            ->get()
            ->pluck('returned_tax_total', 'id');
        $returnedItems = SaleReturnItem::query()
            ->whereHas('saleReturn', fn ($query) => $query
                ->whereIn('sale_id', $saleIds)
                ->where('status', 'completed'))
            ->get()
            ->groupBy('sale_item_id');
        $items = SaleItem::query()
            ->with([
                'product:id,name',
                'product.media' => fn ($query) => $query
                    ->where('media_type', 'image')
                    ->orderBy('sort_order')
                    ->orderBy('id'),
            ])
            ->whereHas('sale', fn ($query) => $query
                ->whereIn('status', ['paid', 'partially_refunded'])
                ->whereDate('created_at', '>=', $from)
                ->whereDate('created_at', '<=', $to))
            ->get()
            ->groupBy('product_id')
            ->map(function ($productItems, $productId) use ($returnedItems) {
                $returned = $productItems->flatMap(fn (SaleItem $item) => $returnedItems->get($item->id, collect()));

                return [
                    'product_id' => $productId,
                    'product_name' => $productItems->first()->product_name,
                    'image' => $productItems->first()->product?->media->first()
                        ? [
                            'url' => $productItems->first()->product->media->first()->url,
                            'alt_text' => $productItems->first()->product->media->first()->alt_text ?: $productItems->first()->product->name,
                        ]
                        : null,
                    'quantity_sold' => round((float) $productItems->sum('quantity') - (float) $returned->sum('quantity'), 3),
                    'revenue' => round((float) $productItems->sum('line_total') - (float) $returned->sum('line_total'), 2),
                ];
            })
            ->filter(fn (array $product) => $product['quantity_sold'] > 0)
            ->sortByDesc('revenue')
            ->take(10)
            ->values();
        $netSalesTotals = $rows->mapWithKeys(fn (Sale $sale) => [
            $sale->id => max(0, (float) $sale->total - (float) $refundTotals->get($sale->id, 0)),
        ]);

        return response()->json([
            'data' => [
                'from' => $from,
                'to' => $to,
                'sales_total' => round((float) $netSalesTotals->sum(), 2),
                'tax_total' => round((float) $rows->sum(fn (Sale $sale) => max(
                    0,
                    (float) $sale->tax_total - (float) $returnedTaxTotals->get($sale->id, 0),
                )), 2),
                'transactions' => $rows->count(),
                'average_basket' => $rows->isEmpty() ? 0 : round((float) $netSalesTotals->avg(), 2),
                'by_cashier' => $rows->groupBy('cashier_id')->map(fn ($cashierSales) => [
                    'cashier' => $cashierSales->first()->cashier?->name ?? 'Website',
                    'transactions' => $cashierSales->count(),
                    'sales_total' => round((float) $cashierSales->sum(fn (Sale $sale) => $netSalesTotals->get($sale->id, 0)), 2),
                ])->values(),
                'top_products' => $items,
            ],
        ]);
    }

    public function inventory(): JsonResponse
    {
        return response()->json([
            'data' => [
                'low_stock' => Product::query()
                    ->where('is_active', true)
                    ->whereColumn('stock', '<=', 'reorder_level')
                    ->orderBy('stock')
                    ->with(['media' => fn ($query) => $query
                        ->where('media_type', 'image')
                        ->orderBy('sort_order')
                        ->orderBy('id')])
                    ->get(['id', 'name', 'sku', 'stock', 'reorder_level', 'unit']),
                'expiring_soon' => Product::query()
                    ->where('is_active', true)
                    ->whereNotNull('expiry_date')
                    ->whereBetween('expiry_date', [today(), today()->addDays(30)])
                    ->orderBy('expiry_date')
                    ->with(['media' => fn ($query) => $query
                        ->where('media_type', 'image')
                        ->orderBy('sort_order')
                        ->orderBy('id')])
                    ->get(['id', 'name', 'sku', 'stock', 'unit', 'expiry_date']),
            ],
        ]);
    }
}
