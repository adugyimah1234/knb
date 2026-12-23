<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StorefrontAvailability;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebsiteSettingsController extends Controller
{
    public function show(StorefrontAvailability $availability): JsonResponse
    {
        return response()->json(['data' => $this->settings($availability)]);
    }

    public function publicStatus(StorefrontAvailability $availability): JsonResponse
    {
        return response()->json([
            'data' => ['storefront_enabled' => $availability->isEnabled()],
        ]);
    }

    public function update(Request $request, StorefrontAvailability $availability): JsonResponse
    {
        $data = $request->validate([
            'storefront_enabled' => ['required', 'boolean'],
        ]);
        $availability->setEnabled($data['storefront_enabled']);

        return response()->json(['data' => $this->settings($availability)]);
    }

    private function settings(StorefrontAvailability $availability): array
    {
        return ['storefront_enabled' => $availability->isEnabled()];
    }
}
