<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockNotificationController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'product_variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'email' => ['required', 'email', 'max:255'],
        ]);
        $product = Product::query()->findOrFail($data['product_id']);
        abort_unless($product->is_active && $product->is_web_visible && $product->status === 'publish', 404);

        $email = mb_strtolower(trim($data['email']));
        $notification = StockNotification::query()->firstOrCreate([
            'email' => $email,
            'product_id' => $product->id,
            'product_variant_id' => $data['product_variant_id'] ?? null,
        ], [
            'status' => 'pending',
        ]);

        return response()->json([
            'data' => [
                'id' => $notification->id,
                'message' => 'We will email you when this product is back in stock.',
            ],
        ], 201);
    }
}
