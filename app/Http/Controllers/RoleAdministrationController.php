<?php

namespace App\Http\Controllers;

use App\Models\Permission;
use App\Models\Role;
use App\Support\AdministrationAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RoleAdministrationController extends Controller
{
    public function index(Request $request): Response
    {
        AdministrationAccess::authorize($request, 'users.roles.view');
        $search = mb_substr(trim((string) $request->query('search', '')), 0, 100);
        $query = Role::query()->withCount(['users', 'permissions']);
        if ($search !== '') {
            $query->where(fn (Builder $filter) => $filter->whereLike('name', '%'.$search.'%')->orWhereLike('display_name', '%'.$search.'%'));
        }

        return Inertia::render('Settings/AccessIndex', ['section' => 'roles', 'search' => $search,
            'records' => $query->orderBy('display_name')->paginate(25)->withQueryString()]);
    }

    public function create(Request $request): Response
    {
        AdministrationAccess::authorize($request, 'users.roles.manage');

        return $this->form(null);
    }

    public function edit(Request $request, string $role): Response
    {
        AdministrationAccess::authorize($request, 'users.roles.manage');

        return $this->form(Role::query()->findOrFail($role));
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request);
    }

    public function update(Request $request, string $role): RedirectResponse
    {
        return $this->save($request, $role);
    }

    private function form(?Role $role): Response
    {
        return Inertia::render('Settings/AccessForm', ['section' => 'roles',
            'record' => $role ? [...$role->only(['id', 'name', 'display_name', 'description', 'access_profile']),
                'permission_ids' => $role->permissions()->pluck('permissions.id')] : null,
            'roles' => [], 'permissions' => Permission::query()->orderBy('name')->get(['id', 'name', 'display_name'])]);
    }

    private function save(Request $request, ?string $id = null): RedirectResponse
    {
        AdministrationAccess::authorize($request, 'users.roles.manage');
        $role = $id ? Role::query()->findOrFail($id) : null;
        $request->merge(['name' => strtoupper(trim((string) $request->input('name')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', 'regex:/^[A-Z][A-Z0-9_]*$/', Rule::unique('roles', 'name')->ignore($id)],
            'display_name' => ['required', 'string', 'max:150'], 'description' => ['nullable', 'string', 'max:2000'],
            'access_profile' => ['required', Rule::in(['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER'])],
            'permission_ids' => ['present', 'array'], 'permission_ids.*' => ['integer', 'distinct', Rule::exists('permissions', 'id')],
        ]);
        if ($role && in_array($role->name, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER'], true)
            && ($data['name'] !== $role->name || $data['access_profile'] !== $role->name)) {
            throw ValidationException::withMessages(['name' => 'The key and access level of a built-in role cannot be changed.']);
        }
        DB::transaction(function () use ($role, $data): void {
            $record = $role ?? new Role;
            $record->fill(collect($data)->except('permission_ids')->all())->save();
            $permissionIds = in_array($record->name, ['OWNER', 'ADMIN'], true) ? Permission::query()->pluck('id')->all() : $data['permission_ids'];
            $record->permissions()->sync($permissionIds);
            DB::table('User')->where('role_id', $record->id)->update(['role' => $record->access_profile]);
            DB::table('AtlasCompanyMembership')->whereExists(
                DB::table('User as assigned')->selectRaw('1')->where('assigned.role_id', $record->id)
                    ->whereColumn('assigned.id', 'AtlasCompanyMembership.userId')
                    ->whereColumn('assigned.accountBookId', 'AtlasCompanyMembership.accountBookId')
            )->update(['role' => $record->access_profile]);
        });

        return redirect()->route('administration.roles.index')->with('success', $role ? 'Role updated.' : 'Role created.');
    }
}
