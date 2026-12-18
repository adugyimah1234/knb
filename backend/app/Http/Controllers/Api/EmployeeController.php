<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmployeeProfile;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmployeeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'department_id' => ['sometimes', 'integer', 'exists:departments,id'],
            'active_only' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $employees = User::query()
            ->whereHas('employeeProfile')
            ->with(['employeeProfile.department:id,name', 'employeeProfile.storeLocation:id,name', 'employeeProfile.manager:id,name'])
            ->when(isset($data['department_id']), fn ($query) => $query->whereHas(
                'employeeProfile',
                fn ($profile) => $profile->where('department_id', $data['department_id']),
            ))
            ->when($request->boolean('active_only'), fn ($query) => $query
                ->where('is_active', true)
                ->whereHas('employeeProfile', fn ($profile) => $profile->whereNull('termination_date')))
            ->orderBy('name')
            ->paginate(min($request->integer('per_page', 25), 100));

        if (! $request->user()->hasPermission('hr.payroll.view')) {
            $employees->getCollection()->each(fn (User $employee) => $employee->employeeProfile?->makeHidden([
                'base_salary',
                'salary_currency',
                'pay_frequency',
            ]));
        }

        return response()->json(['data' => $employees]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id', 'unique:employee_profiles,user_id'],
            ...$this->profileRules(),
        ]);
        $this->validateDates($data);
        $this->validateManager($data['manager_id'] ?? null, $data['user_id']);
        $data['employment_type'] = $data['employment_type'] ?? 'full_time';
        $data['salary_currency'] = $data['salary_currency'] ?? 'GHS';

        $profile = EmployeeProfile::create($data);

        return response()->json(['data' => $this->withRelations($profile, $request)], 201);
    }

    public function show(Request $request, User $user): JsonResponse
    {
        return response()->json([
            'data' => $this->withRelations($user->employeeProfile()->firstOrFail(), $request),
        ]);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $profile = $user->employeeProfile()->firstOrFail();
        $data = $request->validate($this->profileRules(true, $profile));
        $this->validateDates([...$profile->toArray(), ...$data]);
        $this->validateManager($data['manager_id'] ?? $profile->manager_id, $user->id);

        $profile->update($data);

        return response()->json(['data' => $this->withRelations($profile->refresh(), $request)]);
    }

    private function profileRules(bool $partial = false, ?EmployeeProfile $profile = null): array
    {
        $nullableRules = $partial ? ['sometimes', 'nullable'] : ['nullable'];
        $optionalRules = ['sometimes', 'required'];

        return [
            'department_id' => [...$nullableRules, 'integer', 'exists:departments,id'],
            'store_location_id' => [...$nullableRules, 'integer', 'exists:store_locations,id'],
            'manager_id' => [...$nullableRules, 'integer', 'exists:users,id'],
            'employee_number' => [...$nullableRules, 'string', 'max:64', Rule::unique('employee_profiles', 'employee_number')->ignore($profile?->id)],
            'job_title' => [...$nullableRules, 'string', 'max:255'],
            'employment_type' => [...$optionalRules, Rule::in(['full_time', 'part_time', 'contract', 'temporary', 'casual', 'intern'])],
            'hire_date' => [...$nullableRules, 'date'],
            'termination_date' => [...$nullableRules, 'date'],
            'base_salary' => [...$nullableRules, 'numeric', 'gte:0', 'max:9999999999.99', 'decimal:0,2'],
            'salary_currency' => [...$optionalRules, 'string', 'size:3', 'alpha'],
            'pay_frequency' => [...$nullableRules, 'string', 'max:32'],
            'address' => [...$nullableRules, 'string', 'max:2000'],
            'emergency_contact_name' => [...$nullableRules, 'string', 'max:255'],
            'emergency_contact_phone' => [...$nullableRules, 'string', 'max:32'],
        ];
    }

    private function validateDates(array $data): void
    {
        if (
            ! empty($data['hire_date'])
            && ! empty($data['termination_date'])
            && $data['termination_date'] < $data['hire_date']
        ) {
            throw ValidationException::withMessages([
                'termination_date' => ['The termination date must be on or after the hire date.'],
            ]);
        }
    }

    private function validateManager(?int $managerId, int $userId): void
    {
        if ($managerId !== null && (int) $managerId === (int) $userId) {
            throw ValidationException::withMessages([
                'manager_id' => ['An employee cannot be their own manager.'],
            ]);
        }
    }

    private function withRelations(EmployeeProfile $profile, Request $request): EmployeeProfile
    {
        $profile->load([
            'user:id,name,email,phone,role,is_active',
            'department:id,name',
            'storeLocation:id,name',
            'manager:id,name',
        ]);

        if (! $request->user()->hasPermission('hr.payroll.view')) {
            $profile->makeHidden(['base_salary', 'salary_currency', 'pay_frequency']);
        }

        return $profile;
    }
}
