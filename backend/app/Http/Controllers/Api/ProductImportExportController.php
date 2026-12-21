<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ImportJob;
use App\Models\ExportJob;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ProductImportExportController extends Controller
{
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:20480'],
            'mode' => ['sometimes', 'in:create,upsert'],
        ]);
        $mode = $request->input('mode', 'upsert');
        $path = $request->file('file')->store('imports/products', 'private');
        $job = ImportJob::create([
            'created_by' => $request->user()->id,
            'type' => 'products',
            'disk' => 'private',
            'file_path' => $path,
            'status' => 'processing',
        ]);

        $stream = Storage::disk('private')->readStream($path);
        if (! $stream) {
            throw ValidationException::withMessages(['file' => ['The uploaded file could not be opened.']]);
        }
        $header = fgetcsv($stream);
        if (! $header) {
            $job->update(['status' => 'failed', 'errors' => [['row' => 0, 'error' => 'CSV header is missing.']]]);
            throw ValidationException::withMessages(['file' => ['CSV header is missing.']]);
        }
        $header = array_map(fn ($value) => strtolower(trim((string) $value)), $header);
        $required = ['sku', 'name'];
        foreach ($required as $column) {
            if (! in_array($column, $header, true)) {
                $job->update(['status' => 'failed', 'errors' => [['row' => 0, 'error' => "Missing required column: {$column}"]]]);
                throw ValidationException::withMessages(['file' => ["Missing required column: {$column}."]]);
            }
        }

        $total = 0;
        $failed = 0;
        $errors = [];
        $rowNumber = 1;
        while (($row = fgetcsv($stream)) !== false) {
            $rowNumber++;
            if ($row === [null] || $row === []) continue;
            $total++;
            $data = array_combine($header, array_pad($row, count($header), null));
            if (! $data || trim((string) ($data['sku'] ?? '')) === '' || trim((string) ($data['name'] ?? '')) === '') {
                $failed++;
                $errors[] = ['row' => $rowNumber, 'error' => 'SKU and name are required.'];
                continue;
            }
            try {
                DB::transaction(function () use ($data, $mode) {
                    $sku = trim((string) $data['sku']);
                    $attributes = $this->productAttributes($data);
                    $product = Product::query()->where('sku', $sku)->first();
                    if ($product) {
                        if ($mode === 'upsert') $product->update($attributes);
                    } else {
                        Product::create($attributes);
                    }
                });
            } catch (\Throwable $exception) {
                $failed++;
                $errors[] = ['row' => $rowNumber, 'error' => $exception->getMessage()];
            }
        }
        fclose($stream);
        $job->update([
            'status' => $failed === $total && $total > 0 ? 'failed' : 'completed',
            'total_rows' => $total,
            'processed_rows' => $total - $failed,
            'failed_rows' => $failed,
            'errors' => $errors,
        ]);
        return response()->json(['data' => $job->fresh()], 202);
    }

    public function template(): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        return response()->streamDownload(function () {
            $output = fopen('php://output', 'w');
            fputcsv($output, [
                'sku', 'name', 'slug', 'status', 'product_type', 'description',
                'short_description', 'regular_price', 'sale_price', 'cost_price',
                'category', 'brand', 'barcode', 'unit', 'stock', 'manage_stock',
                'stock_status', 'low_stock_amount', 'backorders', 'is_active',
                'tax_status', 'tax_class', 'catalog_visibility', 'featured',
                'virtual', 'downloadable', 'weight', 'length', 'width', 'height',
                'meta_title', 'meta_description',
            ]);
            fclose($output);
        }, 'woocommerce-products-template.csv', ['Content-Type' => 'text/csv']);
    }

    public function export(Request $request): JsonResponse
    {
        $request->validate([
            'format' => ['sometimes', 'in:csv'],
            'status' => ['sometimes', 'string', 'max:24'],
            'category' => ['sometimes', 'string', 'max:255'],
        ]);
        $job = ExportJob::create([
            'created_by' => $request->user()->id,
            'type' => 'products',
            'format' => 'csv',
            'filters' => $request->only(['status', 'category']),
            'disk' => 'private',
            'status' => 'processing',
        ]);
        $query = Product::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->string('category')))
            ->orderBy('id');
        $path = 'exports/products-'.now()->format('YmdHis').'-'.$job->id.'.csv';
        $stream = fopen('php://temp', 'w+');
        fputcsv($stream, [
            'id', 'sku', 'name', 'slug', 'status', 'product_type', 'description',
            'short_description', 'regular_price', 'sale_price', 'price', 'cost_price',
            'category', 'barcode', 'unit', 'stock', 'manage_stock', 'stock_status',
            'low_stock_amount', 'backorders', 'is_active', 'tax_status', 'tax_class',
            'catalog_visibility', 'featured', 'virtual', 'downloadable', 'weight',
            'length', 'width', 'height', 'meta_title', 'meta_description',
        ]);
        $query->chunkById(500, function ($products) use ($stream) {
            foreach ($products as $product) {
                fputcsv($stream, [
                    $product->id, $product->sku, $product->name, $product->slug,
                    $product->status, $product->product_type, $product->description,
                    $product->short_description, $product->regular_price, $product->sale_price,
                    $product->price, $product->cost_price, $product->category, $product->barcode,
                    $product->unit, $product->stock, $product->manage_stock,
                    $product->stock_status, $product->low_stock_amount, $product->backorders,
                    $product->is_active, $product->tax_status, $product->tax_class,
                    $product->catalog_visibility, $product->is_featured, $product->virtual,
                    $product->downloadable, $product->weight, $product->length,
                    $product->width, $product->height, $product->meta_title, $product->meta_description,
                ]);
            }
        });
        rewind($stream);
        Storage::disk('private')->put($path, stream_get_contents($stream));
        fclose($stream);
        $job->update(['status' => 'completed', 'file_path' => $path, 'completed_at' => now()]);
        return response()->json(['data' => $job->fresh()], 202);
    }

    public function download(Request $request, int $exportJob): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $job = ExportJob::query()->whereKey($exportJobId)->where('created_by', $request->user()->id)->firstOrFail();
        if ($job->status !== 'completed' || ! $job->file_path) {
            abort(404, 'Export is not ready.');
        }
        return Storage::disk('private')->download($job->file_path, 'products.csv');
    }

    private function productAttributes(array $data): array
    {
        $bool = fn ($value, $default = false) => $value === null || trim((string) $value) === ''
            ? $default
            : in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
        $price = fn ($value) => $value === null || trim((string) $value) === '' ? null : (float) $value;
        return [
            'name' => trim((string) $data['name']),
            'sku' => trim((string) $data['sku']),
            'slug' => $data['slug'] ?? null,
            'status' => $data['status'] ?? 'publish',
            'product_type' => $data['product_type'] ?? 'simple',
            'description' => $data['description'] ?? null,
            'short_description' => $data['short_description'] ?? null,
            'regular_price' => $price($data['regular_price'] ?? null),
            'sale_price' => $price($data['sale_price'] ?? null),
            'price' => $price($data['regular_price'] ?? null) ?? $price($data['sale_price'] ?? null) ?? 0,
            'cost_price' => $price($data['cost_price'] ?? null) ?? 0,
            'category' => $data['category'] ?? null,
            'barcode' => $data['barcode'] ?? null,
            'unit' => $data['unit'] ?? 'each',
            'stock' => $price($data['stock'] ?? null) ?? 0,
            'manage_stock' => $bool($data['manage_stock'] ?? null, true),
            'stock_status' => $data['stock_status'] ?? 'instock',
            'low_stock_amount' => $price($data['low_stock_amount'] ?? null),
            'backorders' => $bool($data['backorders'] ?? null),
            'is_active' => $bool($data['is_active'] ?? null, true),
            'tax_status' => $data['tax_status'] ?? 'taxable',
            'tax_class' => $data['tax_class'] ?? null,
            'catalog_visibility' => $data['catalog_visibility'] ?? 'visible',
            'is_featured' => $bool($data['featured'] ?? null),
            'virtual' => $bool($data['virtual'] ?? null),
            'downloadable' => $bool($data['downloadable'] ?? null),
            'weight' => $price($data['weight'] ?? null),
            'length' => $price($data['length'] ?? null),
            'width' => $price($data['width'] ?? null),
            'height' => $price($data['height'] ?? null),
            'meta_title' => $data['meta_title'] ?? null,
            'meta_description' => $data['meta_description'] ?? null,
        ];
    }
}
