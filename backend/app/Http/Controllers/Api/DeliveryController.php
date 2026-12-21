<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;

class DeliveryController extends Controller
{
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
