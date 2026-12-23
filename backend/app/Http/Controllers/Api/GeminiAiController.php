<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\GeminiAiException;
use App\Services\GeminiAiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GeminiAiController extends Controller
{
    public function generateProductImage(Request $request, Product $product, GeminiAiService $gemini): JsonResponse
    {
        $data = $request->validate([
            'brief' => ['nullable', 'string', 'max:400'],
        ]);

        try {
            return response()->json(['data' => $gemini->generateProductImage($product, trim($data['brief'] ?? ''))]);
        } catch (GeminiAiException $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        }
    }

    public function askReports(Request $request, GeminiAiService $gemini): JsonResponse
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'min:2', 'max:1000'],
            'history' => ['sometimes', 'array', 'max:8'],
            'history.*.role' => ['required', 'in:user,assistant'],
            'history.*.content' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $answer = $gemini->answerReportQuestion(trim($data['question']), $data['history'] ?? []);

            return response()->json(['data' => ['answer' => $answer]]);
        } catch (GeminiAiException $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        }
    }
}
