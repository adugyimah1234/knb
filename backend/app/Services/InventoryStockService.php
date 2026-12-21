<?php

namespace App\Services;

use App\Models\InventoryMovement;
use App\Models\LocationStock;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StoreLocation;
use Illuminate\Validation\ValidationException;

class InventoryStockService
{
    public function primaryLocation(): StoreLocation
    {
        $location = StoreLocation::query()
            ->where('is_primary', true)
            ->where('is_active', true)
            ->orderBy('id')
            ->first();

        if (! $location) {
            throw ValidationException::withMessages([
                'store_location_id' => ['Configure an active primary store location before changing stock.'],
            ]);
        }

        return $location;
    }

    public function lockProduct(int $productId): Product
    {
        return Product::query()->lockForUpdate()->findOrFail($productId);
    }

    public function balanceForUpdate(Product $product, int $locationId, ?int $productVariantId = null): LocationStock
    {
        $variant = $productVariantId === null
            ? null
            : ProductVariant::query()
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->findOrFail($productVariantId);
        $balance = LocationStock::query()
            ->where('product_id', $product->id)
            ->where('store_location_id', $locationId)
            ->when(
                $productVariantId === null,
                fn ($query) => $query->whereNull('product_variant_id'),
                fn ($query) => $query->where('product_variant_id', $productVariantId),
            )
            ->lockForUpdate()
            ->first();

        if ($balance) {
            return $balance;
        }

        $hasLocationBalances = LocationStock::query()
            ->where('product_id', $product->id)
            ->when(
                $productVariantId === null,
                fn ($query) => $query->whereNull('product_variant_id'),
                fn ($query) => $query->where('product_variant_id', $productVariantId),
            )
            ->exists();
        $aggregateStock = $variant?->stock ?? $product->stock;
        $reorderLevel = $variant?->reorder_level ?? $product->reorder_level;

        $primaryLocationId = StoreLocation::query()
            ->where('is_primary', true)
            ->where('is_active', true)
            ->orderBy('id')
            ->value('id');

        return LocationStock::create([
            'store_location_id' => $locationId,
            'product_id' => $product->id,
            'product_variant_id' => $productVariantId,
            'stock' => ! $hasLocationBalances && (int) $primaryLocationId === $locationId ? $aggregateStock : '0.000',
            'reserved_stock' => '0.000',
            'reorder_level' => $reorderLevel ?? 0,
        ]);
    }

    public function add(Product $product, int $locationId, int $quantityMilli, ?int $productVariantId = null): LocationStock
    {
        $balance = $this->balanceForUpdate($product, $locationId, $productVariantId);
        $balance->stock = $this->formatMilli($this->milli($balance->stock) + $quantityMilli);
        $balance->save();
        $this->adjustAggregateStock($product, $quantityMilli, $productVariantId);
        app(ChannelWebhookService::class)->availabilityChanged($product, $locationId, $productVariantId);

        return $balance->refresh();
    }

    public function remove(Product $product, int $locationId, int $quantityMilli, ?int $productVariantId = null): LocationStock
    {
        $balance = $this->balanceForUpdate($product, $locationId, $productVariantId);
        $availableMilli = $this->milli($balance->stock) - $this->milli($balance->reserved_stock);

        if ($availableMilli < $quantityMilli) {
            throw ValidationException::withMessages([
                'items' => ["Not enough available stock for {$product->name} at this location."],
            ]);
        }

        $balance->stock = $this->formatMilli($this->milli($balance->stock) - $quantityMilli);
        $balance->save();
        $this->adjustAggregateStock($product, -$quantityMilli, $productVariantId);
        app(ChannelWebhookService::class)->availabilityChanged($product, $locationId, $productVariantId);

        return $balance->refresh();
    }

    public function removeForOfflineSale(Product $product, int $locationId, int $quantityMilli, ?int $productVariantId = null): LocationStock
    {
        $balance = $this->balanceForUpdate($product, $locationId, $productVariantId);
        $balance->stock = $this->formatMilli($this->milli($balance->stock) - $quantityMilli);
        $balance->save();
        $this->adjustAggregateStock($product, -$quantityMilli, $productVariantId);
        app(ChannelWebhookService::class)->availabilityChanged($product, $locationId, $productVariantId);

        return $balance->refresh();
    }

