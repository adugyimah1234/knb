<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CostCentre;
use App\Models\FiscalPeriod;
use App\Models\AccountingPostingEvent;
use App\Models\AccountingPostingRule;
use App\Models\AccountBudget;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\LedgerAccount;
use App\Services\AccountingJournalService;
use App\Services\AccountingPostingService;
use App\Services\CurrencyService;
use App\Services\FiscalYearService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccountingController extends Controller
{
    private const POSTING_AMOUNTS = [
        'sale_paid' => [
            'payment_cash',
            'payment_mobile_money',
            'payment_card',
            'payment_online',
            'accounts_receivable',
            'sales_subtotal',
            'sales_tax',
            'cost_of_goods_sold',
            'inventory_asset',
            'payment_loyalty_redemption',
        ],
        'payroll_paid' => [
            'payroll_gross',
            'payroll_employee_deductions',
            'payroll_employer_contributions_expense',
            'payroll_employer_contribution_payable',
            'payroll_net_paid',
        ],
        'purchase_receipt' => [
            'inventory_asset',
            'goods_received_not_invoiced',
            'recoverable_purchase_tax',
            'supplier_payment',
            'supplier_debit_note_credit',
        ],
        'sale_return_completed' => [
            'sales_returns',
            'sales_tax_refund',
            'refund_cash',
            'refund_mobile_money',
            'refund_card',
            'refund_loyalty_points',
            'cost_of_goods_sold',
            'inventory_asset',
        ],
        'supplier_bill_approved' => [
            'goods_received_not_invoiced',
            'recoverable_purchase_tax',
            'accounts_payable',
        ],
        'supplier_bill_settled' => [
            'accounts_payable',
            'supplier_payment',
        ],
        'supplier_debit_note_approved' => [
            'accounts_payable',
            'supplier_debit_note_credit',
        ],
        'stock_adjustment_gain' => [
            'inventory_asset',
            'inventory_adjustment_gain',
        ],
        'stock_adjustment_loss' => [
            'inventory_asset',
            'inventory_shrinkage_expense',
        ],
        'inventory_transfer_variance' => [
            'inventory_asset',
            'inventory_shrinkage_expense',
        ],
    ];

    public function accounts(Request $request): JsonResponse
    {
        $request->validate([
            'type' => ['sometimes', Rule::in(['asset', 'liability', 'equity', 'income', 'expense'])],
            'active' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'data' => LedgerAccount::query()
                ->with('parent:id,code,name')
                ->when($request->filled('type'), fn ($query) => $query->where('type', $request->string('type')))
                ->when($request->has('active'), fn ($query) => $query->where('is_active', $request->boolean('active')))
                ->orderBy('code')
                ->paginate(min($request->integer('per_page', 50), 100)),
        ]);
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $data = $request->validate([
            'parent_id' => ['nullable', 'integer', 'exists:ledger_accounts,id'],
            'code' => ['required', 'string', 'max:64', 'unique:ledger_accounts,code'],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(['asset', 'liability', 'equity', 'income', 'expense'])],
            'currency' => ['sometimes', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'is_cash_equivalent' => ['sometimes', 'boolean'],
            'cash_flow_category' => ['sometimes', 'nullable', Rule::in(['operating', 'investing', 'financing'])],
        ]);

        if (($data['is_cash_equivalent'] ?? false) && $data['type'] !== 'asset') {
            throw ValidationException::withMessages([
                'is_cash_equivalent' => ['Only asset accounts can be cash or cash equivalents.'],
            ]);
        }

        $account = LedgerAccount::create([
            ...$data,
            'currency' => $data['currency'] ?? app(CurrencyService::class)->baseCurrency()->code,
            'is_active' => true,
        ]);

        return response()->json(['data' => $account], 201);
    }

    public function updateAccount(Request $request, LedgerAccount $ledgerAccount): JsonResponse
    {
        $data = $request->validate([
            'parent_id' => ['sometimes', 'nullable', 'integer', 'exists:ledger_accounts,id'],
            'code' => ['sometimes', 'required', 'string', 'max:64', Rule::unique('ledger_accounts', 'code')->ignore($ledgerAccount->id)],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'type' => ['sometimes', 'required', Rule::in(['asset', 'liability', 'equity', 'income', 'expense'])],
            'currency' => ['sometimes', 'required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'is_active' => ['sometimes', 'boolean'],
            'is_cash_equivalent' => ['sometimes', 'boolean'],
            'cash_flow_category' => ['sometimes', 'nullable', Rule::in(['operating', 'investing', 'financing'])],
        ]);

        $parentId = $data['parent_id'] ?? null;
        if ($parentId === $ledgerAccount->id) {
            throw ValidationException::withMessages(['parent_id' => ['An account cannot be its own parent.']]);
        }

        $ancestorId = $parentId;
        $visitedAncestors = [];
        while ($ancestorId !== null) {
            if ($ancestorId === $ledgerAccount->id || isset($visitedAncestors[$ancestorId])) {
                throw ValidationException::withMessages(['parent_id' => ['An account cannot be moved beneath one of its descendants.']]);
            }
            $visitedAncestors[$ancestorId] = true;
            $ancestorId = LedgerAccount::query()->whereKey($ancestorId)->value('parent_id');
        }

        $type = $data['type'] ?? $ledgerAccount->type;
        $cashEquivalent = $data['is_cash_equivalent'] ?? $ledgerAccount->is_cash_equivalent;
        if ($cashEquivalent && $type !== 'asset') {
            throw ValidationException::withMessages([
                'is_cash_equivalent' => ['Only asset accounts can be cash or cash equivalents.'],
            ]);
        }

        $ledgerAccount->update($data);

        return response()->json(['data' => $ledgerAccount->refresh()->load('parent:id,code,name')]);
    }

    public function periods(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', Rule::in(['open', 'closed'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'data' => FiscalPeriod::query()
                ->with(['creator:id,name', 'closer:id,name'])
                ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
                ->orderByDesc('starts_on')
                ->paginate(min($request->integer('per_page', 25), 100)),
        ]);
    }

    public function storePeriod(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:fiscal_periods,name'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
        ]);

        $overlap = FiscalPeriod::query()
            ->whereDate('starts_on', '<=', $data['ends_on'])
            ->whereDate('ends_on', '>=', $data['starts_on'])
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages([
                'starts_on' => ['Fiscal periods cannot overlap.'],
            ]);
        }

        $period = FiscalPeriod::create([
            ...$data,
            'status' => 'open',
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['data' => $period], 201);
    }

    public function closePeriod(Request $request, FiscalPeriod $fiscalPeriod, FiscalYearService $fiscalYearService): JsonResponse
    {
        $result = $fiscalYearService->closePeriod($fiscalPeriod, $request->user());

        return response()->json([
            'data' => $result['period'],
            'next_period' => $result['next_period'],
        ]);
    }

    public function openingBalances(
        Request $request,
        FiscalPeriod $fiscalPeriod,
        FiscalYearService $fiscalYearService,
    ): JsonResponse {
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:2', 'max:100'],
            'lines.*.ledger_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
            'lines.*.cost_centre_id' => ['nullable', 'integer', 'exists:cost_centres,id'],
            'lines.*.currency_code' => ['sometimes', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'lines.*.exchange_rate' => ['sometimes', 'numeric', 'gt:0', 'decimal:0,8'],
            'lines.*.debit' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'lines.*.credit' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
        ]);
        $entry = $fiscalYearService->createOpeningBalanceDraft($fiscalPeriod, $data['lines'], $request->user());

        return response()->json(['data' => $entry], $entry->wasRecentlyCreated ? 201 : 200);
    }

    public function yearEndClose(
        Request $request,
        FiscalPeriod $fiscalPeriod,
        FiscalYearService $fiscalYearService,
    ): JsonResponse {
        $data = $request->validate([
            'retained_earnings_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
        ]);
        $entry = $fiscalYearService->createYearEndCloseDraft(
            $fiscalPeriod,
            $data['retained_earnings_account_id'],
            $request->user(),
        );

        return response()->json(['data' => $entry], $entry->wasRecentlyCreated ? 201 : 200);
    }

    public function costCentres(): JsonResponse
    {
        return response()->json([
            'data' => CostCentre::query()
                ->with(['location:id,name,code', 'salesChannel:id,name,code'])
                ->orderBy('code')
                ->paginate(50),
        ]);
    }

    public function storeCostCentre(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'unique:cost_centres,code'],
            'name' => ['required', 'string', 'max:255'],
            'store_location_id' => ['nullable', 'integer', 'exists:store_locations,id'],
            'sales_channel_id' => ['nullable', 'integer', 'exists:sales_channels,id'],
        ]);

        $costCentre = CostCentre::create([...$data, 'is_active' => true]);

        return response()->json(['data' => $costCentre], 201);
    }

    public function journals(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['draft', 'posted'])],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'ledger_account_id' => ['sometimes', 'integer', 'exists:ledger_accounts,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'data' => JournalEntry::query()
                ->with(['fiscalPeriod:id,name', 'creator:id,name', 'poster:id,name', 'lines.account:id,code,name', 'lines.costCentre:id,code,name'])
                ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
                ->when(isset($data['from']), fn ($query) => $query->whereDate('entry_date', '>=', $data['from']))
                ->when(isset($data['to']), fn ($query) => $query->whereDate('entry_date', '<=', $data['to']))
                ->when(isset($data['ledger_account_id']), fn ($query) => $query->whereHas(
                    'lines',
                    fn ($lines) => $lines->where('ledger_account_id', $data['ledger_account_id']),
                ))
                ->latest('entry_date')
                ->latest('id')
                ->paginate(min($request->integer('per_page', 25), 100)),
        ]);
    }

    public function storeJournal(Request $request, AccountingJournalService $journalService): JsonResponse
    {
        $data = $request->validate([
            'fiscal_period_id' => ['required', 'integer', 'exists:fiscal_periods,id'],
            'entry_date' => ['required', 'date'],
            'source_type' => ['nullable', 'string', 'max:255'],
            'source_id' => ['nullable', 'integer', 'min:1'],
            'description' => ['required', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:2', 'max:100'],
            'lines.*.ledger_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
            'lines.*.cost_centre_id' => ['nullable', 'integer', 'exists:cost_centres,id'],
            'lines.*.currency_code' => ['sometimes', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'lines.*.exchange_rate' => ['sometimes', 'numeric', 'gt:0', 'decimal:0,8'],
            'lines.*.debit' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'lines.*.credit' => ['sometimes', 'numeric', 'min:0', 'decimal:0,2'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
        ]);
        $idempotencyKey = $request->header('Idempotency-Key');
        if (in_array($data['source_type'] ?? null, ['opening_balance', 'year_end_close'], true)) {
            throw ValidationException::withMessages([
                'source_type' => ['This source type is reserved for the fiscal-period workflow.'],
            ]);
        }
        if ($idempotencyKey !== null && (strlen($idempotencyKey) > 100 || trim($idempotencyKey) === '')) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => ['The idempotency key must be between 1 and 100 characters.'],
            ]);
        }

        $entry = $journalService->createDraft($data, $request->user(), $idempotencyKey);

        return response()->json(['data' => $entry], $entry->wasRecentlyCreated ? 201 : 200);
    }

    public function postJournal(
        Request $request,
        JournalEntry $journalEntry,
        AccountingJournalService $journalService,
    ): JsonResponse {
        if ($journalEntry->created_by !== null && $journalEntry->created_by === $request->user()->id) {
            throw ValidationException::withMessages([
                'journal_entry' => ['A journal entry must be approved by someone other than its creator.'],
            ]);
        }

        return response()->json(['data' => $journalService->post($journalEntry, $request->user())]);
    }

    public function reverseJournal(
        Request $request,
        JournalEntry $journalEntry,
        AccountingJournalService $journalService,
    ): JsonResponse {
        $data = $request->validate([
            'entry_date' => ['required', 'date'],
        ]);

        return response()->json([
            'data' => $journalService->reverse($journalEntry, $data['entry_date'], $request->user()),
        ], 201);
    }

    public function budgets(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fiscal_period_id' => ['sometimes', 'integer', 'exists:fiscal_periods,id'],
            'ledger_account_id' => ['sometimes', 'integer', 'exists:ledger_accounts,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'data' => AccountBudget::query()
                ->with(['fiscalPeriod:id,name', 'account:id,code,name,type', 'costCentre:id,code,name'])
                ->when(isset($data['fiscal_period_id']), fn ($query) => $query->where('fiscal_period_id', $data['fiscal_period_id']))
                ->when(isset($data['ledger_account_id']), fn ($query) => $query->where('ledger_account_id', $data['ledger_account_id']))
                ->orderBy('fiscal_period_id')
                ->orderBy('ledger_account_id')
                ->paginate(min($request->integer('per_page', 50), 100)),
        ]);
    }

    public function storeBudget(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fiscal_period_id' => ['required', 'integer', 'exists:fiscal_periods,id'],
            'ledger_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
            'cost_centre_id' => ['nullable', 'integer', 'exists:cost_centres,id'],
            'currency_code' => ['sometimes', Rule::in([app(CurrencyService::class)->baseCurrency()->code])],
            'amount' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
        ]);
        $duplicate = AccountBudget::query()
            ->where('fiscal_period_id', $data['fiscal_period_id'])
            ->where('ledger_account_id', $data['ledger_account_id'])
            ->when(
                ($data['cost_centre_id'] ?? null) === null,
                fn ($query) => $query->whereNull('cost_centre_id'),
                fn ($query) => $query->where('cost_centre_id', $data['cost_centre_id']),
            )
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([
                'ledger_account_id' => ['A budget already exists for this account, period, and cost centre.'],
            ]);
        }

        $budget = AccountBudget::create([
            ...$data,
            'currency_code' => $data['currency_code'] ?? app(CurrencyService::class)->baseCurrency()->code,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'data' => $budget->load(['fiscalPeriod:id,name', 'account:id,code,name,type', 'costCentre:id,code,name']),
        ], 201);
    }

    public function budgetVsActual(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fiscal_period_id' => ['required', 'integer', 'exists:fiscal_periods,id'],
            'cost_centre_id' => ['sometimes', 'integer', 'exists:cost_centres,id'],
        ]);
        $period = FiscalPeriod::findOrFail($data['fiscal_period_id']);
        $budgets = AccountBudget::query()
            ->with('account:id,code,name,type')
            ->where('fiscal_period_id', $period->id)
            ->when(isset($data['cost_centre_id']), fn ($query) => $query->where('cost_centre_id', $data['cost_centre_id']))
            ->get()
            ->map(function (AccountBudget $budget) use ($period) {
                $actuals = JournalEntryLine::query()
                    ->where('ledger_account_id', $budget->ledger_account_id)
                    ->whereHas('entry', fn ($query) => $query
                        ->where('status', 'posted')
                        ->whereDate('entry_date', '>=', $period->starts_on->toDateString())
                        ->whereDate('entry_date', '<=', $period->ends_on->toDateString())
                        ->where(fn ($entries) => $entries->whereNull('source_type')->orWhere('source_type', '!=', 'year_end_close')))
                    ->when($budget->cost_centre_id !== null, fn ($query) => $query->where('cost_centre_id', $budget->cost_centre_id))
                    ->get();
                $debit = (float) $actuals->sum('debit_base');
                $credit = (float) $actuals->sum('credit_base');
                $actual = in_array($budget->account->type, ['income', 'liability', 'equity'], true)
                    ? $credit - $debit
                    : $debit - $credit;
                $variance = $actual - (float) $budget->amount;

                return [
                    'ledger_account_id' => $budget->ledger_account_id,
                    'code' => $budget->account->code,
                    'name' => $budget->account->name,
                    'type' => $budget->account->type,
                    'cost_centre_id' => $budget->cost_centre_id,
                    'budget' => $budget->amount,
                    'actual' => number_format($actual, 2, '.', ''),
                    'variance' => number_format($variance, 2, '.', ''),
                ];
            });

        return response()->json([
            'data' => [
                'fiscal_period' => $period->only(['id', 'name', 'starts_on', 'ends_on']),
                'currency_code' => app(CurrencyService::class)->baseCurrency()->code,
                'accounts' => $budgets,
                'budget_total' => number_format((float) $budgets->sum(fn ($row) => (float) $row['budget']), 2, '.', ''),
                'actual_total' => number_format((float) $budgets->sum(fn ($row) => (float) $row['actual']), 2, '.', ''),
            ],
        ]);
    }

    public function trialBalance(Request $request): JsonResponse
    {
        $data = $request->validate(['as_of' => ['sometimes', 'date']]);
        $asOf = $data['as_of'] ?? today()->toDateString();
        $balances = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entries.status', 'posted')
            ->whereDate('journal_entries.entry_date', '<=', $asOf)
            ->select('journal_entry_lines.ledger_account_id')
            ->selectRaw('SUM(journal_entry_lines.debit_base) as debit')
            ->selectRaw('SUM(journal_entry_lines.credit_base) as credit')
            ->groupBy('journal_entry_lines.ledger_account_id')
            ->get()
            ->keyBy('ledger_account_id');
        $accounts = LedgerAccount::query()->orderBy('code')->get()->map(function (LedgerAccount $account) use ($balances) {
            $balance = $balances->get($account->id);
            $debit = round((float) ($balance?->debit ?? 0), 2);
            $credit = round((float) ($balance?->credit ?? 0), 2);

            return [
                'ledger_account_id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'debit' => number_format($debit, 2, '.', ''),
                'credit' => number_format($credit, 2, '.', ''),
                'balance' => number_format($debit - $credit, 2, '.', ''),
            ];
        });

        return response()->json([
            'data' => [
                'as_of' => $asOf,
                'accounts' => $accounts,
                'total_debit' => number_format((float) $accounts->sum(fn ($row) => (float) $row['debit']), 2, '.', ''),
                'total_credit' => number_format((float) $accounts->sum(fn ($row) => (float) $row['credit']), 2, '.', ''),
            ],
        ]);
    }

    public function incomeStatement(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'cost_centre_id' => ['sometimes', 'integer', 'exists:cost_centres,id'],
        ]);
        $from = $data['from'] ?? today()->startOfMonth()->toDateString();
        $to = $data['to'] ?? today()->toDateString();
        $rows = JournalEntryLine::query()
            ->with('account:id,code,name,type')
            ->whereHas('entry', fn ($query) => $query
                ->where('status', 'posted')
                ->whereDate('entry_date', '>=', $from)
                ->whereDate('entry_date', '<=', $to)
                ->where(fn ($entries) => $entries->whereNull('source_type')->orWhere('source_type', '!=', 'year_end_close')))
            ->whereHas('account', fn ($query) => $query->whereIn('type', ['income', 'expense']))
            ->when(isset($data['cost_centre_id']), fn ($query) => $query->where('cost_centre_id', $data['cost_centre_id']))
            ->get()
            ->groupBy('ledger_account_id')
            ->map(function ($lines) {
                $account = $lines->first()->account;
                $debit = round((float) $lines->sum('debit_base'), 2);
                $credit = round((float) $lines->sum('credit_base'), 2);
                $amount = $account->type === 'income' ? $credit - $debit : $debit - $credit;

                return [
                    'ledger_account_id' => $account->id,
                    'code' => $account->code,
                    'name' => $account->name,
                    'type' => $account->type,
                    'amount' => number_format($amount, 2, '.', ''),
                ];
            })
            ->sortBy('code')
            ->values();
        $income = (float) $rows->where('type', 'income')->sum(fn ($row) => (float) $row['amount']);
        $expenses = (float) $rows->where('type', 'expense')->sum(fn ($row) => (float) $row['amount']);

        return response()->json([
            'data' => [
                'from' => $from,
                'to' => $to,
                'income' => number_format($income, 2, '.', ''),
                'expenses' => number_format($expenses, 2, '.', ''),
                'net_income' => number_format($income - $expenses, 2, '.', ''),
                'accounts' => $rows,
            ],
        ]);
    }

    public function balanceSheet(Request $request): JsonResponse
    {
        $data = $request->validate([
            'as_of' => ['sometimes', 'date'],
            'cost_centre_id' => ['sometimes', 'integer', 'exists:cost_centres,id'],
        ]);
        $asOf = $data['as_of'] ?? today()->toDateString();
        $lines = JournalEntryLine::query()
            ->with('account:id,code,name,type')
            ->whereHas('entry', fn ($query) => $query->where('status', 'posted')->whereDate('entry_date', '<=', $asOf))
            ->when(isset($data['cost_centre_id']), fn ($query) => $query->where('cost_centre_id', $data['cost_centre_id']))
            ->get()
            ->groupBy('ledger_account_id');
        $accounts = LedgerAccount::query()
            ->whereIn('type', ['asset', 'liability', 'equity'])
            ->orderBy('code')
            ->get()
            ->map(function (LedgerAccount $account) use ($lines) {
                $accountLines = $lines->get($account->id, collect());
                $debit = (float) $accountLines->sum('debit_base');
                $credit = (float) $accountLines->sum('credit_base');
                $balance = in_array($account->type, ['asset'], true) ? $debit - $credit : $credit - $debit;

                return [
                    'ledger_account_id' => $account->id,
                    'code' => $account->code,
                    'name' => $account->name,
                    'type' => $account->type,
                    'balance' => number_format($balance, 2, '.', ''),
                ];
            });
        $incomeAndExpenses = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_entry_lines.ledger_account_id')
            ->where('journal_entries.status', 'posted')
            ->whereDate('journal_entries.entry_date', '<=', $asOf)
            ->whereIn('ledger_accounts.type', ['income', 'expense'])
            ->when(isset($data['cost_centre_id']), fn ($query) => $query->where('journal_entry_lines.cost_centre_id', $data['cost_centre_id']))
            ->selectRaw("SUM(CASE WHEN ledger_accounts.type = 'income' THEN journal_entry_lines.credit_base - journal_entry_lines.debit_base ELSE journal_entry_lines.debit_base - journal_entry_lines.credit_base END) as current_earnings")
            ->value('current_earnings');
        $assets = (float) $accounts->where('type', 'asset')->sum(fn ($row) => (float) $row['balance']);
        $liabilities = (float) $accounts->where('type', 'liability')->sum(fn ($row) => (float) $row['balance']);
        $equity = (float) $accounts->where('type', 'equity')->sum(fn ($row) => (float) $row['balance']);
        $currentEarnings = (float) ($incomeAndExpenses ?? 0);

        return response()->json([
            'data' => [
                'as_of' => $asOf,
                'assets' => number_format($assets, 2, '.', ''),
                'liabilities' => number_format($liabilities, 2, '.', ''),
                'equity' => number_format($equity, 2, '.', ''),
                'current_earnings' => number_format($currentEarnings, 2, '.', ''),
                'liabilities_and_equity' => number_format($liabilities + $equity + $currentEarnings, 2, '.', ''),
                'accounts' => $accounts,
            ],
        ]);
    }

    public function generalLedger(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ledger_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'cost_centre_id' => ['sometimes', 'integer', 'exists:cost_centres,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $baseQuery = JournalEntryLine::query()
            ->where('ledger_account_id', $data['ledger_account_id'])
            ->when(isset($data['cost_centre_id']), fn ($query) => $query->where('cost_centre_id', $data['cost_centre_id']))
            ->whereHas('entry', fn ($query) => $query
                ->where('status', 'posted')
                ->whereDate('entry_date', '<=', $data['to']));
        $openingLines = (clone $baseQuery)->whereHas(
            'entry',
            fn ($query) => $query->whereDate('entry_date', '<', $data['from']),
        )->get();
        $runningBalance = round((float) $openingLines->sum('debit_base') - (float) $openingLines->sum('credit_base'), 2);
        $entriesQuery = JournalEntryLine::query()
            ->join('journal_entries as journal_headers', 'journal_headers.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entry_lines.ledger_account_id', $data['ledger_account_id'])
            ->where('journal_headers.status', 'posted')
            ->whereDate('journal_headers.entry_date', '>=', $data['from'])
            ->whereDate('journal_headers.entry_date', '<=', $data['to'])
            ->when(isset($data['cost_centre_id']), fn ($query) => $query->where('journal_entry_lines.cost_centre_id', $data['cost_centre_id']))
            ->select('journal_entry_lines.*')
            ->orderBy('journal_headers.entry_date')
            ->orderBy('journal_entry_lines.journal_entry_id')
            ->orderBy('journal_entry_lines.id');
        $perPage = min($request->integer('per_page', 100), 100);
        $pageQuery = clone $entriesQuery;
        $entries = $pageQuery
            ->with('entry:id,entry_number,entry_date,description,source_type,source_id')
            ->paginate($perPage);
        $offset = ($entries->currentPage() - 1) * $perPage;
        $priorPeriodLines = $offset > 0
            ? (clone $entriesQuery)->limit($offset)->get(['journal_entry_lines.debit_base', 'journal_entry_lines.credit_base'])
            : collect();
        $runningBalance += (float) $priorPeriodLines->sum('debit_base') - (float) $priorPeriodLines->sum('credit_base');
        $mappedEntries = $entries->getCollection()
            ->map(function (JournalEntryLine $line) use (&$runningBalance) {
                $runningBalance += (float) $line->debit_base - (float) $line->credit_base;

                return [
                    'journal_entry_id' => $line->journal_entry_id,
                    'entry_number' => $line->entry->entry_number,
                    'entry_date' => $line->entry->entry_date->toDateString(),
                    'description' => $line->description ?? $line->entry->description,
                    'debit' => $line->debit_base,
                    'credit' => $line->credit_base,
                    'balance' => number_format($runningBalance, 2, '.', ''),
                ];
            });
        $entries->setCollection($mappedEntries);

        return response()->json([
            'data' => [
                'opening_balance' => number_format(
                    (float) $openingLines->sum('debit_base') - (float) $openingLines->sum('credit_base'),
                    2,
                    '.',
                    '',
                ),
                'entries' => $entries,
            ],
        ]);
    }

    public function postingRules(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event_key' => ['sometimes', Rule::in(array_keys(self::POSTING_AMOUNTS))],
        ]);

        return response()->json([
            'data' => AccountingPostingRule::query()
                ->with(['account:id,code,name,type', 'costCentre:id,code,name'])
                ->where('event_key', $data['event_key'] ?? 'sale_paid')
                ->orderBy('amount_key')
                ->orderBy('side')
                ->get(),
        ]);
    }

    public function storePostingRule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event_key' => ['sometimes', Rule::in(array_keys(self::POSTING_AMOUNTS))],
            'amount_key' => ['required', Rule::in(array_unique(array_merge(...array_values(self::POSTING_AMOUNTS))))],
            'side' => ['required', Rule::in(['debit', 'credit'])],
            'ledger_account_id' => ['required', 'integer', 'exists:ledger_accounts,id'],
            'cost_centre_id' => ['nullable', 'integer', 'exists:cost_centres,id'],
        ]);
        if (! LedgerAccount::query()->whereKey($data['ledger_account_id'])->where('is_active', true)->exists()) {
            throw ValidationException::withMessages([
                'ledger_account_id' => ['Choose an active ledger account.'],
            ]);
        }
        $eventKey = $data['event_key'] ?? 'sale_paid';
        if (! in_array($data['amount_key'], self::POSTING_AMOUNTS[$eventKey], true)) {
            throw ValidationException::withMessages([
                'amount_key' => ["The amount key is not available for {$eventKey} events."],
            ]);
        }
        if (AccountingPostingRule::query()
            ->where('event_key', $eventKey)
            ->where('amount_key', $data['amount_key'])
            ->where('side', $data['side'])
            ->exists()) {
            throw ValidationException::withMessages([
                'amount_key' => ['A rule already exists for this event amount and posting side.'],
            ]);
        }

        $rule = AccountingPostingRule::create([
            ...$data,
            'event_key' => $eventKey,
            'is_active' => true,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'data' => $rule->load(['account:id,code,name,type', 'costCentre:id,code,name']),
        ], 201);
    }

    public function updatePostingRule(Request $request, AccountingPostingRule $postingRule): JsonResponse
    {
        if (! array_key_exists($postingRule->event_key, self::POSTING_AMOUNTS)) {
            throw ValidationException::withMessages(['posting_rule' => ['This posting rule cannot be changed here.']]);
        }
        $data = $request->validate([
            'ledger_account_id' => ['sometimes', 'integer', 'exists:ledger_accounts,id'],
            'cost_centre_id' => ['sometimes', 'nullable', 'integer', 'exists:cost_centres,id'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['ledger_account_id']) && ! LedgerAccount::query()
            ->whereKey($data['ledger_account_id'])
            ->where('is_active', true)
            ->exists()) {
            throw ValidationException::withMessages([
                'ledger_account_id' => ['Choose an active ledger account.'],
            ]);
        }

        $postingRule->update($data);

        return response()->json([
            'data' => $postingRule->refresh()->load(['account:id,code,name,type', 'costCentre:id,code,name']),
        ]);
    }

    public function postingEvents(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['pending', 'posted'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'data' => AccountingPostingEvent::query()
                ->with('journalEntry:id,entry_number,status,entry_date')
                ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
                ->latest()
                ->paginate(min($request->integer('per_page', 25), 100)),
        ]);
    }

    public function retryPostingEvent(
        AccountingPostingEvent $postingEvent,
        AccountingPostingService $postingService,
    ): JsonResponse {
        return response()->json(['data' => $postingService->retry($postingEvent)]);
    }

    public function cashFlow(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);
        $from = $data['from'] ?? today()->startOfYear()->toDateString();
        $to = $data['to'] ?? today()->toDateString();
        $openingCents = (int) round((float) JournalEntryLine::query()
            ->whereHas('account', fn ($query) => $query->where('is_cash_equivalent', true))
            ->whereHas('entry', fn ($query) => $query
                ->where('status', 'posted')
                ->whereDate('entry_date', '<', $from))
            ->selectRaw('COALESCE(SUM(debit_base - credit_base), 0) as balance')
            ->value('balance') * 100);
        $totals = ['operating' => 0, 'investing' => 0, 'financing' => 0, 'unclassified' => 0];
        $unclassifiedEntries = 0;

        JournalEntry::query()
            ->with(['lines.account:id,type,is_cash_equivalent,cash_flow_category'])
            ->where('status', 'posted')
            ->whereDate('entry_date', '>=', $from)
            ->whereDate('entry_date', '<=', $to)
            ->orderBy('id')
            ->chunk(200, function ($entries) use (&$totals, &$unclassifiedEntries) {
                foreach ($entries as $entry) {
                    $cashLines = $entry->lines->filter(fn ($line) => $line->account?->is_cash_equivalent);
                    $cashMovement = (int) round($cashLines->sum(
                        fn ($line) => ((float) $line->debit_base - (float) $line->credit_base) * 100,
                    ));
                    if ($cashMovement === 0) {
                        continue;
                    }

                    $nonCashLines = $entry->lines
                        ->reject(fn ($line) => $line->account?->is_cash_equivalent)
                        ->filter(fn ($line) => (float) $line->debit_base !== 0.0 || (float) $line->credit_base !== 0.0);
                    $categories = $nonCashLines
                        ->pluck('account.cash_flow_category')
                        ->filter(fn ($category) => is_string($category) && $category !== '')
                        ->unique()
                        ->values();
                    $category = $categories->count() === 1
                        && $nonCashLines->every(fn ($line) => $line->account?->cash_flow_category === $categories->first())
                        ? $categories->first()
                        : 'unclassified';
                    $totals[$category] += $cashMovement;
                    if ($category === 'unclassified') {
                        $unclassifiedEntries++;
                    }
                }
            });

        $netChangeCents = array_sum($totals);
        $money = fn (int $cents) => number_format($cents / 100, 2, '.', '');

        return response()->json([
            'data' => [
                'from' => $from,
                'to' => $to,
                'opening_cash' => $money($openingCents),
                'operating' => $money($totals['operating']),
                'investing' => $money($totals['investing']),
                'financing' => $money($totals['financing']),
                'unclassified' => $money($totals['unclassified']),
                'unclassified_entries' => $unclassifiedEntries,
                'net_change' => $money($netChangeCents),
                'closing_cash' => $money($openingCents + $netChangeCents),
            ],
        ]);
    }
}
