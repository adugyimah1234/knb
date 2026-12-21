<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\LedgerAccount;
use App\Services\BankStatementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class BankReconciliationController extends Controller
{
    public function accounts(Request $request): JsonResponse
    {
        $request->validate([
            'active' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $accounts = BankAccount::query()
            ->with('ledgerAccount:id,code,name')
            ->when($request->has('active'), fn ($query) => $query->where('is_active', $request->boolean('active')))
            ->orderBy('name')
            ->paginate(min($request->integer('per_page', 25), 100));
        $accounts->getCollection()->transform(fn (BankAccount $account) => $this->presentAccount($account));

        return response()->json(['data' => $accounts]);
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'bank_name' => ['required', 'string', 'max:255'],
            'account_name' => ['required', 'string', 'max:255'],
            'account_number' => ['nullable', 'string', 'max:255'],
            'branch' => ['nullable', 'string', 'max:255'],
            'currency' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'ledger_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
        ]);
        $ledgerAccount = LedgerAccount::query()->findOrFail($data['ledger_account_id']);
        if (! $ledgerAccount->is_active || $ledgerAccount->type !== 'asset' || $ledgerAccount->currency !== $data['currency']) {
            throw ValidationException::withMessages([
                'ledger_account_id' => ['Choose an active asset account with the same currency as the bank account.'],
            ]);
        }

        $account = BankAccount::create([
            ...$data,
            'current_balance' => 0,
            'is_active' => true,
        ])->load('ledgerAccount:id,code,name');

        return response()->json(['data' => $this->presentAccount($account)], 201);
    }

    public function statements(Request $request, BankAccount $bankAccount): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', Rule::in(['imported', 'reconciled'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'data' => $bankAccount->statements()
                ->with(['importer:id,name', 'reconciler:id,name'])
                ->withCount(['lines', 'lines as matched_lines_count' => fn ($query) => $query->whereNotNull('journal_entry_line_id')])
                ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
                ->latest('period_start')
                ->paginate(min($request->integer('per_page', 25), 100)),
        ]);
    }

    public function importStatement(
        Request $request,
        BankAccount $bankAccount,
        BankStatementService $statementService,
    ): JsonResponse {
        $data = $request->validate([
            'statement_reference' => ['required', 'string', 'max:255'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'opening_balance' => ['required', 'numeric', 'decimal:0,2'],
            'closing_balance' => ['required', 'numeric', 'decimal:0,2'],
            'statement_file' => ['required', 'file', 'max:10240', 'extensions:csv,ofx,txt'],
        ]);

        $statement = $statementService->import(
            $bankAccount,
            $data['statement_file'],
            $data,
            $request->user(),
        );

        return response()->json(['data' => $statement], 201);
    }

    public function showStatement(BankStatementImport $statement): JsonResponse
    {
        return response()->json([
            'data' => $statement->load([
                'bankAccount:id,name,currency,ledger_account_id',
                'importer:id,name',
                'reconciler:id,name',
                'lines.journalEntryLine.entry:id,entry_number,entry_date,description,status',
            ]),
        ]);
    }

    public function exportStatement(BankStatementImport $statement)
    {
        $statement->load([
            'bankAccount:id,name,currency',
            'lines.journalEntryLine.entry:id,entry_number,entry_date,description,status',
            'lines.journalEntryLine.account:id,code,name',
        ]);
        $filename = 'bank-statement-'.Str::slug($statement->statement_reference).'.csv';

        return response()->streamDownload(function () use ($statement) {
            $output = fopen('php://output', 'wb');
            fputcsv($output, [
                'transaction_date',
                'amount',
                'currency',
                'reference',
                'description',
                'match_status',
                'journal_entry_number',
                'journal_entry_date',
                'ledger_account_code',
                'ledger_account_name',
            ]);
            foreach ($statement->lines as $line) {
                $journalLine = $line->journalEntryLine;
                fputcsv($output, [
                    $line->transaction_date->toDateString(),
                    $line->amount,
                    $statement->bankAccount->currency,
                    $this->spreadsheetSafeText($line->reference),
                    $this->spreadsheetSafeText($line->description),
                    $journalLine ? 'matched' : 'unmatched',
                    $this->spreadsheetSafeText($journalLine?->entry?->entry_number),
                    $journalLine?->entry?->entry_date?->toDateString(),
                    $this->spreadsheetSafeText($journalLine?->account?->code),
                    $this->spreadsheetSafeText($journalLine?->account?->name),
                ], ',', '"', '\\');
            }
            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function matchLine(
        Request $request,
        BankStatementImport $statement,
        BankStatementLine $line,
        BankStatementService $statementService,
    ): JsonResponse {
        $data = $request->validate([
            'journal_entry_line_id' => ['required', 'integer', 'exists:journal_entry_lines,id'],
        ]);

        return response()->json([
            'data' => $statementService->matchLine($statement, $line, $data['journal_entry_line_id']),
        ]);
    }

    public function reconcile(
        Request $request,
        BankStatementImport $statement,
        BankStatementService $statementService,
    ): JsonResponse {
        return response()->json(['data' => $statementService->reconcile($statement, $request->user())]);
    }

    private function presentAccount(BankAccount $account): array
    {
        $accountNumber = $account->account_number;

        return [
            'id' => $account->id,
            'name' => $account->name,
            'bank_name' => $account->bank_name,
            'account_name' => $account->account_name,
            'account_number_masked' => $accountNumber ? '****'.substr($accountNumber, -4) : null,
            'branch' => $account->branch,
            'currency' => $account->currency,
            'ledger_account_id' => $account->ledger_account_id,
            'ledger_account' => $account->ledgerAccount,
            'current_balance' => $account->current_balance,
            'is_active' => $account->is_active,
            'created_at' => $account->created_at,
            'updated_at' => $account->updated_at,
        ];
    }

    private function spreadsheetSafeText(?string $value): ?string
    {
        if ($value !== null && preg_match('/^[\s]*[=+\-@]/', $value)) {
            return "'".$value;
        }

        return $value;
    }
}
