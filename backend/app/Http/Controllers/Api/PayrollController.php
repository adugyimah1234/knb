<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmployeeProfile;
use App\Models\PayrollPayout;
use App\Models\PayrollRule;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Services\AccountingPostingService;
use App\Services\CurrencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PayrollController extends Controller
{
    public function rules(): JsonResponse
    {
        return response()->json(['data' => PayrollRule::query()->orderBy('code')->get()]);
    }

    public function storeRule(Request $request): JsonResponse
    {
        $data = $request->validate($this->ruleRules());
        $this->validatePercentage($data['calculation_type'], $data['amount']);
        $rule = PayrollRule::create($data + ['is_active' => true]);

        return response()->json(['data' => $rule], 201);
    }

    public function updateRule(Request $request, PayrollRule $payrollRule): JsonResponse
    {
        $data = $request->validate($this->ruleRules(true, $payrollRule));
        $this->validatePercentage($data['calculation_type'] ?? $payrollRule->calculation_type, $data['amount'] ?? $payrollRule->amount);
        $payrollRule->update($data);

        return response()->json(['data' => $payrollRule->refresh()]);
    }

    public function runs(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['draft', 'approved', 'paid', 'cancelled'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $runs = PayrollRun::query()
            ->with(['creator:id,name', 'approver:id,name', 'payer:id,name'])
            ->withCount('items')
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->latest('pay_date')
            ->paginate(min($request->integer('per_page', 25), 100));

        return response()->json(['data' => $runs]);
    }

    public function show(PayrollRun $payrollRun): JsonResponse
    {
        return response()->json(['data' => $payrollRun->load([
            'creator:id,name',
            'approver:id,name',
            'payer:id,name',
            'items.employeeProfile.user:id,name,email',
            'items.payout',
            'canceller:id,name',
        ])]);
    }

    public function createRun(Request $request, CurrencyService $currencyService): JsonResponse
    {
        $data = $request->validate([
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'pay_date' => ['required', 'date'],
            'frequency' => ['required', Rule::in(['weekly', 'biweekly', 'fortnightly', 'monthly'])],
            'adjustments' => ['sometimes', 'array', 'max:500'],
            'adjustments.*.employee_profile_id' => ['required', 'integer', 'distinct', 'exists:employee_profiles,id'],
            'adjustments.*.earnings' => ['sometimes', 'array', 'max:20'],
            'adjustments.*.earnings.*.name' => ['required', 'string', 'max:100'],
            'adjustments.*.earnings.*.amount' => ['required', 'numeric', 'gte:0', 'max:9999999999.99', 'decimal:0,2'],
            'adjustments.*.deductions' => ['sometimes', 'array', 'max:20'],
            'adjustments.*.deductions.*.name' => ['required', 'string', 'max:100'],
            'adjustments.*.deductions.*.amount' => ['required', 'numeric', 'gte:0', 'max:9999999999.99', 'decimal:0,2'],
        ]);
        $baseCurrency = $currencyService->baseCurrency();
        $periodStart = $data['period_start'];
        $periodEnd = $data['period_end'];
        $payDate = $data['pay_date'];

        return DB::transaction(function () use ($data, $request, $baseCurrency, $periodStart, $periodEnd, $payDate, $currencyService) {
            $duplicate = PayrollRun::query()
                ->where('period_start', $periodStart)
                ->where('period_end', $periodEnd)
                ->where('frequency', $data['frequency'])
                ->where('status', '!=', 'cancelled')
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages([
                    'period_start' => ['A payroll run already exists for this period and frequency.'],
                ]);
            }

            $adjustments = collect($data['adjustments'] ?? [])->keyBy('employee_profile_id');
            $employees = EmployeeProfile::query()
                ->with('user:id,name,email,is_active')
                ->whereNotNull('base_salary')
                ->where(fn ($query) => $query->whereNull('hire_date')->orWhereDate('hire_date', '<=', $periodEnd))
                ->where(fn ($query) => $query->whereNull('termination_date')->orWhereDate('termination_date', '>=', $periodStart))
                ->whereHas('user', fn ($query) => $query->where('is_active', true))
                ->get()
                ->filter(fn (EmployeeProfile $profile) => strtolower($profile->pay_frequency ?? '') === $data['frequency']);

            if ($employees->isEmpty()) {
                throw ValidationException::withMessages([
                    'frequency' => ['No active employees with salary are configured for this pay frequency.'],
                ]);
            }

            $unknownAdjustmentIds = $adjustments->keys()->diff($employees->pluck('id'));
            if ($unknownAdjustmentIds->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'adjustments' => ['Adjustments can only be supplied for employees included in this payroll run.'],
                ]);
            }

            $rules = PayrollRule::query()
                ->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('effective_from')->orWhereDate('effective_from', '<=', $payDate))
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $payDate))
                ->orderBy('id')
                ->get();

            $run = PayrollRun::create([
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'pay_date' => $payDate,
                'frequency' => $data['frequency'],
                'currency_code' => $baseCurrency->code,
                'status' => 'draft',
                'created_by' => $request->user()->id,
            ]);

            foreach ($employees as $employee) {
                $rate = $currencyService->rateToBase($employee->salary_currency, \Illuminate\Support\Carbon::parse($payDate));
                $baseSalary = round((float) $employee->base_salary * $rate, 2);
                $adjustment = $adjustments->get($employee->id, []);
                $earnings = collect($adjustment['earnings'] ?? [])->map(fn (array $line) => [
                    'name' => $line['name'],
                    'amount' => number_format((float) $line['amount'], 2, '.', ''),
                    'source' => 'manual',
                ])->values()->all();
                $gross = round($baseSalary + collect($earnings)->sum(fn (array $line) => (float) $line['amount']), 2);
                $deductions = collect($adjustment['deductions'] ?? [])->map(fn (array $line) => [
                    'name' => $line['name'],
                    'amount' => number_format((float) $line['amount'], 2, '.', ''),
                    'source' => 'manual',
                ])->values()->all();
                $employerContributions = [];

                foreach ($rules as $rule) {
                    $basis = $rule->basis === 'base_salary' ? $baseSalary : $gross;
                    $amount = $rule->calculation_type === 'percentage'
                        ? round($basis * (float) $rule->amount / 100, 2)
                        : (float) $rule->amount;
                    $line = [
                        'code' => $rule->code,
                        'name' => $rule->name,
                        'amount' => number_format($amount, 2, '.', ''),
                        'source' => 'configured_rule',
                    ];
                    if ($rule->category === 'employee_deduction') {
                        $deductions[] = $line;
                    } else {
                        $employerContributions[] = $line;
                    }
                }

                $totalDeductions = round(collect($deductions)->sum(fn (array $line) => (float) $line['amount']), 2);
                if ($totalDeductions > $gross) {
                    throw ValidationException::withMessages([
                        'adjustments' => ["Deductions exceed gross pay for {$employee->employee_number}."],
                    ]);
                }
                $run->items()->create([
                    'employee_profile_id' => $employee->id,
                    'salary_currency' => $employee->salary_currency,
                    'exchange_rate' => number_format($rate, 8, '.', ''),
                    'base_salary' => number_format($baseSalary, 2, '.', ''),
                    'earnings' => $earnings,
                    'gross_pay' => number_format($gross, 2, '.', ''),
                    'deductions' => $deductions,
                    'total_deductions' => number_format($totalDeductions, 2, '.', ''),
                    'employer_contributions' => $employerContributions,
                    'total_employer_contributions' => number_format(
                        collect($employerContributions)->sum(fn (array $line) => (float) $line['amount']),
                        2,
                        '.',
                        '',
                    ),
                    'net_pay' => number_format($gross - $totalDeductions, 2, '.', ''),
                ]);
            }

            return response()->json(['data' => $run->load('items.employeeProfile.user:id,name,email')], 201);
        });
    }

    public function approve(Request $request, PayrollRun $payrollRun): JsonResponse
    {
        $run = DB::transaction(function () use ($request, $payrollRun) {
            $run = PayrollRun::query()->lockForUpdate()->findOrFail($payrollRun->id);
            if ($run->status !== 'draft' || ! $run->items()->exists()) {
                throw ValidationException::withMessages(['run' => ['Only non-empty draft runs can be approved.']]);
            }
            if ($run->created_by === $request->user()->id) {
                throw ValidationException::withMessages(['run' => ['The payroll run creator cannot approve their own run.']]);
            }
            $run->update([
                'status' => 'approved',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);

            return $run->refresh();
        });

        return response()->json(['data' => $run]);
    }

    public function cancel(Request $request, PayrollRun $payrollRun): JsonResponse
    {
        $run = DB::transaction(function () use ($request, $payrollRun) {
            $run = PayrollRun::query()->lockForUpdate()->findOrFail($payrollRun->id);
            if ($run->status !== 'draft') {
                throw ValidationException::withMessages(['run' => ['Only draft payroll runs can be cancelled.']]);
            }
            $run->update([
                'status' => 'cancelled',
                'cancelled_by' => $request->user()->id,
                'cancelled_at' => now(),
            ]);

            return $run->refresh();
        });

        return response()->json(['data' => $run]);
    }

    public function pay(
        Request $request,
        PayrollRun $payrollRun,
        CurrencyService $currencyService,
        AccountingPostingService $postingService,
    ): JsonResponse
    {
        $data = $request->validate([
            'payments' => ['required', 'array', 'min:1', 'max:500'],
            'payments.*.payroll_run_item_id' => ['required', 'integer', 'distinct', 'exists:payroll_run_items,id'],
            'payments.*.method' => ['required', Rule::in(['cash', 'bank_transfer', 'mobile_money', 'card'])],
            'payments.*.reference' => ['nullable', 'string', 'max:255'],
            'payments.*.currency_code' => ['required', 'string', 'size:3', 'alpha', 'uppercase', Rule::exists('currencies', 'code')->where('is_active', true)],
            'payments.*.amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
        ]);

        [$run, $postingEvent] = DB::transaction(function () use ($request, $payrollRun, $data, $currencyService, $postingService) {
            $run = PayrollRun::query()->lockForUpdate()->findOrFail($payrollRun->id);
            if ($run->status !== 'approved') {
                throw ValidationException::withMessages(['run' => ['Only approved runs can be paid.']]);
            }
            $items = $run->items()->lockForUpdate()->get()->keyBy('id');
            if (count($data['payments']) !== $items->count()) {
                throw ValidationException::withMessages(['payments' => ['Provide exactly one payout for every employee in the run.']]);
            }
            $now = now();
            foreach ($data['payments'] as $payment) {
                $item = $items->get($payment['payroll_run_item_id']);
                if (! $item) {
                    throw ValidationException::withMessages(['payments' => ['A payout item does not belong to this payroll run.']]);
                }
                $rate = $currencyService->rateToBase($payment['currency_code'], $now);
                $amountBase = round((float) $payment['amount'] * $rate, 2);
                if ((int) round($amountBase * 100) !== (int) round((float) $item->net_pay * 100)) {
                    throw ValidationException::withMessages([
                        'payments' => ["The converted payout must equal net pay for payroll item {$item->id}."],
                    ]);
                }
                PayrollPayout::create([
                    'payroll_run_item_id' => $item->id,
                    'method' => $payment['method'],
                    'reference' => $payment['reference'] ?? null,
                    'currency_code' => $payment['currency_code'],
                    'exchange_rate' => number_format($rate, 8, '.', ''),
                    'amount' => $payment['amount'],
                    'amount_base' => number_format($amountBase, 2, '.', ''),
                    'paid_by' => $request->user()->id,
                    'paid_at' => $now,
                ]);
            }
            $run->update(['status' => 'paid', 'paid_by' => $request->user()->id, 'paid_at' => $now]);
            $run = $run->refresh();
            $postingEvent = $postingService->recordPaidPayrollRun($run);

            return [$run, $postingEvent];
        });

        return response()->json([
            'data' => $run->load('items.employeeProfile.user:id,name,email', 'items.payout'),
            'meta' => ['accounting_posting_event' => $postingEvent],
        ]);
    }

    private function ruleRules(bool $partial = false, ?PayrollRule $rule = null): array
    {
        $required = $partial ? ['sometimes', 'required'] : ['required'];

        return [
            'code' => [...$required, 'string', 'max:64', Rule::unique('payroll_rules', 'code')->ignore($rule?->id)],
            'name' => [...$required, 'string', 'max:255'],
            'category' => [...$required, Rule::in(['employee_deduction', 'employer_contribution'])],
            'calculation_type' => [...$required, Rule::in(['percentage', 'fixed'])],
            'amount' => [...$required, 'numeric', 'gte:0', 'max:9999999999.9999', 'decimal:0,4'],
            'basis' => ['sometimes', Rule::in(['base_salary', 'gross'])],
            'effective_from' => ['sometimes', 'nullable', 'date'],
            'effective_to' => ['sometimes', 'nullable', 'date', 'after_or_equal:effective_from'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function validatePercentage(string $calculationType, string|int|float $amount): void
    {
        if ($calculationType === 'percentage' && (float) $amount > 100) {
            throw ValidationException::withMessages([
                'amount' => ['Percentage payroll rules cannot exceed 100%.'],
            ]);
        }
    }
}
