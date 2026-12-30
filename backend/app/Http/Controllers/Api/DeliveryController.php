<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeliveryController extends Controller
{
    public function shipments(Request $request): JsonResponse
    {
        $shipments = Sale::query()
            ->with(['customer:id,name,phone', 'addresses', 'rider:id,name'])
            ->whereIn('source', ['marketplace', 'channel'])
            ->whereNotNull('delivery_status')
            ->when(
                $request->user()->role === 'rider',
                fn ($query) => $query->where('rider_id', $request->user()->id),
            )
            ->latest()
            ->paginate(min($request->integer('per_page', 25), 100));

        return response()->json(['data' => $shipments]);
    }

    public function riders(): JsonResponse
    {
        $riders = User::query()
            ->where('role', 'rider')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json(['data' => $riders]);
    }
}
