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

class PermissionAdministrationController extends Controller
{
    public function index(Request $request): Response
    {
        $companyId = AdministrationAccess::authorize($request, 'users.permissions.view');
        $search = mb_substr(trim((string) $request->query('search', '')), 0, 100);
        $query = Permission::query()->where('accountBookId', $companyId)->withCount('roles');
        if ($search !== '') {
            $query->where(fn (Builder $filter) => $filter->whereLike('name', '%'.$search.'%')->orWhereLike('display_name', '%'.$search.'%'));
        }

        return Inertia::render('Settings/AccessIndex', ['section' => 'permissions', 'search' => $search,
            'canManage' => AdministrationAccess::allows($request, 'users.permissions.manage'),
            'records' => $query->orderBy('name')->paginate(25)->withQueryString()]);
    }

    public function create(Request $request): Response
    {
        $companyId = AdministrationAccess::authorize($request, 'users.permissions.manage');

        return $this->form(null, $companyId);
    }

    public function edit(Request $request, string $permission): Response
    {
        $companyId = AdministrationAccess::authorize($request, 'users.permissions.manage');

        return $this->form(Permission::query()->where('accountBookId', $companyId)->findOrFail($permission), $companyId);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request);
    }

    public function update(Request $request, string $permission): RedirectResponse
    {
        return $this->save($request, $permission);
    }

    public function destroy(Request $request, string $permission): RedirectResponse
    {
        $companyId = AdministrationAccess::authorize($request, 'users.permissions.manage');
        DB::transaction(function () use ($companyId, $permission, $request): void {
            app(UserIdentityProtection::class)->lockCompany($companyId);
            AdministrationAccess::authorize($request, 'users.permissions.manage');
            $record = Permission::query()->where('accountBookId', $companyId)->lockForUpdate()->findOrFail($permission);
            abort_if(in_array($record->name, ['users.users.manage', 'users.roles.manage', 'users.permissions.manage'], true), 409, 'Keep agency administration recovery permissions.');
            $record->delete();
        });

        return redirect()->route('administration.permissions.index')->with('success', 'Permission deleted.');
    }

    private function form(?Permission $record, string $companyId): Response
    {
        return Inertia::render('Settings/AccessForm', ['section' => 'permissions',
            'record' => $record ? [...$record->only(['id', 'name', 'display_name', 'description']), 'role_ids' => $record->roles()->pluck('roles.id')] : null,
            'roles' => Role::query()->where('accountBookId', $companyId)->orderBy('display_name')->get(['id', 'name', 'display_name']), 'permissions' => []]);
    }

    private function save(Request $request, ?string $id = null): RedirectResponse
    {
        $companyId = AdministrationAccess::authorize($request, 'users.permissions.manage');
        $record = $id ? Permission::query()->where('accountBookId', $companyId)->findOrFail($id) : null;
        $request->merge(['name' => strtolower(trim((string) $request->input('name')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', 'regex:/^[a-z][a-z0-9.-]*$/', Rule::unique('permissions', 'name')->where('accountBookId', $companyId)->ignore($id)],
            'display_name' => ['required', 'string', 'max:150'], 'description' => ['nullable', 'string', 'max:2000'],
            'role_ids' => ['present', 'array'], 'role_ids.*' => ['integer', 'distinct', Rule::exists('roles', 'id')->where('accountBookId', $companyId)],
        ]);
        if ($record && array_key_exists($record->name, AccessPermissions::all()) && $record->name !== $data['name']) {
            throw ValidationException::withMessages(['name' => 'The key of a built-in permission cannot be changed.']);
        }
        DB::transaction(function () use ($record, $data, $companyId, $request): void {
            app(UserIdentityProtection::class)->lockCompany($companyId);
            AdministrationAccess::authorize($request, 'users.permissions.manage');
            $record = $record ? Permission::query()->where('accountBookId', $companyId)->lockForUpdate()->findOrFail($record->id) : new Permission;
            $record->accountBookId = $companyId;
            $record->fill(collect($data)->except('role_ids')->all())->save();
            $adminIds = Role::query()->where('accountBookId', $companyId)->where('name', 'ADMIN')->pluck('id')->all();
            $record->roles()->sync(array_unique([...$data['role_ids'], ...$adminIds]));
        });

        return redirect()->route('administration.permissions.index')->with('success', $id ? 'Permission updated.' : 'Permission created.');
    }
}
