<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductReviewController extends Controller
{
    public function storefrontIndex(Product $product): JsonResponse
    {
        $this->ensureStorefrontProduct($product);
        $reviews = $product->reviews()
            ->where('status', 'approved')
            ->latest()
            ->paginate(20);

        return response()->json([
            'data' => [
                'average_rating' => round((float) $product->reviews()->where('status', 'approved')->avg('rating'), 2),
                'review_count' => $product->reviews()->where('status', 'approved')->count(),
                'reviews' => $reviews,
            ],
        ]);
    }

    public function submitStorefrontReview(Request $request, Product $product): JsonResponse
    {
        $this->ensureStorefrontProduct($product);
        $data = $request->validate([
            'reviewer_name' => ['required', 'string', 'max:255'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:5000'],
        ]);
        $review = $product->reviews()->create($data + ['status' => 'pending']);

        return response()->json([
            'data' => [
                'id' => $review->id,
                'status' => $review->status,
                'message' => 'Your review was received and is awaiting moderation.',
            ],
        ], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['pending', 'approved', 'rejected'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $reviews = ProductReview::query()
            ->with(['product:id,name,sku', 'customer:id,name,email'])
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->latest()
            ->paginate($data['per_page'] ?? 25);

        return response()->json(['data' => $reviews]);
    }

    public function moderate(Request $request, ProductReview $review): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected'])],
        ]);
        $review->update(['status' => $data['status']]);

        return response()->json([
            'data' => $review->fresh()->load(['product:id,name,sku', 'customer:id,name,email']),
        ]);
    }

    private function ensureStorefrontProduct(Product $product): void
    {
        abort_unless($product->is_active && $product->is_web_visible && $product->status === 'publish', 404);
    }
}
