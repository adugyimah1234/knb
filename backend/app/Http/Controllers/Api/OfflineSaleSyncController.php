<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PosCatalogSnapshot;
use App\Models\Sale;
use App\Services\SaleService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class OfflineSaleSyncController extends Controller
{
    public function store(Request $request, SaleService $saleService): JsonResponse
    {
        $data = $request->validate([
            'client_order_id' => ['required', 'uuid'],
            'catalog_snapshot_id' => ['sometimes', 'uuid'],
            'client_completed_at' => ['sometimes', 'date'],
            'store_location_id' => ['sometimes', 'integer', 'exists:store_locations,id'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:32'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'currency' => ['sometimes', 'string', 'size:3', 'in:GHS'],
            'payments' => ['required', 'array', 'min:1', 'max:10'],
            'payments.*.method' => ['required', Rule::in(['cash', 'mobile_money', 'card'])],
            'payments.*.amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'payments.*.reference' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.product_variant_id' => ['sometimes', 'nullable', 'integer', 'exists:product_variants,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
        ]);

        if (isset($data['catalog_snapshot_id'])) {
            $snapshot = PosCatalogSnapshot::query()
                ->whereKey($data['catalog_snapshot_id'])
                ->where('created_by', $request->user()->id)
                ->firstOrFail();
            if (
                isset($data['store_location_id'])
                && (int) $data['store_location_id'] !== $snapshot->store_location_id
            ) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'store_location_id' => ['The offline sale location must match its catalog snapshot.'],
                ]);
            }

            $catalogItems = collect($snapshot->catalog)->keyBy(fn (array $item) => (string) $item['id']);
            foreach ($data['items'] as $index => $item) {
                $catalogItem = $catalogItems->get((string) $item['product_id']);
                if (! $catalogItem) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        "items.{$index}.product_id" => ['The product was not present in the selected POS catalog snapshot.'],
                    ]);
                }
                if (! empty($item['product_variant_id'])) {
                    $variantItem = collect($catalogItem['variants'] ?? [])
                        ->firstWhere('id', (int) $item['product_variant_id']);
                    if (! $variantItem) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            "items.{$index}.product_variant_id" => ['The product variant was not present in the selected POS catalog snapshot.'],
                        ]);
                    }
                    $catalogItem['name'] .= ' - '.$variantItem['sku'];
                    $catalogItem['unit_price'] = $variantItem['unit_price'];
                }
                $data['items'][$index]['catalog_snapshot_item'] = $catalogItem;
            }
            $data['store_location_id'] = $snapshot->store_location_id;
        }

        $clientOrderId = $data['client_order_id'];
        $payloadHash = hash('sha256', json_encode(
            $this->canonicalize(Arr::except($data, ['client_order_id'])),
            JSON_THROW_ON_ERROR,
        ));

        $existing = Sale::query()->where('client_order_id', $clientOrderId)->first();
        if ($existing) {
            return $this->replayResponse($existing, $payloadHash, $request->user()->id);
        }

        try {
            $sale = $saleService->create([
                ...$data,
                'source' => 'offline_pos',
                'status' => 'paid',
                'client_payload_hash' => $payloadHash,
            ], $request->user());
        } catch (QueryException $exception) {
            $existing = Sale::query()->where('client_order_id', $clientOrderId)->first();
            if (! $existing) {
                throw $exception;
            }

            return $this->replayResponse($existing, $payloadHash, $request->user()->id);
        }

        return response()->json([
            'data' => $sale,
            'meta' => [
                'idempotent_replay' => false,
                'inventory_conflicts' => $sale->offlineStockConflicts->count(),
            ],
        ], Response::HTTP_CREATED);
    }

    private function replayResponse(Sale $sale, string $payloadHash, int $userId): JsonResponse
    {
        if (
            $sale->cashier_id !== $userId
            || ! hash_equals((string) $sale->client_payload_hash, $payloadHash)
        ) {
            return response()->json([
                'message' => 'This client order ID was already used with different order details.',
            ], Response::HTTP_CONFLICT);
        }

        return response()->json([
            'data' => $sale->load(['items', 'payments', 'cashier', 'offlineStockConflicts.product']),
            'meta' => [
                'idempotent_replay' => true,
                'inventory_conflicts' => $sale->offlineStockConflicts->count(),
            ],
        ], Response::HTTP_OK);
    }

    private function canonicalize(array $value): array
    {
        if (array_is_list($value)) {
            return array_map(
                fn ($item) => is_array($item) ? $this->canonicalize($item) : $item,
                $value,
            );
        }

        ksort($value);

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }

        return $value;
    }
}
