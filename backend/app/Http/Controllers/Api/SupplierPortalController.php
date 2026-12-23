<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\SupplierPortalAccount;
use App\Models\SupplierProduct;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SupplierPortalController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        $account = SupplierPortalAccount::query()
            ->where('email', Str::lower($credentials['email']))
            ->where('is_active', true)
            ->with('supplier:id,name,is_active')
            ->first();

        if (! $account || ! $account->password || ! Hash::check($credentials['password'], $account->password) || ! $account->supplier?->is_active) {
            throw ValidationException::withMessages([
                'email' => ['These credentials do not match an active supplier portal account.'],
            ]);
        }

        $account->update(['last_login_at' => now()]);

        return response()->json([
            'data' => [
                'token' => $account->createToken('retailpro-supplier-portal')->plainTextToken,
                'account' => $this->accountData($account),
            ],
        ]);
    }

    public function activate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'token' => ['required', 'string', 'max:128'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);
        $account = SupplierPortalAccount::query()
            ->where('email', Str::lower($data['email']))
            ->where('is_active', true)
            ->first();

        if (
            ! $account
            || ! $account->invitation_token_hash
            || ! $account->invitation_expires_at?->isFuture()
            || ! hash_equals($account->invitation_token_hash, hash('sha256', $data['token']))
            || ! $account->supplier()->where('is_active', true)->exists()
        ) {
            throw ValidationException::withMessages([
                'token' => ['This supplier invitation is invalid or has expired. Ask the store administrator for a new one.'],
            ]);
        }

        $account->forceFill([
            'password' => $data['password'],
            'invitation_token_hash' => null,
            'invitation_expires_at' => null,
            'last_login_at' => now(),
        ])->save();

        return response()->json([
            'data' => [
                'token' => $account->createToken('retailpro-supplier-portal')->plainTextToken,
                'account' => $this->accountData($account->load('supplier:id,name')),
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->accountData($request->user()->load('supplier:id,name'))]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['data' => ['message' => 'Signed out.']]);
    }

    public function orders(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->supplierOrders($request)
                ->with($this->orderRelations())
                ->latest()
                ->paginate(min($request->integer('per_page', 50), 100)),
        ]);
    }

    public function showOrder(Request $request, int $purchaseOrderId): JsonResponse
    {
        return response()->json([
            'data' => $this->supplierOrders($request)
                ->with($this->orderRelations())
                ->findOrFail($purchaseOrderId),
        ]);
    }

    public function respondToOrder(Request $request, int $purchaseOrderId): JsonResponse
    {
        $data = $request->validate([
            'response' => ['required', Rule::in(['accepted', 'declined'])],
            'expected_at' => ['nullable', 'date', 'after_or_equal:today'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $order = $this->supplierOrders($request)->findOrFail($purchaseOrderId);

        if (! in_array($order->status, ['ordered', 'partially_received'], true)) {
            throw ValidationException::withMessages([
                'response' => ['Only sent purchase orders can be acknowledged.'],
            ]);
        }
        if ($order->supplier_response_status !== 'pending') {
            throw ValidationException::withMessages([
                'response' => ['A response has already been recorded for this purchase order. Contact the store if a correction is needed.'],
            ]);
        }

        $order->update([
            'supplier_response_status' => $data['response'],
            'supplier_response_note' => $data['note'] ?? null,
            'supplier_expected_at' => $data['expected_at'] ?? null,
        ]);

        return response()->json(['data' => $this->supplierOrders($request)->with($this->orderRelations())->findOrFail($order->id)]);
    }

    public function updateShipment(Request $request, int $purchaseOrderId): JsonResponse
    {
        $data = $request->validate([
            'tracking_reference' => ['nullable', 'string', 'max:128'],
            'expected_at' => ['nullable', 'date', 'after_or_equal:today'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $order = $this->supplierOrders($request)->findOrFail($purchaseOrderId);

        if (! in_array($order->status, ['ordered', 'partially_received'], true) || $order->supplier_response_status !== 'accepted') {
            throw ValidationException::withMessages([
                'shipment' => ['Accept the sent purchase order before recording its shipment.'],
            ]);
        }

        $order->update([
            'supplier_response_status' => 'shipped',
            'supplier_tracking_reference' => $data['tracking_reference'] ?? null,
            'supplier_expected_at' => $data['expected_at'] ?? $order->supplier_expected_at,
            'supplier_response_note' => $data['note'] ?? $order->supplier_response_note,
            'supplier_shipped_at' => now(),
        ]);

        return response()->json(['data' => $this->supplierOrders($request)->with($this->orderRelations())->findOrFail($order->id)]);
    }

    public function supplies(Request $request): JsonResponse
    {
        return response()->json([
            'data' => SupplierProduct::query()
                ->where('supplier_id', $request->user()->supplier_id)
                ->with([
                    'product:id,name,sku,unit',
                    'product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
                    'variant:id,product_id,sku',
                ])
                ->orderBy('product_id')
                ->get(),
        ]);
    }

    public function updateSupply(Request $request, int $supplierProductId): JsonResponse
    {
        $data = $request->validate([
            'is_available' => ['required', 'boolean'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'supplier_sku' => ['nullable', 'string', 'max:255'],
            'unit_cost' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
        ]);
        $supply = SupplierProduct::query()
            ->where('supplier_id', $request->user()->supplier_id)
            ->findOrFail($supplierProductId);
        $supply->update([
            'is_active' => $data['is_available'],
            'lead_time_days' => $data['lead_time_days'] ?? null,
            'supplier_sku' => $data['supplier_sku'] ?? $supply->supplier_sku,
            'unit_cost' => $data['unit_cost'] ?? $supply->unit_cost,
        ]);

        return response()->json([
            'data' => $supply->refresh()->load([
                'product:id,name,sku,unit',
                'product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
                'variant:id,product_id,sku',
            ]),
        ]);
    }

    private function supplierOrders(Request $request)
    {
        return PurchaseOrder::query()
            ->where('supplier_id', $request->user()->supplier_id)
            ->where('status', '!=', 'draft');
    }

    private function orderRelations(): array
    {
        return [
            'supplier:id,name',
            'location:id,name,code',
            'items.product:id,name,sku,unit',
            'items.product.media:id,product_id,disk,path,alt_text,media_type,sort_order',
            'items.variant:id,product_id,sku',
        ];
    }

    private function accountData(SupplierPortalAccount $account): array
    {
        return [
            'id' => $account->id,
            'name' => $account->name,
            'email' => $account->email,
            'supplier' => [
                'id' => $account->supplier_id,
                'name' => $account->supplier?->name,
            ],
        ];
    }
}
