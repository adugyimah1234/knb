<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApplicationModule;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccessControlController extends Controller
{
    public function modules(): JsonResponse
    {
        return response()->json([
            'data' => ApplicationModule::query()
                ->with('permissions:id,module_id,name,slug,action,resource')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function updateModule(Request $request, ApplicationModule $module): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'is_enabled' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ]);

        if ($module->key === 'administration' && ($data['is_enabled'] ?? true) === false) {
            return response()->json(['message' => 'The administration module must remain enabled.'], 422);
        }

        $module->update($data);

        return response()->json(['data' => $module->refresh()]);
    }

    public function permissions(): JsonResponse
    {
        return response()->json([
            'data' => Permission::query()
                ->with('module:id,name,key')
                ->orderBy('module_id')
                ->orderBy('resource')
                ->orderBy('action')
                ->get(),
        ]);
    }

    public function roles(): JsonResponse
    {
        return response()->json([
            'data' => Role::query()
                ->with('permissions:id,name,slug')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function storeRole(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'alpha_dash', 'unique:roles,slug'],
            'description' => ['nullable', 'string'],
        ]);

        return response()->json(['data' => Role::create($data)], 201);
    }

    public function updateRole(Request $request, Role $role): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['sometimes', 'required', 'string', 'max:255', 'alpha_dash', Rule::unique('roles', 'slug')->ignore($role->id)],
            'description' => ['sometimes', 'nullable', 'string'],
        ]);

        $role->update($data);

        return response()->json(['data' => $role->refresh()]);
    }

    public function syncRolePermissions(Request $request, Role $role): JsonResponse
    {
        $data = $request->validate([
            'permission_ids' => ['present', 'array'],
            'permission_ids.*' => ['integer', 'distinct', 'exists:permissions,id'],
        ]);

        $role->permissions()->sync($data['permission_ids']);

        return response()->json([
            'data' => $role->load('permissions:id,name,slug'),
        ]);
    }

    public function syncUserRoles(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'role_ids' => ['present', 'array'],
            'role_ids.*' => ['integer', 'distinct', 'exists:roles,id'],
        ]);

        $user->roles()->sync(
            collect($data['role_ids'])
                ->mapWithKeys(fn (int $roleId) => [$roleId => ['granted_by' => $request->user()->id]])
                ->all(),
        );

        return response()->json(['data' => $user->load('roles:id,name,slug')]);
    }
}
