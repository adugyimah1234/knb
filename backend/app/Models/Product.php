<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Product extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'sku',
        'barcode',
        'category',
        'category_id',
        'brand_id',
        'slug',
        'status',
        'product_type',
        'regular_price',
        'sale_price',
        'sale_starts_at',
        'sale_ends_at',
        'unit',
        'price',
        'cost_price',
        'stock',
        'reorder_level',
        'low_stock_amount',
        'manage_stock',
        'stock_status',
        'backorders',
        'sold_individually',
        'expiry_date',
        'tax_status',
        'tax_class',
        'catalog_visibility',
        'virtual',
        'downloadable',
        'download_limit',
        'download_expiry',
        'weight',
        'length',
        'width',
        'height',
        'shipping_class',
        'purchase_note',
        'external_url',
        'button_text',
        'short_description',
        'description',
        'is_featured',
        'is_web_visible',
        'meta_title',
        'meta_description',
        'meta_data',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'regular_price' => 'decimal:2',
            'sale_price' => 'decimal:2',
            'stock' => 'decimal:3',
            'reorder_level' => 'decimal:3',
            'low_stock_amount' => 'decimal:3',
            'expiry_date' => 'date',
            'sale_starts_at' => 'datetime',
            'sale_ends_at' => 'datetime',
            'manage_stock' => 'boolean',
            'backorders' => 'boolean',
            'sold_individually' => 'boolean',
            'virtual' => 'boolean',
            'downloadable' => 'boolean',
            'is_featured' => 'boolean',
            'is_web_visible' => 'boolean',
            'is_active' => 'boolean',
            'meta_data' => 'array',
            'weight' => 'decimal:3',
            'length' => 'decimal:3',
            'width' => 'decimal:3',
            'height' => 'decimal:3',
        ];
    }

    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }

    public function locationStocks(): HasMany
    {
        return $this->hasMany(LocationStock::class)->whereNull('product_variant_id');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function saleItems(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function taxRates(): BelongsToMany
    {
        return $this->belongsToMany(TaxRate::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function primaryCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(ProductTag::class, 'product_tag', 'product_id', 'product_tag_id');
    }

    public function media(): HasMany
    {
        return $this->hasMany(ProductMedia::class)->orderBy('sort_order')->orderBy('id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(ProductReview::class);
    }
}
