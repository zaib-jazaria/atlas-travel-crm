<?php

namespace App\Http\Controllers;

use App\Models\Permission;
use App\Models\Role;
use App\Support\AccessPermissions;
use App\Support\AdministrationAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PermissionAdministrationController extends Controller
{
    public function index(Request $request): Response
    {
        AdministrationAccess::authorize($request, 'users.permissions.view');
        $search = mb_substr(trim((string) $request->query('search', '')), 0, 100);
        $query = Permission::query()->withCount('roles');
        if ($search !== '') {
            $query->where(fn (Builder $filter) => $filter->whereLike('name', '%'.$search.'%')->orWhereLike('display_name', '%'.$search.'%'));
        }

        return Inertia::render('Settings/AccessIndex', ['section' => 'permissions', 'search' => $search,
            'records' => $query->orderBy('name')->paginate(25)->withQueryString()]);
    }

    public function create(Request $request): Response
    {
        AdministrationAccess::authorize($request, 'users.permissions.manage');

        return $this->form(null);
    }

    public function edit(Request $request, string $permission): Response
    {
        AdministrationAccess::authorize($request, 'users.permissions.manage');

        return $this->form(Permission::query()->findOrFail($permission));
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request);
    }

    public function update(Request $request, string $permission): RedirectResponse
    {
        return $this->save($request, $permission);
    }

    private function form(?Permission $permission): Response
    {
        return Inertia::render('Settings/AccessForm', ['section' => 'permissions',
            'record' => $permission ? [...$permission->only(['id', 'name', 'display_name', 'description']),
                'role_ids' => $permission->roles()->pluck('roles.id')] : null,
            'roles' => Role::query()->orderBy('display_name')->get(['id', 'name', 'display_name']), 'permissions' => []]);
    }

    private function save(Request $request, ?string $id = null): RedirectResponse
    {
        AdministrationAccess::authorize($request, 'users.permissions.manage');
        $permission = $id ? Permission::query()->findOrFail($id) : null;
        $request->merge(['name' => strtolower(trim((string) $request->input('name')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', 'regex:/^[a-z][a-z0-9.-]*$/', Rule::unique('permissions', 'name')->ignore($id)],
            'display_name' => ['required', 'string', 'max:150'], 'description' => ['nullable', 'string', 'max:2000'],
            'role_ids' => ['present', 'array'], 'role_ids.*' => ['integer', 'distinct', Rule::exists('roles', 'id')],
        ]);
        if ($permission && array_key_exists($permission->name, AccessPermissions::all()) && $permission->name !== $data['name']) {
            throw ValidationException::withMessages(['name' => 'The key of a built-in permission cannot be changed.']);
        }
        DB::transaction(function () use ($permission, $data): void {
            $record = $permission ?? new Permission;
            $record->fill(collect($data)->except('role_ids')->all())->save();
            $adminIds = Role::query()->whereIn('name', ['ADMIN', 'OWNER'])->pluck('id')->all();
            $record->roles()->sync(array_unique([...$data['role_ids'], ...$adminIds]));
        });

        return redirect()->route('administration.permissions.index')->with('success', $permission ? 'Permission updated.' : 'Permission created.');
    }
}
