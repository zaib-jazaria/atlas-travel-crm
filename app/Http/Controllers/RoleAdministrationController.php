<?php

namespace App\Http\Controllers;

use App\Models\Permission;
use App\Models\Role;
use App\Services\Auth\UserIdentityProtection;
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

class RoleAdministrationController extends Controller
{
    public function index(Request $request): Response
    {
        $companyId = AdministrationAccess::authorize($request, 'users.roles.view');
        $search = mb_substr(trim((string) $request->query('search', '')), 0, 100);
        $query = Role::query()->where('accountBookId', $companyId)->withCount(['users', 'permissions']);
        if ($search !== '') {
            $query->where(fn (Builder $filter) => $filter->whereLike('name', '%'.$search.'%')->orWhereLike('display_name', '%'.$search.'%'));
        }

        return Inertia::render('Settings/AccessIndex', ['section' => 'roles', 'search' => $search,
            'canManage' => AdministrationAccess::allows($request, 'users.roles.manage'),
            'records' => $query->orderBy('display_name')->paginate(25)->withQueryString()]);
    }

    public function create(Request $request): Response
    {
        $companyId = AdministrationAccess::authorize($request, 'users.roles.manage');

        return $this->form(null, $companyId);
    }

    public function edit(Request $request, string $role): Response
    {
        $companyId = AdministrationAccess::authorize($request, 'users.roles.manage');

        return $this->form(Role::query()->where('accountBookId', $companyId)->findOrFail($role), $companyId);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request);
    }

    public function update(Request $request, string $role): RedirectResponse
    {
        return $this->save($request, $role);
    }

    public function destroy(Request $request, string $role): RedirectResponse
    {
        $companyId = AdministrationAccess::authorize($request, 'users.roles.manage');
        DB::transaction(function () use ($companyId, $role, $request): void {
            app(UserIdentityProtection::class)->lockCompany($companyId);
            AdministrationAccess::authorize($request, 'users.roles.manage');
            $record = Role::query()->where('accountBookId', $companyId)->lockForUpdate()->findOrFail($role);
            abort_if($record->name === 'ADMIN', 409, 'The agency administrator role must be retained.');
            abort_if($record->users()->exists() || DB::table('User')->where('role_id', $record->id)->exists(), 409, 'Reassign memberships and review legacy identity references before deleting this role.');
            $record->delete();
        });

        return redirect()->route('administration.roles.index')->with('success', 'Role deleted.');
    }

    private function form(?Role $record, string $companyId): Response
    {
        return Inertia::render('Settings/AccessForm', ['section' => 'roles',
            'record' => $record ? [...$record->only(['id', 'name', 'display_name', 'description']), 'permission_ids' => $record->permissions()->pluck('permissions.id')] : null,
            'roles' => [], 'permissions' => Permission::query()->where('accountBookId', $companyId)->orderBy('name')->get(['id', 'name', 'display_name'])]);
    }

    private function save(Request $request, ?string $id = null): RedirectResponse
    {
        $companyId = AdministrationAccess::authorize($request, 'users.roles.manage');
        $record = $id ? Role::query()->where('accountBookId', $companyId)->findOrFail($id) : null;
        $request->merge(['name' => strtoupper(trim((string) $request->input('name')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', 'regex:/^[A-Z][A-Z0-9_]*$/', Rule::unique('roles', 'name')->where('accountBookId', $companyId)->ignore($id)],
            'display_name' => ['required', 'string', 'max:150'], 'description' => ['nullable', 'string', 'max:2000'],
            'permission_ids' => ['present', 'array'], 'permission_ids.*' => ['integer', 'distinct', Rule::exists('permissions', 'id')->where('accountBookId', $companyId)],
        ]);
        if ($record && in_array($record->name, array_keys(AccessPermissions::roles()), true) && $record->name !== $data['name']) {
            throw ValidationException::withMessages(['name' => 'The key of a built-in role cannot be changed.']);
        }
        DB::transaction(function () use ($record, $data, $companyId, $request): void {
            app(UserIdentityProtection::class)->lockCompany($companyId);
            AdministrationAccess::authorize($request, 'users.roles.manage');
            $record = $record ? Role::query()->where('accountBookId', $companyId)->lockForUpdate()->findOrFail($record->id) : new Role;
            $record->accountBookId = $companyId;
            $record->fill(collect($data)->except('permission_ids')->all())->save();
            $assignedIds = $record->name === 'ADMIN' ? Permission::query()->where('accountBookId', $companyId)->pluck('id')->all() : $data['permission_ids'];
            $record->permissions()->sync($assignedIds);
        });

        return redirect()->route('administration.roles.index')->with('success', $id ? 'Role updated.' : 'Role created.');
    }
}
