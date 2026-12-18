<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DepartmentController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Department::query()
                ->with('parent:id,name')
                ->withCount('employees')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:64', 'alpha_dash', 'unique:departments,code'],
            'parent_id' => ['nullable', 'integer', 'exists:departments,id'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['parent_id'])) {
            if (! Department::whereKey($data['parent_id'])->where('is_active', true)->exists()) {
                throw ValidationException::withMessages([
                    'parent_id' => ['The parent department must be active.'],
                ]);
            }
        }

        return response()->json(['data' => Department::create($data)], 201);
    }

    public function update(Request $request, Department $department): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'code' => ['sometimes', 'nullable', 'string', 'max:64', 'alpha_dash', Rule::unique('departments', 'code')->ignore($department->id)],
            'parent_id' => ['sometimes', 'nullable', 'integer', 'exists:departments,id', Rule::notIn([$department->id])],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (isset($data['parent_id'])) {
            if (! Department::whereKey($data['parent_id'])->where('is_active', true)->exists()) {
                throw ValidationException::withMessages([
                    'parent_id' => ['The parent department must be active.'],
                ]);
            }
            if ($this->wouldCreateCycle($department, (int) $data['parent_id'])) {
                throw ValidationException::withMessages([
                    'parent_id' => ['A department cannot be moved under one of its descendants.'],
                ]);
            }
        }

        $department->update($data);

        return response()->json(['data' => $department->refresh()]);
    }

    private function wouldCreateCycle(Department $department, int $parentId): bool
    {
        $ancestor = Department::find($parentId);
        while ($ancestor) {
            if ($ancestor->id === $department->id) {
                return true;
            }
            $ancestor = $ancestor->parent;
        }

        return false;
    }
}
