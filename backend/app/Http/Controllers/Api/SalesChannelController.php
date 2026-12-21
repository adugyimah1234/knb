<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiClient;
use App\Models\ApiClientRequest;
use App\Models\ChannelWebhookSubscription;
use App\Models\ChannelWebhookDelivery;
use App\Models\Product;
use App\Models\SalesChannel;
use App\Models\StoreLocation;
use App\Jobs\DeliverChannelWebhook;
use App\Services\ChannelWebhookService;
use App\Services\ChannelWebhookUrlPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class SalesChannelController extends Controller
{
    private const SCOPES = [
        'catalog:read',
        'catalog:write',
        'availability:read',
        'orders:read',
        'orders:write',
        'customers:write',
        'sync:read',
        'webhooks:manage',
    ];

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => SalesChannel::query()
                ->with(['location:id,code,name', 'priceList:id,code,name,currency'])
                ->withCount('apiClients')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64', 'alpha_dash', 'unique:sales_channels,code'],
            'name' => ['required', 'string', 'max:255'],
            'channel_type' => ['required', Rule::in(['shop_pos', 'storefront', 'marketplace'])],
            'store_location_id' => ['required', 'integer', 'exists:store_locations,id'],
            'price_list_id' => ['nullable', 'integer', 'exists:price_lists,id'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'stock_allocation_rule' => ['sometimes', Rule::in(['single_location'])],
            'safety_stock' => ['sometimes', 'numeric', 'min:0', 'decimal:0,3'],
            'is_sandbox' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $this->validateLocationAndPriceList($data);
        $channel = SalesChannel::create($data + ['stock_allocation_rule' => 'single_location']);

        return response()->json(['data' => $channel->load(['location', 'priceList'])], 201);
    }

    public function update(Request $request, SalesChannel $channel): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'channel_type' => ['sometimes', Rule::in(['shop_pos', 'storefront', 'marketplace'])],
            'store_location_id' => ['sometimes', 'integer', 'exists:store_locations,id'],
            'price_list_id' => ['sometimes', 'nullable', 'integer', 'exists:price_lists,id'],
            'currency' => ['sometimes', 'string', 'size:3', 'alpha'],
            'safety_stock' => ['sometimes', 'numeric', 'min:0', 'decimal:0,3'],
            'is_sandbox' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $this->validateLocationAndPriceList(array_merge($channel->only([
            'store_location_id',
            'price_list_id',
            'currency',
        ]), $data));
        $channel->update($data);

        return response()->json(['data' => $channel->fresh(['location', 'priceList'])]);
    }

    public function products(SalesChannel $channel): JsonResponse
    {
        return response()->json([
            'data' => $channel->products()
                ->select('products.id', 'products.name', 'products.sku', 'products.price', 'products.is_active')
                ->orderBy('products.name')
                ->get(),
        ]);
    }

    public function setProductPublished(Request $request, SalesChannel $channel, Product $product): JsonResponse
    {
        $data = $request->validate([
            'is_published' => ['required', 'boolean'],
        ]);
        $channel->products()->syncWithoutDetaching([
            $product->id => [
                'is_published' => $data['is_published'],
                'published_at' => $data['is_published'] ? now() : null,
            ],
        ]);

        return response()->json([
            'data' => [
                'product_id' => $product->id,
                'is_published' => $data['is_published'],
                'published_at' => $data['is_published'] ? now()->toISOString() : null,
            ],
        ]);
    }

    public function clients(SalesChannel $channel): JsonResponse
    {
        return response()->json([
            'data' => $channel->apiClients()
                ->select([
                    'id',
                    'name',
                    'key_id',
                    'allowed_ips',
                    'allowed_origins',
                    'scopes',
                    'rate_limit_per_minute',
                    'is_active',
                    'expires_at',
                    'created_at',
                ])
                ->latest()
                ->get(),
        ]);
    }

    public function createClient(Request $request, SalesChannel $channel): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['required', 'string', Rule::in(self::SCOPES)],
            'allowed_ips' => ['sometimes', 'nullable', 'array', 'max:50'],
            'allowed_ips.*' => ['required', 'ip'],
            'allowed_origins' => ['sometimes', 'nullable', 'array', 'max:50'],
            'allowed_origins.*' => ['required', 'url', 'max:255'],
            'rate_limit_per_minute' => ['sometimes', 'integer', 'min:1', 'max:6000'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
        ]);
        $keyId = Str::random(24);
        $secret = Str::random(64);
        $client = $channel->apiClients()->create([
            'name' => $data['name'],
            'key_id' => $keyId,
            'secret_hash' => Hash::make($secret),
            'allowed_ips' => $data['allowed_ips'] ?? null,
            'allowed_origins' => $data['allowed_origins'] ?? null,
            'scopes' => array_values(array_unique($data['scopes'])),
            'rate_limit_per_minute' => $data['rate_limit_per_minute'] ?? 60,
            'is_active' => true,
            'expires_at' => $data['expires_at'] ?? null,
        ]);

        return response()->json([
            'data' => [
                'client' => $client->only(['id', 'name', 'key_id', 'scopes', 'expires_at']),
                'secret' => $secret,
                'secret_notice' => 'Store this secret now. It cannot be retrieved again.',
            ],
        ], 201);
    }

    public function rotateClient(SalesChannel $channel, ApiClient $client): JsonResponse
    {
        $this->ensureClientBelongsToChannel($channel, $client);
        $secret = Str::random(64);
        $client->update([
            'secret_hash' => Hash::make($secret),
            'is_active' => true,
        ]);

        return response()->json([
            'data' => [
                'client' => $client->only(['id', 'name', 'key_id', 'scopes', 'expires_at']),
                'secret' => $secret,
                'secret_notice' => 'Store this secret now. It cannot be retrieved again.',
            ],
        ]);
    }

    public function revokeClient(SalesChannel $channel, ApiClient $client): JsonResponse
    {
        $this->ensureClientBelongsToChannel($channel, $client);
        $client->update(['is_active' => false]);

        return response()->json(['data' => ['id' => $client->id, 'is_active' => false]]);
    }

    public function requests(SalesChannel $channel): JsonResponse
    {
        $clientIds = $channel->apiClients()->select('id');
        $requests = ApiClientRequest::query()
            ->whereIn('api_client_id', $clientIds)
            ->latest('created_at')
            ->paginate(50);

        return response()->json(['data' => $requests]);
    }

    public function webhookDeliveries(Request $request, SalesChannel $channel): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['pending', 'sending', 'delivered', 'dead_letter'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $deliveries = ChannelWebhookDelivery::query()
            ->whereHas('subscription', fn ($query) => $query->where('sales_channel_id', $channel->id))
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->with('subscription:id,url')
            ->latest()
            ->paginate($data['per_page'] ?? 50);

        return response()->json(['data' => $deliveries]);
    }

    public function webhooks(SalesChannel $channel): JsonResponse
    {
        return response()->json([
            'data' => $channel->webhookSubscriptions()
                ->withCount('deliveries')
                ->orderBy('id')
                ->get(['id', 'sales_channel_id', 'url', 'event_types', 'is_active', 'last_delivered_at', 'created_at']),
        ]);
    }

    public function createWebhook(Request $request, SalesChannel $channel, ChannelWebhookUrlPolicy $urlPolicy): JsonResponse
    {
        $data = $request->validate([
            'url' => ['required', 'url', 'max:2048'],
            'event_types' => ['required', 'array', 'min:1'],
            'event_types.*' => ['required', 'string', Rule::in(ChannelWebhookService::EVENTS)],
        ]);
        try {
            $urlPolicy->assertSafe($data['url']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['url' => [$exception->getMessage()]]);
        }

        $secret = Str::random(64);
        $subscription = $channel->webhookSubscriptions()->create([
            'url' => $data['url'],
            'secret' => $secret,
            'event_types' => array_values(array_unique($data['event_types'])),
            'is_active' => true,
        ]);

        return response()->json([
            'data' => [
                'subscription' => $subscription->only(['id', 'url', 'event_types', 'is_active']),
                'secret' => $secret,
                'secret_notice' => 'Store this webhook secret now. It cannot be retrieved again.',
            ],
        ], 201);
    }

    public function updateWebhook(Request $request, SalesChannel $channel, ChannelWebhookSubscription $subscription, ChannelWebhookUrlPolicy $urlPolicy): JsonResponse
    {
        abort_unless($subscription->sales_channel_id === $channel->id, 404);
        $data = $request->validate([
            'url' => ['sometimes', 'url', 'max:2048'],
            'event_types' => ['sometimes', 'array', 'min:1'],
            'event_types.*' => ['required_with:event_types', 'string', Rule::in(ChannelWebhookService::EVENTS)],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['url'])) {
            try {
                $urlPolicy->assertSafe($data['url']);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['url' => [$exception->getMessage()]]);
            }
        }
        if (isset($data['event_types'])) {
            $data['event_types'] = array_values(array_unique($data['event_types']));
        }
        $subscription->update($data);

        return response()->json([
            'data' => $subscription->fresh()->only(['id', 'url', 'event_types', 'is_active', 'last_delivered_at']),
        ]);
    }

    public function rotateWebhookSecret(SalesChannel $channel, ChannelWebhookSubscription $subscription): JsonResponse
    {
        abort_unless($subscription->sales_channel_id === $channel->id, 404);
        $secret = Str::random(64);
        $subscription->update(['secret' => $secret]);

        return response()->json([
            'data' => [
                'id' => $subscription->id,
                'secret' => $secret,
                'secret_notice' => 'Store this webhook secret now. It cannot be retrieved again.',
            ],
        ]);
    }

    public function replayWebhook(SalesChannel $channel, ChannelWebhookDelivery $delivery): JsonResponse
    {
        $delivery->load('subscription');
        if (
            ! $delivery->subscription
            || $delivery->subscription->sales_channel_id !== $channel->id
            || ! in_array($delivery->status, ['dead_letter', 'pending'], true)
        ) {
            abort(404);
        }

        $delivery->update([
            'attempt_count' => 0,
            'response_status' => null,
            'response_body' => null,
            'delivered_at' => null,
            'next_attempt_at' => now(),
            'status' => 'pending',
        ]);
        DeliverChannelWebhook::dispatch($delivery->id);

        return response()->json(['data' => $delivery->fresh()]);
    }

    private function validateLocationAndPriceList(array $data): void
    {
        $location = StoreLocation::query()
            ->whereKey($data['store_location_id'])
            ->where('is_active', true)
            ->first();
        if (! $location) {
            throw ValidationException::withMessages([
                'store_location_id' => ['Choose an active store location.'],
            ]);
        }

        if (! empty($data['price_list_id'])) {
            $currency = \App\Models\PriceList::query()
                ->whereKey($data['price_list_id'])
                ->where('is_active', true)
                ->value('currency');
            if (! $currency || strtoupper($currency) !== strtoupper($data['currency'])) {
                throw ValidationException::withMessages([
                    'price_list_id' => ['The selected price list must be active and use the channel currency.'],
                ]);
            }
        }
    }

    private function ensureClientBelongsToChannel(SalesChannel $channel, ApiClient $client): void
    {
        if ($client->sales_channel_id !== $channel->id) {
            abort(404);
        }
    }
}
