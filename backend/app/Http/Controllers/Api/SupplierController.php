<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use Illuminate\Support\Str;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SupplierController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return response()->json([
            'data' => Supplier::query()
                ->where('is_active', true)
                ->with('portalAccount:id,supplier_id,email,password,is_active,last_login_at')
                ->withCount([
                    'supplierProducts as available_supplies_count' => fn ($query) => $query->where('is_active', true),
                    'supplierProducts as total_supplies_count',
                ])
                ->withMax('supplierProducts as latest_supply_update_at', 'updated_at')
                ->when($request->filled('q'), fn ($query) => $query->where('name', 'like', '%'.$request->string('q').'%'))
                ->orderBy('name')
                ->paginate(min($request->integer('per_page', 25), 100)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json([
            'data' => Supplier::create($request->validate([
                'name' => ['required', 'string', 'max:255'],
                'contact_name' => ['nullable', 'string', 'max:255'],
                'phone' => ['nullable', 'string', 'max:32'],
                'email' => ['nullable', 'email', 'max:255'],
                'address' => ['nullable', 'string', 'max:2000'],
                'tax_id' => ['nullable', 'string', 'max:100'],
            ])),
        ], 201);
    }

    public function update(Request $request, Supplier $supplier): JsonResponse
    {
        $supplier->update($request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'tax_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ]));
        if (! $supplier->is_active) {
            $supplier->portalAccount?->tokens()->delete();
        }

        return response()->json(['data' => $supplier->refresh()]);
    }

    public function invitePortal(Request $request, Supplier $supplier): JsonResponse
    {
        abort_unless($supplier->is_active, 422, 'Activate this supplier before enabling portal access.');

        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:255', Rule::unique('supplier_portal_accounts', 'email')->ignore($supplier->portalAccount?->id)],
            'name' => ['nullable', 'string', 'max:255'],
        ]);
        $email = Str::lower($data['email'] ?? $supplier->email ?? '');
        if ($email === '') {
            return response()->json(['message' => 'Add an email address before inviting this supplier.'], 422);
        }
        if (Supplier::query()->whereKeyNot($supplier->id)->where('email', $email)->exists()) {
            return response()->json(['message' => 'This email address is already used by another supplier.'], 422);
        }

        $token = Str::random(64);
        $account = $supplier->portalAccount()->updateOrCreate(
            ['supplier_id' => $supplier->id],
            [
                'name' => $data['name'] ?? $supplier->contact_name ?? $supplier->name,
                'email' => $email,
                'password' => null,
                'is_active' => true,
                'invitation_token_hash' => hash('sha256', $token),
                'invitation_expires_at' => now()->addDays(7),
            ],
        );
        $account->tokens()->delete();

        return response()->json([
            'data' => [
                'email' => $account->email,
                'invitation_token' => $token,
                'expires_at' => $account->invitation_expires_at,
            ],
        ]);
    }

    public function updatePortal(Request $request, Supplier $supplier): JsonResponse
    {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        $account = $supplier->portalAccount()->firstOrFail();
        $account->update(['is_active' => $data['is_active']]);
        if (! $account->is_active) {
            $account->tokens()->delete();
        }

        return response()->json([
            'data' => $supplier->load('portalAccount:id,supplier_id,email,password,is_active,last_login_at'),
        ]);
    }
}
