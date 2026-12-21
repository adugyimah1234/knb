<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JournalEntry;
use App\Models\JournalEntryAttachment;
use App\Models\RecurringJournal;
use App\Services\RecurringJournalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

class AccountingJournalWorkflowController extends Controller
{
    public function recurringJournals(Request $request): JsonResponse
    {
        $request->validate([
            'active' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'data' => RecurringJournal::query()
                ->with(['lines.account:id,code,name', 'lines.costCentre:id,code,name', 'creator:id,name'])
                ->when($request->has('active'), fn ($query) => $query->where('is_active', $request->boolean('active')))
                ->orderBy('next_run_on')
                ->paginate(min($request->integer('per_page', 25), 100)),
        ]);
    }

    public function storeRecurringJournal(Request $request, RecurringJournalService $recurringJournalService): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:2000'],
            'frequency' => ['required', Rule::in(['monthly', 'quarterly', 'annually'])],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'lines' => ['required', 'array', 'min:2', 'max:100'],
            'lines.*.ledger_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
            'lines.*.cost_centre_id' => ['nullable', 'integer', 'exists:cost_centres,id'],
            'lines.*.currency_code' => ['sometimes', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'lines.*.exchange_rate' => ['sometimes', 'numeric', 'gt:0', 'decimal:0,8'],
            'lines.*.debit' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'lines.*.credit' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json(['data' => $recurringJournalService->create($data, $request->user())], 201);
    }

    public function generateRecurringJournal(
        Request $request,
        RecurringJournal $recurringJournal,
        RecurringJournalService $recurringJournalService,
    ): JsonResponse {
        return response()->json([
            'data' => $recurringJournalService->generateNext($recurringJournal, $request->user()),
        ], 201);
    }

    public function updateRecurringJournal(
        Request $request,
        RecurringJournal $recurringJournal,
        RecurringJournalService $recurringJournalService,
    ): JsonResponse {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);

        return response()->json([
            'data' => $recurringJournalService->updateActive($recurringJournal, $data['is_active']),
        ]);
    }

    public function attachments(Request $request, JournalEntry $journalEntry): JsonResponse
    {
        $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return response()->json([
            'data' => $journalEntry->attachments()
                ->with('uploader:id,name')
                ->latest('id')
                ->paginate(min($request->integer('per_page', 25), 100))
                ->through(fn (JournalEntryAttachment $attachment) => $this->presentAttachment($attachment)),
        ]);
    }

    public function storeAttachment(Request $request, JournalEntry $journalEntry): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:10240'],
        ]);
        $file = $data['file'];
        $extension = $file->extension();
        $fileName = Str::uuid()->toString().($extension ? '.'.$extension : '');
        $storagePath = 'journal-attachments/'.$journalEntry->id.'/'.$fileName;
        $attachment = JournalEntryAttachment::create([
            'journal_entry_id' => $journalEntry->id,
            'original_name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255),
            'storage_path' => $storagePath,
            'mime_type' => $file->getMimeType() ?: $file->getClientMimeType(),
            'size_bytes' => $file->getSize(),
            'uploaded_by' => $request->user()->id,
        ]);
        $storedPath = $file->storeAs(dirname($storagePath), $fileName, 'private');
        if ($storedPath !== $storagePath) {
            $attachment->delete();
            throw new RuntimeException('The journal attachment could not be stored securely.');
        }

        return response()->json([
            'data' => $this->presentAttachment($attachment->load('uploader:id,name')),
        ], 201);
    }

    public function downloadAttachment(JournalEntry $journalEntry, int $attachmentId)
    {
        $attachment = $journalEntry->attachments()->findOrFail($attachmentId);
        $disk = Storage::disk('private');
        if (! $disk->exists($attachment->storage_path)) {
            abort(404, 'Journal attachment not found.');
        }

        return $disk->download($attachment->storage_path, $attachment->original_name);
    }

    private function presentAttachment(JournalEntryAttachment $attachment): array
    {
        return [
            'id' => $attachment->id,
            'journal_entry_id' => $attachment->journal_entry_id,
            'original_name' => $attachment->original_name,
            'mime_type' => $attachment->mime_type,
            'size_bytes' => $attachment->size_bytes,
            'uploaded_by' => $attachment->uploaded_by,
            'uploader' => $attachment->uploader
                ? ['id' => $attachment->uploader->id, 'name' => $attachment->uploader->name]
                : null,
            'created_at' => $attachment->created_at,
        ];
    }
}
