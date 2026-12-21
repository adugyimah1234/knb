<?php

namespace App\Services;

use App\Jobs\DeliverChannelWebhook;
use App\Models\ChannelWebhookDelivery;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ChannelWebhookService
{
    public const EVENTS = [
        'product.updated',
        'price.updated',
        'availability.changed',
        'order.status_changed',
        'shipment.created',
        'customer.updated',
        'loyalty.balance_changed',
        'order.created',
        'order.updated',
        'order.deleted',
        'product.created',
        'product.deleted',
        'customer.created',
        'refund.created',
        'coupon.updated',
    ];

    public function queueEvent(string $event, array $data, ?int $channelId = null): void
    {
        $eventId = (string) Str::uuid();
        $payload = [
            'event_id' => $eventId,
            'event' => $event,
            'occurred_at' => now()->toISOString(),
            'data' => $data,
        ];
        $subscriptions = \App\Models\ChannelWebhookSubscription::query()
            ->where('is_active', true)
            ->whereJsonContains('event_types', $event)
            ->when($channelId, fn ($query) => $query->where('sales_channel_id', $channelId))
            ->get();

        foreach ($subscriptions as $subscription) {
            $delivery = ChannelWebhookDelivery::create([
                'channel_webhook_subscription_id' => $subscription->id,
                'event_id' => $eventId,
                'event' => $event,
                'topic' => $this->wooTopic($event),
                'payload' => $payload,
                'status' => 'pending',
                'next_attempt_at' => now(),
            ]);
            DB::afterCommit(fn () => DeliverChannelWebhook::dispatch($delivery->id));
        }
    }

    private function wooTopic(string $event): string
    {
        return match ($event) {
            'order.status_changed' => 'order.updated',
            'shipment.created' => 'shipment.created',
            'customer.updated' => 'customer.updated',
            'loyalty.balance_changed' => 'customer.updated',
            'product.updated', 'price.updated', 'availability.changed' => 'product.updated',
            'order.created' => 'order.created',
            'order.deleted' => 'order.deleted',
            'product.created' => 'product.created',
            'product.deleted' => 'product.deleted',
            'refund.created' => 'refund.created',
            'coupon.updated' => 'coupon.updated',
            default => $event,
        };
    }

    public function availabilityChanged(Product $product, int $locationId, ?int $productVariantId = null): void
    {
        $balance = app(InventoryStockService::class)->balanceForUpdate($product, $locationId, $productVariantId);
        $channels = SalesChannel::query()
            ->join('channel_product', 'channel_product.sales_channel_id', '=', 'sales_channels.id')
            ->where('channel_product.product_id', $product->id)
            ->where('channel_product.is_published', true)
            ->where('sales_channels.store_location_id', $locationId)
            ->where('sales_channels.is_active', true)
            ->select('sales_channels.id', 'sales_channels.safety_stock')
            ->get();
        $stockService = app(InventoryStockService::class);
        $variant = $productVariantId
            ? ProductVariant::query()->where('product_id', $product->id)->findOrFail($productVariantId)
            : null;

        foreach ($channels as $channel) {
            $available = max(
                0,
                $stockService->milli($balance->stock)
                    - $stockService->milli($balance->reserved_stock)
                    - $stockService->milli($channel->safety_stock),
            );
            $this->queueEvent('availability.changed', [
                'product_id' => $product->id,
                'variant_id' => $variant?->id,
                'sku' => $variant?->sku ?? $product->sku,
                'location_id' => $locationId,
                'available' => $stockService->formatMilli($available),
            ], $channel->id);
        }
    }

    public function productUpdated(Product $product): void
    {
        $this->publishProductEvent($product, 'product.updated');
    }

    public function productCreated(Product $product): void
    {
        $this->publishProductEvent($product, 'product.created');
    }

    public function priceChanged(Product $product): void
    {
        $this->publishProductEvent($product, 'price.updated');
    }

    private function publishProductEvent(Product $product, string $event): void
    {
        $channels = SalesChannel::query()
            ->join('channel_product', 'channel_product.sales_channel_id', '=', 'sales_channels.id')
            ->where('channel_product.product_id', $product->id)
            ->where('channel_product.is_published', true)
            ->where('sales_channels.is_active', true)
            ->pluck('sales_channels.id');
        foreach ($channels as $channelId) {
            $this->queueEvent($event, [
                'product_id' => $product->id,
                'sku' => $product->sku,
                'updated_at' => $product->updated_at?->toISOString(),
            ], $channelId);
        }
    }
}
