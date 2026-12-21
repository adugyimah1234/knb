<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ProductMediaController extends Controller
{
    public function store(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:10'],
            'files.*' => ['required', 'image', 'mimes:jpeg,jpg,png,webp,avif', 'max:10240'],
            'alt_texts' => ['sometimes', 'array', 'max:10'],
            'alt_texts.*' => ['nullable', 'string', 'max:255'],
        ]);
        $disk = 'public';
        $storedPaths = [];

        try {
            $media = DB::transaction(function () use ($data, $product, $disk, &$storedPaths) {
                $nextOrder = (int) $product->media()->max('sort_order') + 1;
                $records = [];
                foreach ($data['files'] as $index => $file) {
                    $path = $file->storePublicly("products/{$product->id}", $disk);
                    $storedPaths[] = $path;
                    $records[] = $product->media()->create([
                        'disk' => $disk,
                        'path' => $path,
                        'alt_text' => $data['alt_texts'][$index] ?? null,
                        'media_type' => 'image',
                        'sort_order' => $nextOrder + $index,
                    ]);
                }

                return $records;
            });
        } catch (\Throwable $exception) {
            foreach ($storedPaths as $path) {
                Storage::disk($disk)->delete($path);
            }
            throw $exception;
        }

        return response()->json(['data' => $media], 201);
    }

    public function destroy(Product $product, ProductMedia $media): JsonResponse
    {
        abort_unless($media->product_id === $product->id, 404);
        Storage::disk($media->disk)->delete($media->path);
        $media->delete();

        return response()->json(['data' => ['id' => $media->id, 'deleted' => true]]);
    }
}