    public function reserve(Product $product, int $locationId, int $quantityMilli, ?int $productVariantId = null): LocationStock
    {
        $balance = $this->balanceForUpdate($product, $locationId, $productVariantId);
        $availableMilli = $this->milli($balance->stock) - $this->milli($balance->reserved_stock);

        if ($availableMilli < $quantityMilli) {
            throw ValidationException::withMessages([
                'items' => ["Not enough available stock to approve the transfer for {$product->name}."],
            ]);
        }

        $balance->reserved_stock = $this->formatMilli($this->milli($balance->reserved_stock) + $quantityMilli);
        $balance->save();
        app(ChannelWebhookService::class)->availabilityChanged($product, $locationId, $productVariantId);

        return $balance->refresh();
    }

    public function releaseReservation(Product $product, int $locationId, int $quantityMilli, ?int $productVariantId = null): LocationStock
    {
        $balance = $this->balanceForUpdate($product, $locationId, $productVariantId);
        $reservedMilli = $this->milli($balance->reserved_stock);

        if ($reservedMilli < $quantityMilli) {
            throw ValidationException::withMessages([
                'items' => ['The transfer reservation no longer matches the reserved stock.'],
            ]);
        }

        $balance->reserved_stock = $this->formatMilli($reservedMilli - $quantityMilli);
        $balance->save();
        app(ChannelWebhookService::class)->availabilityChanged($product, $locationId, $productVariantId);

        return $balance->refresh();
    }

    public function shipReserved(
        Product $product,
        int $locationId,
        int $reservedMilli,
        int $shippedMilli,
        ?int $productVariantId = null,
    ): LocationStock {
        $balance = $this->balanceForUpdate($product, $locationId, $productVariantId);

        if (
            $this->milli($balance->reserved_stock) < $reservedMilli
            || $this->milli($balance->stock) < $shippedMilli
        ) {
            throw ValidationException::withMessages([
                'items' => ['The transfer reservation no longer matches the available stock.'],
            ]);
        }

        $balance->reserved_stock = $this->formatMilli($this->milli($balance->reserved_stock) - $reservedMilli);
        $balance->stock = $this->formatMilli($this->milli($balance->stock) - $shippedMilli);
        $balance->save();
        $this->adjustAggregateStock($product, -$shippedMilli, $productVariantId);
        app(ChannelWebhookService::class)->availabilityChanged($product, $locationId, $productVariantId);

        return $balance->refresh();
    }

    public function recordMovement(
        Product $product,
        ?int $userId,
        int $locationId,
        string $type,
        int $quantityChangeMilli,
        ?string $reference,
        ?string $note,
        ?LocationStock $balance = null,
        ?int $productVariantId = null,
        ?string $unitCostSnapshot = null,
    ): InventoryMovement {
        $balance ??= $this->balanceForUpdate($product, $locationId, $productVariantId);

        return InventoryMovement::create([
            'product_id' => $product->id,
            'store_location_id' => $locationId,
            'product_variant_id' => $productVariantId,
            'user_id' => $userId,
            'type' => $type,
            'quantity_change' => $this->formatMilli($quantityChangeMilli),
            'unit_cost_snapshot' => $unitCostSnapshot,
            'running_balance' => $balance->stock,
            'reference' => $reference,
            'note' => $note,
        ]);
    }

    public function unitCost(Product $product, ?int $productVariantId = null): string
    {
        $cost = $productVariantId === null
            ? $product->cost_price
            : ProductVariant::query()
                ->where('product_id', $product->id)
                ->whereKey($productVariantId)
                ->value('cost_price');

        return number_format((float) ($cost ?? $product->cost_price ?? 0), 4, '.', '');
    }

    public function milli(string|int|float|null $quantity): int
    {
        return (int) round((float) $quantity * 1000);
    }

    public function formatMilli(int $quantityMilli): string
    {
        return number_format($quantityMilli / 1000, 3, '.', '');
    }

    private function adjustAggregateStock(Product $product, int $quantityMilli, ?int $productVariantId): void
    {
        if ($productVariantId === null) {
            if ($quantityMilli >= 0) {
                $product->increment('stock', $this->formatMilli($quantityMilli));
            } else {
                $product->decrement('stock', $this->formatMilli(abs($quantityMilli)));
            }

            return;
        }

        $variant = ProductVariant::query()
            ->where('product_id', $product->id)
            ->lockForUpdate()
            ->findOrFail($productVariantId);
        $variant->stock = $this->formatMilli($this->milli($variant->stock) + $quantityMilli);
        $variant->save();
    }
}
