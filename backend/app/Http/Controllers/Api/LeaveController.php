<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LeaveController extends Controller
{
    public function types(Request $request): JsonResponse
    {
        $includeInactive = $request->boolean('include_inactive')
            && $request->user()->hasPermission('hr.leave.update');

        return response()->json([
            'data' => LeaveType::query()
                ->when(! $includeInactive, fn ($query) => $query->where('is_active', true))
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function storeType(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:64', 'alpha_dash', 'unique:leave_types,code'],
            'is_paid' => ['sometimes', 'boolean'],
            'annual_days' => ['nullable', 'numeric', 'gte:0', 'max:999.99', 'decimal:0,2'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => LeaveType::create($data)], 201);
    }

    public function updateType(Request $request, LeaveType $leaveType): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'code' => ['sometimes', 'required', 'string', 'max:64', 'alpha_dash', Rule::unique('leave_types', 'code')->ignore($leaveType->id)],
            'is_paid' => ['sometimes', 'boolean'],
            'annual_days' => ['sometimes', 'nullable', 'numeric', 'gte:0', 'max:999.99', 'decimal:0,2'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $leaveType->update($data);

        return response()->json(['data' => $leaveType->refresh()]);
    }

    public function requests(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['pending', 'approved', 'rejected'])],
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $canViewAll = $request->user()->hasPermission('hr.employees.view');

        $requests = LeaveRequest::query()
            ->with(['user:id,name,email', 'leaveType:id,name,code,is_paid', 'reviewer:id,name'])
            ->when(
                ! $canViewAll,
                fn ($query) => $query->where('user_id', $request->user()->id),
                fn ($query) => $query->when(isset($data['user_id']), fn ($items) => $items->where('user_id', $data['user_id'])),
            )
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->when(isset($data['from']), fn ($query) => $query->whereDate('ends_at', '>=', $data['from']))
            ->when(isset($data['to']), fn ($query) => $query->whereDate('starts_at', '<=', $data['to']))
            ->latest('starts_at')
            ->paginate(min($request->integer('per_page', 25), 100));

        return response()->json(['data' => $requests]);
    }

    public function request(Request $request): JsonResponse
    {
        $data = $request->validate([
            'leave_type_id' => ['required', 'integer', 'exists:leave_types,id'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after_or_equal:starts_at'],
            'reason' => ['nullable', 'string', 'max:4000'],
        ]);

        $leaveRequest = DB::transaction(function () use ($data, $request) {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $leaveType = LeaveType::query()
                ->whereKey($data['leave_type_id'])
                ->where('is_active', true)
                ->first();
            if (! $leaveType) {
                throw ValidationException::withMessages([
                    'leave_type_id' => ['Choose an active leave type.'],
                ]);
            }

            $this->assertNoLeaveOverlap($user->id, $data['starts_at'], $data['ends_at']);
            $days = CarbonImmutable::parse($data['starts_at'])
                ->diffInDays(CarbonImmutable::parse($data['ends_at'])) + 1;

            return LeaveRequest::create([
                ...$data,
                'user_id' => $user->id,
                'days' => number_format($days, 2, '.', ''),
                'status' => 'pending',
            ]);
        });

        return response()->json([
            'data' => $leaveRequest->load(['user:id,name,email', 'leaveType:id,name,code,is_paid']),
        ], 201);
    }

    public function review(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
        ]);

        $reviewed = DB::transaction(function () use ($data, $leaveRequest, $request) {
            $user = User::query()->lockForUpdate()->findOrFail($leaveRequest->user_id);
            $locked = LeaveRequest::query()->lockForUpdate()->findOrFail($leaveRequest->id);
            if ($locked->status !== 'pending') {
                throw ValidationException::withMessages([
                    'leave_request' => ['Only pending leave requests can be reviewed.'],
                ]);
            }
            if ($user->is($request->user())) {
                throw ValidationException::withMessages([
                    'leave_request' => ['You cannot approve or reject your own leave request.'],
                ]);
            }
            if ($data['decision'] === 'approved') {
                $this->assertNoLeaveOverlap(
                    $locked->user_id,
                    $locked->starts_at->toDateString(),
                    $locked->ends_at->toDateString(),
                    $locked->id,
                );
            }

            $locked->update([
                'status' => $data['decision'],
                'approved_by' => $request->user()->id,
                'approved_at' => $data['decision'] === 'approved' ? now() : null,
            ]);

            return $locked->refresh();
        });

        return response()->json([
            'data' => $reviewed->load(['user:id,name,email', 'leaveType:id,name,code,is_paid', 'reviewer:id,name']),
        ]);
    }

    private function assertNoLeaveOverlap(
        int $userId,
        string $startsAt,
        string $endsAt,
        ?int $ignoreId = null,
    ): void {
        $overlapExists = LeaveRequest::query()
            ->where('user_id', $userId)
            ->whereIn('status', ['pending', 'approved'])
            ->whereDate('starts_at', '<=', $endsAt)
            ->whereDate('ends_at', '>=', $startsAt)
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists();

        if ($overlapExists) {
            throw ValidationException::withMessages([
                'starts_at' => ['This leave period overlaps a pending or approved request.'],
            ]);
        }
    }
}
