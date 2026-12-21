<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ProductTag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductTaxonomyController extends Controller
{
    public function brands(): JsonResponse
    {
        return response()->json(['data' => Brand::query()->orderBy('name')->get()]);
    }

    public function storeBrand(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255', 'alpha_dash', 'unique:brands,slug'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'website' => ['sometimes', 'nullable', 'url', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $data['slug'] = $this->uniqueSlug(($data['slug'] ?? null) ?: $data['name'], 'brands');
        $data['is_active'] = $data['is_active'] ?? true;

        return response()->json(['data' => Brand::create($data)], 201);
    }

    public function updateBrand(Request $request, Brand $brand): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255', 'alpha_dash', Rule::unique('brands', 'slug')->ignore($brand->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'website' => ['sometimes', 'nullable', 'url', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('name', $data) && empty($data['slug'])) {
            $data['slug'] = $this->uniqueSlug($data['name'], 'brands', $brand->id);
        } elseif (isset($data['slug'])) {
            $data['slug'] = $this->uniqueSlug($data['slug'], 'brands', $brand->id);
        }
        $brand->update($data);

        return response()->json(['data' => $brand->fresh()]);
    }

    public function uploadBrandLogo(Request $request, Brand $brand): JsonResponse
    {
        return response()->json(['data' => $this->storeTaxonomyImage($request, $brand, 'logo', "brands/{$brand->id}")]);
    }

    public function categories(): JsonResponse
    {
        return response()->json([
            'data' => Category::query()->with('parent:id,name')->orderBy('sort_order')->orderBy('name')->get(),
        ]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $data = $request->validate([
            'parent_id' => ['sometimes', 'nullable', 'integer', 'exists:categories,id'],
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255', 'alpha_dash', 'unique:categories,slug'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['parent_id']) && $data['parent_id'] !== null) {
            $this->assertParentIsNotDescendant($data['parent_id'], null);
        }
        $data['slug'] = $this->uniqueSlug(($data['slug'] ?? null) ?: $data['name'], 'categories');
        $data['is_active'] = $data['is_active'] ?? true;

        return response()->json(['data' => Category::create($data)->load('parent:id,name')], 201);
    }

    public function updateCategory(Request $request, Category $category): JsonResponse
    {
        $data = $request->validate([
            'parent_id' => ['sometimes', 'nullable', 'integer', 'exists:categories,id', Rule::notIn([$category->id])],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255', 'alpha_dash', Rule::unique('categories', 'slug')->ignore($category->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('parent_id', $data) && $data['parent_id'] !== null) {
            $this->assertParentIsNotDescendant($data['parent_id'], $category->id);
        }
        if (array_key_exists('name', $data) && empty($data['slug'])) {
            $data['slug'] = $this->uniqueSlug($data['name'], 'categories', $category->id);
        } elseif (isset($data['slug'])) {
            $data['slug'] = $this->uniqueSlug($data['slug'], 'categories', $category->id);
        }
        $category->update($data);

        return response()->json(['data' => $category->fresh()->load('parent:id,name')]);
    }

    public function uploadCategoryImage(Request $request, Category $category): JsonResponse
    {
        return response()->json([
            'data' => $this->storeTaxonomyImage($request, $category, 'image', "categories/{$category->id}")->load('parent:id,name'),
        ]);
    }

    public function tags(): JsonResponse
    {
        return response()->json([
            'data' => ProductTag::query()->withCount('products')->orderBy('name')->get(),
        ]);
    }

    public function storeTag(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:product_tags,name'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255', 'alpha_dash', 'unique:product_tags,slug'],
        ]);
        $data['slug'] = $this->uniqueSlug(($data['slug'] ?? null) ?: $data['name'], 'product_tags');

        return response()->json(['data' => ProductTag::create($data)], 201);
    }

    public function updateTag(Request $request, ProductTag $tag): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('product_tags', 'name')->ignore($tag->id)],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255', 'alpha_dash', Rule::unique('product_tags', 'slug')->ignore($tag->id)],
        ]);
        if (array_key_exists('name', $data) && empty($data['slug'])) {
            $data['slug'] = $this->uniqueSlug($data['name'], 'product_tags', $tag->id);
        } elseif (isset($data['slug'])) {
            $data['slug'] = $this->uniqueSlug($data['slug'], 'product_tags', $tag->id);
        }
        $tag->update($data);

        return response()->json(['data' => $tag->fresh()]);
    }

    public function destroyTag(ProductTag $tag): JsonResponse
    {
        $tag->delete();

        return response()->json(['data' => ['id' => $tag->id, 'deleted' => true]]);
    }

    private function uniqueSlug(string $value, string $table, ?int $ignoreId = null): string
    {
        $base = Str::slug($value);
        if ($base === '') {
            throw ValidationException::withMessages(['slug' => ['Enter a name that can be used to create a URL slug.']]);
        }

        $slug = $base;
        $suffix = 2;
        while (DB::table($table)
            ->where('slug', $slug)
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }

        return $slug;
    }

    private function assertParentIsNotDescendant(int $parentId, ?int $categoryId): void
    {
        $visited = [];
        $parent = Category::query()->findOrFail($parentId);
        while ($parent) {
            if ($parent->id === $categoryId || isset($visited[$parent->id])) {
                throw ValidationException::withMessages(['parent_id' => ['A category cannot be nested under itself or one of its descendants.']]);
            }
            $visited[$parent->id] = true;
            $parent = $parent->parent;
        }
    }

    private function storeTaxonomyImage(Request $request, Model $model, string $attribute, string $directory): Model
    {
        $data = $request->validate([
            'file' => ['required', 'image', 'mimes:jpeg,jpg,png,webp,avif', 'max:10240'],
        ]);
        $path = $data['file']->storePublicly($directory, 'public');
        $previousPath = $model->getAttribute($attribute);
        $model->update([$attribute => $path]);

        if (is_string($previousPath) && $previousPath !== '' && ! str_starts_with($previousPath, 'http')) {
            Storage::disk('public')->delete($previousPath);
        }

        return $model->fresh();
    }
}
