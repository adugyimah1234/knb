<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StoreLocation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StoreLocationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'is_active' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $locations = StoreLocation::query()
            ->withCount('productStocks')
            ->when($request->has('is_active'), fn ($query) => $query->where('is_active', $request->boolean('is_active')))
            ->orderByDesc('is_primary')
            ->orderBy('name')
            ->paginate(min($request->integer('per_page', 25), 100));

        return response()->json(['data' => $locations]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:100', 'unique:store_locations,code'],
            'name' => ['required', 'string', 'max:255'],
            'location_type' => ['sometimes', Rule::in(['store', 'warehouse'])],
            'phone' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:2000'],
            'city' => ['nullable', 'string', 'max:100'],
            'region' => ['nullable', 'string', 'max:100'],
            'country' => ['sometimes', 'string', 'size:2'],
            'timezone' => ['sometimes', 'string', 'max:64'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'is_primary' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $location = DB::transaction(function () use ($data) {
            $hasActivePrimary = StoreLocation::query()
                ->where('is_primary', true)
                ->where('is_active', true)
                ->exists();
            $isPrimary = ($data['is_primary'] ?? false) || ! $hasActivePrimary;
            $isActive = $data['is_active'] ?? true;
            if ($isPrimary && ! $isActive) {
                throw ValidationException::withMessages([
                    'is_primary' => ['The primary location must be active.'],
                ]);
            }

            if ($isPrimary) {
                StoreLocation::query()->where('is_primary', true)->update(['is_primary' => false]);
            }

            return StoreLocation::create([
                ...$data,
                'location_type' => $data['location_type'] ?? 'store',
                'country' => strtoupper($data['country'] ?? 'GH'),
                'timezone' => $data['timezone'] ?? 'Africa/Accra',
                'currency' => strtoupper($data['currency'] ?? 'GHS'),
                'is_primary' => $isPrimary,
                'is_active' => $isActive,
            ]);
        });

        return response()->json(['data' => $location], 201);
    }

    public function update(Request $request, StoreLocation $storeLocation): JsonResponse
    {
        $data = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('store_locations', 'code')->ignore($storeLocation->id)],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'location_type' => ['sometimes', Rule::in(['store', 'warehouse'])],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'region' => ['sometimes', 'nullable', 'string', 'max:100'],
            'country' => ['sometimes', 'string', 'size:2'],
            'timezone' => ['sometimes', 'string', 'max:64'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'is_primary' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $location = DB::transaction(function () use ($data, $storeLocation) {
            $lockedLocation = StoreLocation::query()->lockForUpdate()->findOrFail($storeLocation->id);
            $willBeActive = $data['is_active'] ?? $lockedLocation->is_active;
            $willBePrimary = $data['is_primary'] ?? $lockedLocation->is_primary;

            if ($lockedLocation->is_primary && ! $willBeActive && $willBePrimary) {
                throw ValidationException::withMessages([
                    'is_active' => ['Promote another active location before deactivating the primary location.'],
                ]);
            }

            if ($willBePrimary && ! $willBeActive) {
                throw ValidationException::withMessages([
                    'is_primary' => ['The primary location must be active.'],
                ]);
            }

            if ($willBePrimary) {
                StoreLocation::query()
                    ->where('is_primary', true)
                    ->whereKeyNot($lockedLocation->id)
                    ->update(['is_primary' => false]);
            } elseif ($lockedLocation->is_primary) {
                $hasAnotherActivePrimary = StoreLocation::query()
                    ->where('is_primary', true)
                    ->where('is_active', true)
                    ->whereKeyNot($lockedLocation->id)
                    ->exists();
                if (! $hasAnotherActivePrimary) {
                    throw ValidationException::withMessages([
                        'is_primary' => ['Promote another active location before changing the primary location.'],
                    ]);
                }
            }

            $lockedLocation->update([
                ...$data,
                'country' => isset($data['country']) ? strtoupper($data['country']) : $lockedLocation->country,
                'currency' => isset($data['currency']) ? strtoupper($data['currency']) : $lockedLocation->currency,
            ]);

            return $lockedLocation->refresh();
        });

        return response()->json(['data' => $location]);
    }
}
