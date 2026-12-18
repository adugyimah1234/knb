<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\ShiftAssignment;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AttendanceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'status' => ['sometimes', Rule::in(['open', 'completed'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $canViewAll = $request->user()->hasPermission('hr.employees.view');

        $records = AttendanceRecord::query()
            ->with(['user:id,name,email', 'shiftAssignment.shift:id,name', 'storeLocation:id,name'])
            ->when(
                ! $canViewAll,
                fn ($query) => $query->where('user_id', $request->user()->id),
                fn ($query) => $query->when(isset($data['user_id']), fn ($records) => $records->where('user_id', $data['user_id'])),
            )
            ->when(isset($data['from']), fn ($query) => $query->whereDate('clock_in_at', '>=', $data['from']))
            ->when(isset($data['to']), fn ($query) => $query->whereDate('clock_in_at', '<=', $data['to']))
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->latest('clock_in_at')
            ->paginate(min($request->integer('per_page', 25), 100));

        return response()->json(['data' => $records]);
    }

    public function clockIn(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shift_assignment_id' => ['nullable', 'integer', 'exists:shift_assignments,id'],
            'store_location_id' => ['nullable', 'integer', 'exists:store_locations,id'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $userId = $request->user()->id;

        $record = DB::transaction(function () use ($data, $userId) {
            User::query()->lockForUpdate()->findOrFail($userId);
            if (AttendanceRecord::query()->where('user_id', $userId)->whereNull('clock_out_at')->exists()) {
                throw ValidationException::withMessages([
                    'attendance' => ['You already have an open attendance record. Clock out before starting another.'],
                ]);
            }

            $assignment = null;
            if (! empty($data['shift_assignment_id'])) {
                $assignment = ShiftAssignment::query()
                    ->whereKey($data['shift_assignment_id'])
                    ->where('user_id', $userId)
                    ->whereDate('date', today())
                    ->where('status', 'scheduled')
                    ->lockForUpdate()
                    ->first();

                if (! $assignment) {
                    throw ValidationException::withMessages([
                        'shift_assignment_id' => ['Choose a scheduled shift assigned to you for today.'],
                    ]);
                }
                if ($assignment->attendanceRecord()->exists()) {
                    throw ValidationException::withMessages([
                        'shift_assignment_id' => ['Attendance has already been recorded for this shift.'],
                    ]);
                }

                if (
                    isset($data['store_location_id'])
                    && $assignment->store_location_id !== null
                    && (int) $data['store_location_id'] !== (int) $assignment->store_location_id
                ) {
                    throw ValidationException::withMessages([
                        'store_location_id' => ['The location must match your assigned shift.'],
                    ]);
                }
            }

            return AttendanceRecord::create([
                ...$data,
                'user_id' => $userId,
                'store_location_id' => $data['store_location_id'] ?? $assignment?->store_location_id,
                'clock_in_at' => now(),
                'break_minutes' => $assignment?->shift?->break_minutes ?? 0,
                'status' => 'open',
            ]);
        });

        return response()->json([
            'data' => $record->load(['shiftAssignment.shift:id,name', 'storeLocation:id,name']),
        ], 201);
    }

    public function clockOut(Request $request): JsonResponse
    {
        $data = $request->validate([
            'break_minutes' => ['sometimes', 'integer', 'min:0', 'max:1440'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $userId = $request->user()->id;

        $record = DB::transaction(function () use ($data, $userId) {
            User::query()->lockForUpdate()->findOrFail($userId);
            $record = AttendanceRecord::query()
                ->where('user_id', $userId)
                ->whereNull('clock_out_at')
                ->lockForUpdate()
                ->latest('clock_in_at')
                ->first();

            if (! $record) {
                throw ValidationException::withMessages([
                    'attendance' => ['There is no open attendance record to clock out.'],
                ]);
            }

            $clockOutAt = now();
            $breakMinutes = $data['break_minutes'] ?? $record->break_minutes;
            $elapsedMinutes = $record->clock_in_at->diffInSeconds($clockOutAt) / 60;
            if ($breakMinutes > $elapsedMinutes) {
                throw ValidationException::withMessages([
                    'break_minutes' => ['Break time cannot exceed the elapsed attendance time.'],
                ]);
            }
            $record->update([
                'clock_out_at' => $clockOutAt,
                'break_minutes' => $breakMinutes,
                'worked_minutes' => number_format($elapsedMinutes - $breakMinutes, 2, '.', ''),
                'status' => 'completed',
                'note' => $data['note'] ?? $record->note,
            ]);
            if ($record->shift_assignment_id !== null) {
                $assignment = ShiftAssignment::query()
                    ->whereKey($record->shift_assignment_id)
                    ->lockForUpdate()
                    ->first();
                if ($assignment && $assignment->status === 'scheduled') {
                    $assignment->update(['status' => 'completed']);
                }
            }

            return $record->refresh();
        });

        return response()->json(['data' => $record->load(['shiftAssignment.shift:id,name', 'storeLocation:id,name'])]);
    }
}
