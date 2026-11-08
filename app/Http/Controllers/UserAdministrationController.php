<?php

namespace App\Http\Controllers;

use App\Mail\UserAccessRequested;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\UserInvitationService;
use App\Support\AccessPermissions;
use App\Support\AdministrationAccess;
use App\Support\RecordAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class UserAdministrationController extends Controller
{
    public function photo(Request $request): HttpResponse
    {
        $user = $request->user();
        $data = $user?->photoData;
        $mimeType = $user?->photoMimeType;

        abort_unless(
            is_string($data)
                && strlen($data) <= 1_400_000
                && is_string($mimeType)
                && in_array($mimeType, ['image/png', 'image/jpeg', 'image/webp'], true)
                && preg_match('/^[A-Za-z0-9+\/]*={0,2}$/D', $data) === 1,
            404,
        );

        $etag = '"'.hash('sha256', $data).'"';
        $headers = [
            'Cache-Control' => 'private, max-age=31536000, immutable',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($request->header('If-None-Match') === $etag) {
            return response('', 304, $headers);
        }

        $decoded = base64_decode($data, true);
        abort_unless(is_string($decoded), 404);

        return response($decoded, 200, [...$headers, 'Content-Type' => $mimeType]);
    }

    public function index(Request $request): Response
    {
        $companyId = AdministrationAccess::authorize($request, 'users.users.view');
        $search = mb_substr(trim((string) $request->query('search', '')), 0, 100);
        $restricted = RecordAccess::restricted($request);
        $query = User::query()->where('accountBookId', $companyId)->with('assignedRole:id,name,display_name')
            ->when($restricted, fn (Builder $users) => $users->whereKey($request->user()->getKey()));
        if ($search !== '') {
            $query->where(fn (Builder $filter) => $filter->whereLike('name', '%'.$search.'%')->orWhereLike('email', '%'.$search.'%'));
        }

        return Inertia::render('Settings/AccessIndex', ['section' => 'users', 'search' => $search, 'canManage' => ! $restricted && AdministrationAccess::allows($request, 'users.users.manage'),
            'records' => $query->orderBy('name')->paginate(25, ['id', 'name', 'email', 'role_id', 'active'])->withQueryString()]);
    }

    public function show(Request $request, string $user): Response
    {
        $companyId = AdministrationAccess::authorize($request, 'users.users.view');
        $record = User::query()->where('accountBookId', $companyId)->with('assignedRole:id,name,display_name')
            ->when(RecordAccess::restricted($request), fn (Builder $users) => $users->whereKey($request->user()->getKey()))
            ->findOrFail($user, ['id', 'name', 'email', 'role_id', 'active']);

        return Inertia::render('Settings/UserDetails', ['record' => $record]);
    }

    public function create(Request $request): Response
    {
        $companyId = AdministrationAccess::authorize($request, 'users.users.manage');

        return $this->form(null, $companyId);
    }

    public function edit(Request $request, string $user): Response
    {
        $companyId = AdministrationAccess::authorize($request, 'users.users.manage');

        return $this->form(User::query()->where('accountBookId', $companyId)->findOrFail($user));
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request);
    }

    public function update(Request $request, string $user): RedirectResponse
    {
        return $this->save($request, $user);
    }

    private function form(?User $user, ?string $companyId = null): Response
    {
        return Inertia::render('Settings/AccessForm', ['section' => 'users',
            'employees' => $user ? [] : DB::table('AtlasEmployee')->where('accountBookId', $companyId)
                ->whereNull('userId')->whereIn('employmentStatus', ['ACTIVE', 'ON_LEAVE'])
                ->orderBy('employeeNo')->get(['id', 'employeeNo', 'fullName', 'email']),
            'record' => $user?->only(['id', 'name', 'email', 'role_id', 'active']),
            'roles' => Role::query()->orderBy('display_name')->get(['id', 'name', 'display_name']), 'permissions' => []]);
    }

    private function save(Request $request, ?string $id = null): RedirectResponse
    {
        $companyId = AdministrationAccess::authorize($request, 'users.users.manage');
        $existing = $id ? User::query()->where('accountBookId', $companyId)->findOrFail($id) : null;
        $employee = null;
        if (! $existing) {
            $request->validate(['employee_id' => ['required', 'string', Rule::exists('AtlasEmployee', 'id')
                ->where('accountBookId', $companyId)->whereNull('userId')->whereIn('employmentStatus', ['ACTIVE', 'ON_LEAVE'])]]);
            $employee = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $request->input('employee_id'))->firstOrFail();
            $request->merge(['name' => $employee->fullName, 'email' => $employee->email]);
        }
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'email' => ['required', 'email', 'max:255', Rule::unique('User', 'email')->ignore($id)],
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')],
            'active' => [$existing ? 'required' : 'exclude', 'boolean'],
            'password' => [$existing ? 'nullable' : 'exclude', 'string', Password::min(12), 'confirmed'],
        ], ['role_id.required' => 'Select a role.', 'password.confirmed' => 'The passwords do not match.']);
        if (! $existing) {
            $data['active'] = false;
        }
        if ($existing && $data['active'] && DB::table('AtlasEmployee')->where('userId', $existing->id)->where('employmentStatus', 'TERMINATED')->exists()) {
            throw ValidationException::withMessages(['active' => 'This user is linked to an inactive employee and cannot be enabled.']);
        }
        $role = Role::query()->findOrFail($data['role_id']);
        if ($id === $request->user()->id && (! $data['active'] || ! $role->hasPermission('users.users.manage'))) {
            throw ValidationException::withMessages(['role_id' => 'Keep your own account active with permission to manage users.']);
        }
        DB::transaction(function () use ($companyId, $existing, $data, $role, $request, $employee): void {
            DB::table('AccountBook')->where('id', $companyId)->lockForUpdate()->firstOrFail();
            if ($employee) {
                $selectedEmployee = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $employee->id)->lockForUpdate()->firstOrFail();
                if ($selectedEmployee->userId !== null || ! in_array($selectedEmployee->employmentStatus, ['ACTIVE', 'ON_LEAVE'], true)
                    || $selectedEmployee->fullName !== $employee->fullName || $selectedEmployee->email !== $employee->email) {
                    throw ValidationException::withMessages(['employee_id' => 'The employee record changed. Please select the employee again.']);
                }
            }
            $user = $existing ?? new User;
            $user->id = $existing?->id ?? (string) Str::uuid();
            $user->name = trim($data['name']);
            $user->email = $data['email'];
            $user->role_id = $role->id;
            $user->role = AccessPermissions::legacyRole($role->name);
            $user->accountBookId = $companyId;
            $user->active = $data['active'];
            if (! $existing) {
                $user->passwordHash = Hash::make(Str::random(64));
            } elseif (! empty($data['password'])) {
                $user->passwordHash = Hash::make($data['password']);
            }
            $user->save();
            if ($employee) {
                DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $employee->id)->update(['userId' => $user->id]);
            }
            $membership = DB::table('AtlasCompanyMembership')->where('userId', $user->id)->where('accountBookId', $companyId)->first(['id']);
            $values = ['role' => AccessPermissions::legacyRole($role->name), 'active' => $data['active']];
            if ($membership) {
                DB::table('AtlasCompanyMembership')->where('id', $membership->id)->update($values);
            } else {
                DB::table('AtlasCompanyMembership')->insert(['id' => (string) Str::uuid(), 'userId' => $user->id,
                    'accountBookId' => $companyId, ...$values, 'createdAt' => now()]);
            }
            if (! $existing) {
                $setupUrl = app(UserInvitationService::class)->issue($user);
                $companyName = (string) DB::table('AccountBook')->where('id', $companyId)->value('name');
                try {
                    Mail::to($user->email)->send(new UserAccessRequested(
                        $user->name, $companyName, $role->display_name, $request->user()->name, $setupUrl,
                    ));
                } catch (TransportExceptionInterface $exception) {
                    report($exception);
                    throw ValidationException::withMessages(['email' => 'The invitation email could not be sent. Please try again or contact your administrator.']);
                }
            }
        });

        return redirect()->route('administration.users.index')->with('success', $existing ? 'User updated.' : 'Invitation email sent. The account is pending setup.');
    }
}
