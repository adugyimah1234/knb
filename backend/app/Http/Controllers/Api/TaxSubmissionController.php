<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\TaxSubmission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TaxSubmissionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', 'string', 'max:32'],
            'provider' => ['sometimes', 'string', 'max:64'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $submissions = TaxSubmission::query()
            ->with('sale:id,sale_number,status,total,currency')
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->when(isset($data['provider']), fn ($query) => $query->where('provider', $data['provider']))
            ->latest()
            ->paginate(min($request->integer('per_page', 25), 100));

        return response()->json(['data' => $submissions]);
    }

    public function draft(Request $request, Sale $sale): JsonResponse
    {
        $data = $request->validate([
            'document_type' => ['sometimes', Rule::in(['invoice', 'credit_note'])],
        ]);
        $documentType = $data['document_type'] ?? 'invoice';

        if (! in_array($sale->status, ['paid', 'partially_refunded', 'refunded'], true)) {
            throw ValidationException::withMessages([
                'sale' => ['Only a paid or refunded sale can be prepared for tax submission.'],
            ]);
        }

        $submission = DB::transaction(function () use ($sale, $documentType) {
            $lockedSale = Sale::query()->with('items')->lockForUpdate()->findOrFail($sale->id);
            $existing = TaxSubmission::query()
                ->where('sale_id', $lockedSale->id)
                ->where('document_type', $documentType)
                ->whereIn('status', ['draft', 'pending', 'submitted', 'accepted'])
                ->latest('id')
                ->lockForUpdate()
                ->first();
            if ($existing) {
                return $existing;
            }

            $payload = [
                'sale_number' => $lockedSale->sale_number,
                'issued_at' => $lockedSale->created_at?->toIso8601String(),
                'currency' => $lockedSale->currency,
                'customer' => [
                    'name' => $lockedSale->customer_name,
                    'phone' => $lockedSale->customer_phone,
                    'email' => $lockedSale->customer_email,
                ],
                'subtotal' => $lockedSale->subtotal,
                'tax_total' => $lockedSale->tax_total,
                'total' => $lockedSale->total,
                'items' => $lockedSale->items->map(fn ($item) => [
                    'product_name' => $item->product_name,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'line_total' => $item->line_total,
                    'tax_total' => $item->tax_total,
                    'tax_breakdown' => $item->tax_breakdown,
                ])->values()->all(),
            ];

            return TaxSubmission::create([
                'sale_id' => $lockedSale->id,
                'provider' => 'gra_evat',
                'document_type' => $documentType,
                'payload' => $payload,
                'status' => 'draft',
                'attempt_count' => 0,
            ]);
        });

        return response()->json(['data' => $submission->load('sale:id,sale_number,status,total,currency')], 201);
    }

    public function submit(TaxSubmission $submission): JsonResponse
    {
        if (! in_array($submission->status, ['draft', 'pending', 'failed'], true)) {
            throw ValidationException::withMessages([
                'submission' => ['Only draft, pending, or failed submissions can be submitted.'],
            ]);
        }

        $submission->update([
            'attempt_count' => $submission->attempt_count + 1,
            'status' => 'blocked',
            'error' => 'GRA E-VAT integration is blocked: official GRA credentials and API specification are not configured.',
        ]);

        return response()->json([
            'data' => $submission->refresh()->load('sale:id,sale_number,status,total,currency'),
        ], 202);
    }
}
