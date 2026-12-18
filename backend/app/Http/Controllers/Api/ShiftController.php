<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shift;
use App\Models\ShiftAssignment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShiftController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => Shift::query()->withCount('assignments')->orderBy('starts_at')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->shiftRules());
        $data = $this->normalizeShift($data);

        return response()->json(['data' => Shift::create($data)], 201);
    }

    public function update(Request $request, Shift $shift): JsonResponse
    {
        $data = $request->validate($this->shiftRules(true));
        $candidate = $this->normalizeShift([
            'starts_at' => $data['starts_at'] ?? $shift->starts_at,
            'ends_at' => $data['ends_at'] ?? $shift->ends_at,
            'break_minutes' => $data['break_minutes'] ?? $shift->break_minutes,
            ...$data,
        ]);

        if (
            $shift->assignments()->where('status', 'scheduled')->whereDate('date', '>=', today())->exists()
            && (
                $candidate['starts_at'] !== substr((string) $shift->starts_at, 0, 5)
                || $candidate['ends_at'] !== substr((string) $shift->ends_at, 0, 5)
                || $candidate['break_minutes'] !== $shift->break_minutes
                || $candidate['crosses_midnight'] !== $shift->crosses_midnight
            )
        ) {
            throw ValidationException::withMessages([
                'shift' => ['A shift with upcoming scheduled assignments cannot have its times changed.'],
            ]);
        }

        $shift->update($candidate);

        return response()->json(['data' => $shift->refresh()]);
    }

    public function assignments(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'status' => ['sometimes', Rule::in(['scheduled', 'cancelled', 'completed', 'no_show'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $canViewAll = $request->user()->hasPermission('hr.employees.view');
        $from = $data['from'] ?? today()->toDateString();
        $to = $data['to'] ?? today()->addDays(30)->toDateString();
        $assignments = ShiftAssignment::query()
            ->with(['user:id,name,email,role', 'shift:id,name,starts_at,ends_at,break_minutes,crosses_midnight', 'storeLocation:id,name'])
            ->whereBetween('date', [$from, $to])
            ->when(
                ! $canViewAll,
                fn ($query) => $query->where('user_id', $request->user()->id),
                fn ($query) => $query->when(isset($data['user_id']), fn ($items) => $items->where('user_id', $data['user_id'])),
            )
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->orderBy('date')
            ->orderBy('id')
            ->paginate(min($request->integer('per_page', 100), 100));

        return response()->json(['data' => $assignments]);
    }

    public function assign(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'shift_id' => ['required', 'integer', 'exists:shifts,id'],
            'date' => ['required', 'date', 'after_or_equal:today'],
            'store_location_id' => ['nullable', 'integer', 'exists:store_locations,id'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $assignment = DB::transaction(function () use ($data) {
            $user = User::query()->whereKey($data['user_id'])->lockForUpdate()->firstOrFail();
            $shift = Shift::query()->whereKey($data['shift_id'])->lockForUpdate()->firstOrFail();
            if (! $user->is_active) {
                throw ValidationException::withMessages(['user_id' => ['Only active staff can be scheduled.']]);
            }
            if (! $shift->is_active) {
                throw ValidationException::withMessages(['shift_id' => ['Only active shifts can be assigned.']]);
            }
            $this->assertNoOverlap($user->id, $shift, $data['date']);

            return ShiftAssignment::create([...$data, 'status' => 'scheduled']);
        });

        return response()->json([
            'data' => $assignment->load(['user:id,name,email,role', 'shift', 'storeLocation:id,name']),
        ], 201);
    }

    public function updateAssignment(Request $request, ShiftAssignment $shiftAssignment): JsonResponse
    {
        $data = $request->validate([
            'shift_id' => ['sometimes', 'required', 'integer', 'exists:shifts,id'],
            'date' => ['sometimes', 'required', 'date', 'after_or_equal:today'],
            'store_location_id' => ['sometimes', 'nullable', 'integer', 'exists:store_locations,id'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'status' => ['sometimes', Rule::in(['cancelled', 'no_show'])],
        ]);

        $assignment = DB::transaction(function () use ($data, $shiftAssignment) {
            $locked = ShiftAssignment::query()->lockForUpdate()->findOrFail($shiftAssignment->id);
            if ($locked->status !== 'scheduled') {
                throw ValidationException::withMessages([
                    'shift_assignment' => ['Only scheduled assignments can be updated.'],
                ]);
            }
            if (
                (array_key_exists('status', $data) || isset($data['shift_id']) || isset($data['date']))
                && $locked->attendanceRecord()->exists()
            ) {
                throw ValidationException::withMessages([
                    'shift_assignment' => ['An assignment with attendance cannot be cancelled or rescheduled.'],
                ]);
            }
            if (($data['status'] ?? null) === 'no_show' && $locked->date->isFuture()) {
                throw ValidationException::withMessages([
                    'status' => ['A future assignment cannot be marked no-show.'],
                ]);
            }
            if (isset($data['shift_id']) || isset($data['date'])) {
                User::query()->lockForUpdate()->findOrFail($locked->user_id);
                $shift = Shift::query()->whereKey($data['shift_id'] ?? $locked->shift_id)->firstOrFail();
                if (! $shift->is_active) {
                    throw ValidationException::withMessages(['shift_id' => ['Only active shifts can be assigned.']]);
                }
                $this->assertNoOverlap(
                    $locked->user_id,
                    $shift,
                    $data['date'] ?? $locked->date->toDateString(),
                    $locked->id,
                );
            }
            $locked->update($data);

            return $locked->refresh();
        });

        return response()->json([
            'data' => $assignment->load(['user:id,name,email,role', 'shift', 'storeLocation:id,name']),
        ]);
    }

    private function shiftRules(bool $partial = false): array
    {
        $optional = $partial ? 'sometimes' : 'required';

        return [
            'name' => [$optional, 'string', 'max:255'],
            'starts_at' => [$optional, 'date_format:H:i'],
            'ends_at' => [$optional, 'date_format:H:i'],
            'break_minutes' => ['sometimes', 'integer', 'min:0', 'max:1440'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function normalizeShift(array $data): array
    {
        $data['starts_at'] = substr((string) $data['starts_at'], 0, 5);
        $data['ends_at'] = substr((string) $data['ends_at'], 0, 5);
        if ($data['starts_at'] === $data['ends_at']) {
            throw ValidationException::withMessages([
                'ends_at' => ['Shift start and end times must be different.'],
            ]);
        }

        $start = CarbonImmutable::createFromFormat('H:i', $data['starts_at']);
        $end = CarbonImmutable::createFromFormat('H:i', $data['ends_at']);
        $crossesMidnight = $end->lessThan($start);
        $startMinute = ((int) $start->format('H') * 60) + (int) $start->format('i');
        $endMinute = ((int) $end->format('H') * 60) + (int) $end->format('i');
        $durationMinutes = $crossesMidnight
            ? (24 * 60 - $startMinute) + $endMinute
            : $endMinute - $startMinute;
        $data['break_minutes'] = (int) ($data['break_minutes'] ?? 0);
        if ($data['break_minutes'] >= $durationMinutes) {
            throw ValidationException::withMessages([
                'break_minutes' => ['Break time must be shorter than the shift duration.'],
            ]);
        }

        return [...$data, 'crosses_midnight' => $crossesMidnight];
    }

    private function assertNoOverlap(int $userId, Shift $shift, string $date, ?int $ignoreId = null): void
    {
        $candidateStart = CarbonImmutable::parse($date.' '.$shift->starts_at);
        $candidateEnd = CarbonImmutable::parse($date.' '.$shift->ends_at);
        if ($shift->crosses_midnight) {
            $candidateEnd = $candidateEnd->addDay();
        }

        $nearbyAssignments = ShiftAssignment::query()
            ->with('shift')
            ->where('user_id', $userId)
            ->where('status', '!=', 'cancelled')
            ->whereBetween('date', [
                CarbonImmutable::parse($date)->subDay()->toDateString(),
                CarbonImmutable::parse($date)->addDay()->toDateString(),
            ])
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->lockForUpdate()
            ->get();

        foreach ($nearbyAssignments as $assignment) {
            $existingStart = CarbonImmutable::parse($assignment->date->toDateString().' '.$assignment->shift->starts_at);
            $existingEnd = CarbonImmutable::parse($assignment->date->toDateString().' '.$assignment->shift->ends_at);
            if ($assignment->shift->crosses_midnight) {
                $existingEnd = $existingEnd->addDay();
            }
            if ($candidateStart->lessThan($existingEnd) && $existingStart->lessThan($candidateEnd)) {
                throw ValidationException::withMessages([
                    'shift_id' => ['This assignment overlaps another scheduled shift for the employee.'],
                ]);
            }
        }
    }
}
