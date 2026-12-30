<?php

namespace App\Services;

use App\Http\Controllers\Api\ReportController;
use App\Models\Product;
use App\Models\ProviderIntegration;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\ConnectionException;

class GeminiAiService
{
    private const API_BASE = 'https://generativelanguage.googleapis.com/v1beta/models/';
    private const INTERACTIONS_API_URL = 'https://generativelanguage.googleapis.com/v1beta/interactions';
    private const DEFAULT_TEXT_MODEL = 'gemini-3.5-flash-lite';
    private const DEFAULT_IMAGE_MODEL = 'gemini-nano-banana-3';

    public function generateProductImage(Product $product, string $brief): array
    {
        $integration = $this->integration();
        $model = $integration->configuration['image_model'] ?? self::DEFAULT_IMAGE_MODEL;
        $facts = array_filter([
            'Product' => $product->name,
            'SKU' => $product->sku,
            'Brand' => $product->brand?->name,
            'Category' => $product->primaryCategory?->name ?? $product->category,
            'Description' => $product->description,
        ]);
        $prompt = 'Create one polished, photorealistic studio product photograph suitable for a professional retail listing. '
            .'Use the supplied product facts as guidance, do not add text, labels, logos, packaging claims, or extra objects, '
            .'and do not imply details that are not given. Return only the image. Product facts: '
            .json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            .($brief !== '' ? "\nImage direction: {$brief}" : '');

        $response = $this->createInteraction($integration, [
            'model' => $model,
            'input' => $prompt,
        ]);

        $outputImage = data_get($response, 'output_image', data_get($response, 'outputImage'));
        $encoded = data_get($outputImage, 'data');
        $mimeType = data_get($outputImage, 'mime_type', data_get($outputImage, 'mimeType'));
        if (is_string($encoded)
            && strlen($encoded) <= 16_000_000
            && in_array($mimeType, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            $decoded = base64_decode($encoded, true);
            $actualMimeType = $decoded === false ? false : (new \finfo(FILEINFO_MIME_TYPE))->buffer($decoded);
            if ($decoded !== false && strlen($decoded) <= 12_000_000 && $actualMimeType === $mimeType) {
                return ['mime_type' => $mimeType, 'data' => $encoded];
            }
        }

        throw new GeminiAiException('Gemini did not return a supported product image. Check that the selected model supports image generation and try again.');
    }

    public function answerReportQuestion(string $question, array $history): string
    {
        $integration = $this->integration();
        $model = $integration->configuration['text_model'] ?? self::DEFAULT_TEXT_MODEL;
        $systemInstruction = 'You are RetailPro’s reporting assistant. Answer administrators using only the results returned by the approved report functions. '
            .'Never invent figures, claim to have queried data that was not returned, or reveal credentials, customer contact details, or raw database information. '
            .'If a report does not contain the requested information, say so plainly and suggest a supported report question. '
            .'Interpret dates in the store’s local business context, state the period used, and make the result easy to understand.';
        $contents = [];
        foreach ($history as $message) {
            $contents[] = [
                'role' => $message['role'] === 'assistant' ? 'model' : 'user',
                'parts' => [['text' => $message['content']]],
            ];
        }
        $contents[] = ['role' => 'user', 'parts' => [['text' => $question]]];

        $selection = $this->generateContent($integration, $model, [
            'systemInstruction' => ['parts' => [['text' => $systemInstruction]]],
            'contents' => $contents,
            'tools' => [[
                'functionDeclarations' => [
                    [
                        'name' => 'sales_report',
                        'description' => 'Read the existing sales report for a date range. If no dates are provided, use the current calendar month through today. Includes net sales after refunds, tax, transaction count, average basket, cashier totals, and top products.',
                        'parameters' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'from' => ['type' => 'STRING', 'description' => 'Start date in YYYY-MM-DD format.'],
                                'to' => ['type' => 'STRING', 'description' => 'End date in YYYY-MM-DD format.'],
                            ],
                        ],
                    ],
                    [
                        'name' => 'inventory_alerts',
                        'description' => 'Read current low-stock products and products expiring within 30 days.',
                        'parameters' => ['type' => 'OBJECT', 'properties' => new \stdClass()],
                    ],
                    [
                        'name' => 'combined_report',
                        'description' => 'Read both the sales report for a date range and current inventory alerts. If no dates are provided, use the current calendar month through today.',
                        'parameters' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'from' => ['type' => 'STRING', 'description' => 'Start date in YYYY-MM-DD format.'],
                                'to' => ['type' => 'STRING', 'description' => 'End date in YYYY-MM-DD format.'],
                            ],
                        ],
                    ],
                ],
            ]],
            'toolConfig' => [
                'functionCallingConfig' => [
                    'mode' => 'ANY',
                    'allowedFunctionNames' => ['sales_report', 'inventory_alerts', 'combined_report'],
                ],
            ],
        ]);

        $call = collect(data_get($selection, 'candidates.0.content.parts', []))
            ->first(fn (array $part) => isset($part['functionCall']));
        if (! $call) {
            throw new GeminiAiException('The reporting assistant could not select an available report. Try asking about sales or inventory.');
        }

        $functionCall = $call['functionCall'];
        $name = $functionCall['name'] ?? '';
        $arguments = is_array($functionCall['args'] ?? null) ? $functionCall['args'] : [];
        $reportResult = match ($name) {
            'sales_report' => $this->salesReport($arguments),
            'inventory_alerts' => $this->inventoryReport(),
            'combined_report' => [
                'sales' => $this->salesReport($arguments),
                'inventory' => $this->inventoryReport(),
            ],
            default => throw new GeminiAiException('The reporting assistant requested an unsupported report.'),
        };

        $answer = $this->generateContent($integration, $model, [
            'systemInstruction' => ['parts' => [['text' => $systemInstruction]]],
            'contents' => [
                ...$contents,
                ['role' => 'model', 'parts' => [$functionCall]],
                [
                    'role' => 'user',
                    'parts' => [[
                        'functionResponse' => [
                            'name' => $name,
                            'response' => ['report' => $reportResult],
                        ],
                    ]],
                ],
            ],
        ]);

        $text = collect(data_get($answer, 'candidates.0.content.parts', []))
            ->pluck('text')
            ->filter(fn ($part) => is_string($part) && trim($part) !== '')
            ->implode("\n");

        if (trim($text) === '') {
            throw new GeminiAiException('The reporting assistant returned an empty answer. Please try again.');
        }

        return mb_substr(trim($text), 0, 8000);
    }

    private function salesReport(array $arguments): array
    {
        if (! isset($arguments['from']) && ! isset($arguments['to'])) {
            $today = CarbonImmutable::today();
            $from = $today->startOfMonth()->format('Y-m-d');
            $to = $today->format('Y-m-d');
        } else {
            $from = $this->validatedReportDate($arguments['from'] ?? null, 'from');
            $to = $this->validatedReportDate($arguments['to'] ?? null, 'to');
        }

        if ($from > $to || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 366) {
            throw new GeminiAiException('Choose a report period no longer than one year, with the start date before the end date.');
        }

        $response = app(ReportController::class)->sales(Request::create('/api/reports/sales', 'GET', [
            'from' => $from,
            'to' => $to,
        ]));

        $report = $response->getData(true)['data'];
        $cashierCount = count($report['by_cashier']);
        $report['by_cashier'] = array_slice($report['by_cashier'], 0, 50);
        $report['cashier_rows_omitted'] = max(0, $cashierCount - 50);
        $report['top_products'] = array_map(function (array $product) {
            unset($product['image']);

            return $product;
        }, $report['top_products']);

        return $report;
    }

    private function validatedReportDate(mixed $value, string $field): string
    {
        if (! is_string($value) || ! preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value)) {
            throw new GeminiAiException("The selected report {$field} date is invalid.");
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
            if ($date->format('Y-m-d') !== $value) {
                throw new GeminiAiException("The selected report {$field} date is invalid.");
            }

            return $date->format('Y-m-d');
        } catch (\Throwable) {
            throw new GeminiAiException("The selected report {$field} date is invalid.");
        }
    }

    private function inventoryReport(): array
    {
        $report = app(ReportController::class)->inventory()->getData(true)['data'];
        $report['low_stock_total'] = count($report['low_stock']);
        $report['expiring_soon_total'] = count($report['expiring_soon']);
        $report['low_stock_omitted'] = max(0, $report['low_stock_total'] - 50);
        $report['expiring_soon_omitted'] = max(0, $report['expiring_soon_total'] - 50);
        foreach (['low_stock', 'expiring_soon'] as $key) {
            $report[$key] = array_map(function (array $product) {
                unset($product['media'], $product['image']);

                return $product;
            }, array_slice($report[$key], 0, 50));
        }

        return $report;
    }

    private function integration(): ProviderIntegration
    {
        $integration = ProviderIntegration::query()
            ->where('driver', 'gemini')
            ->where('is_enabled', true)
            ->where('is_default', true)
            ->first();

        if (! $integration || empty($integration->credentials['api_key'])) {
            throw new GeminiAiException('Configure and enable the Gemini integration in Settings → AI tools first.');
        }

        return $integration;
    }

    private function generateContent(ProviderIntegration $integration, string $model, array $payload): array
    {
        $apiKey = $integration->credentials['api_key'];

        try {
            $response = Http::acceptJson()
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->withOptions(['verify' => app()->environment('production') ? base_path('certs/cacert.pem') : false])
                ->timeout(60)
                ->post(self::API_BASE.rawurlencode($model).':generateContent', $payload);
        } catch (ConnectionException $exception) {
            Log::warning('Gemini API connection failed.', ['integration_id' => $integration->id]);
            throw new GeminiAiException('Could not connect to Gemini. Check the server connection and try again.', previous: $exception);
        }

        if (! $response->successful()) {
            Log::warning('Gemini API request was rejected.', [
                'integration_id' => $integration->id,
                'status' => $response->status(),
            ]);
            if ($response->status() === 429) {
                throw new GeminiAiException('Gemini quota was exceeded or image generation is not enabled for this API tier. Check billing and rate limits in Google AI Studio, then try again.');
            }
            throw new GeminiAiException('Gemini could not complete the request. Check the API key, model, quota, and billing, then try again.');
        }

        return $response->json() ?? [];
    }

    private function createInteraction(ProviderIntegration $integration, array $payload): array
    {
        try {
            $response = Http::acceptJson()
                ->withHeaders([
                    'x-goog-api-key' => $integration->credentials['api_key'],
                    'Api-Revision' => '2026-05-20',
                ])
                ->withOptions(['verify' => app()->environment('production') ? base_path('certs/cacert.pem') : false])
                ->timeout(60)
                ->post(self::INTERACTIONS_API_URL, $payload);
        } catch (ConnectionException $exception) {
            Log::warning('Gemini API connection failed.', ['integration_id' => $integration->id]);
            throw new GeminiAiException('Could not connect to Gemini. Check the server connection and try again.', previous: $exception);
        }

        if (! $response->successful()) {
            Log::warning('Gemini API request was rejected.', [
                'integration_id' => $integration->id,
                'status' => $response->status(),
            ]);
            if ($response->status() === 429) {
                throw new GeminiAiException('The image-generation model is unavailable on the current Gemini API tier. Enable billing or upgrade the API quota in Google AI Studio, then try again.');
            }
            throw new GeminiAiException('Gemini could not complete the request. Check the API key, model, quota, and billing, then try again.');
        }

        return $response->json() ?? [];
    }
}
