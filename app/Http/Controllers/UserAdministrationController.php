<?php

namespace App\Http\Controllers;

use App\Mail\UserAccessRequested;
use App\Models\AtlasCompanyMembership;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\UserIdentityProtection;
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
        $query = $this->members($companyId);
        if (RecordAccess::restricted($request)) {
            $query->whereKey($request->user()->id);
        }
        if ($search !== '') {
            $query->where(fn (Builder $filter) => $filter->whereLike('name', '%'.$search.'%')->orWhereLike('email', '%'.$search.'%'));
        }
        $records = $query->orderBy('name')->paginate(25)->withQueryString();
        $records->through(fn (User $user): array => $this->present($user));

        return Inertia::render('Settings/AccessIndex', ['section' => 'users', 'search' => $search,
            'canManage' => AdministrationAccess::allows($request, 'users.users.manage'), 'records' => $records]);
    }

    public function show(Request $request, string $user): Response
    {
        $companyId = AdministrationAccess::authorize($request, 'users.users.view');
        $query = $this->members($companyId);
        if (RecordAccess::restricted($request)) {
            $query->whereKey($request->user()->id);
        }

        return Inertia::render('Settings/UserDetails', ['record' => $this->present($query->findOrFail($user))]);
    }

    public function create(Request $request): Response
    {
        return $this->form(null, AdministrationAccess::authorize($request, 'users.users.manage'));
    }

    public function edit(Request $request, string $user): Response
    {
        $companyId = AdministrationAccess::authorize($request, 'users.users.manage');

        return $this->form($this->members($companyId)->findOrFail($user), $companyId);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request);
    }

    public function update(Request $request, string $user): RedirectResponse
    {
        return $this->save($request, $user);
    }

    private function members(string $companyId): Builder
    {
        return User::query()->where('accountBookId', $companyId)->where('is_platform_owner', false)
            ->whereHas('memberships', fn ($query) => $query->where('accountBookId', $companyId))
            ->with(['memberships' => fn ($query) => $query->where('accountBookId', $companyId)->with('assignedRole')]);
    }

    /** @return array<string, mixed> */
    private function present(User $user): array
    {
        $membership = $user->memberships->first();

        return [...$user->only(['id', 'name', 'email']), 'role_id' => $membership?->role_id,
            'assigned_role' => $membership?->assignedRole?->only(['id', 'name', 'display_name']),
            'active' => $user->active && ($membership?->active ?? false)];
    }

    private function form(?User $user, string $companyId): Response
    {
        return Inertia::render('Settings/AccessForm', ['section' => 'users',
            'employees' => $user ? [] : DB::table('AtlasEmployee')->where('accountBookId', $companyId)
                ->whereNull('userId')->whereIn('employmentStatus', ['ACTIVE', 'ON_LEAVE'])
                ->orderBy('employeeNo')->get(['id', 'employeeNo', 'fullName', 'email']),
            'record' => $user ? $this->present($user) : null,
            'roles' => Role::query()->where('accountBookId', $companyId)->orderBy('display_name')->get(['id', 'name', 'display_name']), 'permissions' => []]);
    }

    private function save(Request $request, ?string $id = null): RedirectResponse
    {
        $companyId = AdministrationAccess::authorize($request, 'users.users.manage');
        $existing = $id ? $this->members($companyId)->findOrFail($id) : null;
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
            'email' => ['required', 'email', 'max:255', Rule::unique('User', 'email')->where('accountBookId', $companyId)->ignore($id)],
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')->where('accountBookId', $companyId)],
            'active' => [$existing ? 'required' : 'exclude', 'boolean'],
            'password' => [$existing ? 'nullable' : 'exclude', 'string', Password::min(12), 'confirmed'],
        ], ['role_id.required' => 'Select a role.', 'password.confirmed' => 'The passwords do not match.']);
        $data['active'] = $existing ? $data['active'] : false;
        if (User::query()->where('accountBookId', $companyId)->when($id, fn ($query) => $query->whereKeyNot($id))
            ->whereRaw('LOWER(TRIM(email)) = ?', [$data['email']])->exists()) {
            throw ValidationException::withMessages(['email' => 'This email is already registered in your agency.']);
        }
        DB::transaction(function () use ($companyId, $existing, $data, $request, $employee): void {
            $identities = app(UserIdentityProtection::class);
            $identities->lockCompany($companyId);
            AdministrationAccess::authorize($request, 'users.users.manage');
            $user = $existing ? $identities->lockForAgencyUpdate((string) $existing->id, $companyId) : new User;
            $role = Role::query()->where('accountBookId', $companyId)->findOrFail($data['role_id']);
            if ($existing && $existing->id === $request->user()->id && (! $data['active'] || ! $role->hasPermission('users.users.manage'))) {
                throw ValidationException::withMessages(['role_id' => 'Keep your own membership active with permission to manage users.']);
            }
            if ($existing && $data['active'] && DB::table('AtlasEmployee')->where('accountBookId', $companyId)
                ->where('userId', $user->id)->where('employmentStatus', 'TERMINATED')->exists()) {
                throw ValidationException::withMessages(['active' => 'This membership is linked to an inactive employee.']);
            }
            if ($employee) {
                $selected = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $employee->id)->lockForUpdate()->firstOrFail();
                if ($selected->userId !== null || ! in_array($selected->employmentStatus, ['ACTIVE', 'ON_LEAVE'], true)
                    || $selected->email !== $employee->email || $selected->fullName !== $employee->fullName) {
                    throw ValidationException::withMessages(['employee_id' => 'The employee record changed. Select the employee again.']);
                }
            }
            $shared = $existing && ($user->accountBookId !== $companyId || $user->memberships()->where('accountBookId', '!=', $companyId)->exists());
            if ($shared && ($data['email'] !== $user->email || trim($data['name']) !== $user->name || ! empty($data['password']))) {
                throw ValidationException::withMessages(['email' => 'Shared global identities must update their credentials and profile through their own account.']);
            }
            if (! $shared) {
                $user->name = trim($data['name']);
                $user->email = $data['email'];
                $user->active = $data['active'];
                if (! $existing) {
                    $user->id = (string) Str::uuid();
                    $user->role = AccessPermissions::legacyRole($role->name);
                    $user->accountBookId = $companyId;
                    $user->passwordHash = Hash::make(Str::random(64));
                } elseif (! empty($data['password'])) {
                    $user->passwordHash = Hash::make($data['password']);
                }
                $user->save();
            }
            if ($employee) {
                DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $employee->id)->update(['userId' => $user->id]);
            }
            $membership = AtlasCompanyMembership::query()->where('userId', $user->id)->where('accountBookId', $companyId)->lockForUpdate()->first();
            abort_if($existing && ! $membership, 404);
            $membership ??= new AtlasCompanyMembership;
            $membership->id ??= (string) Str::uuid();
            $membership->userId = $user->id;
            $membership->accountBookId = $companyId;
            $membership->role_id = $role->id;
            $membership->role = AccessPermissions::legacyRole($role->name);
            $membership->active = $data['active'];
            $membership->createdAt ??= now();
            $membership->save();
            if ($existing && ! $data['active'] && $user->accountBookId === $companyId) {
                DB::table('AtlasUserInvitation')->where('userId', $user->id)->whereNull('acceptedAt')->delete();
            }
            if (! $existing) {
                $setupUrl = app(UserInvitationService::class)->issue($user);
                try {
                    Mail::to($user->email)->send(new UserAccessRequested($user->name,
                        (string) DB::table('AccountBook')->where('id', $companyId)->value('name'), $role->display_name,
                        $request->user()->name, $setupUrl, (string) DB::table('AccountBook')->where('id', $companyId)->value('code')));
                } catch (TransportExceptionInterface $exception) {
                    report($exception);
                    throw ValidationException::withMessages(['email' => 'The invitation email could not be sent. Please try again.']);
                }
            }
        });

        return redirect()->route('administration.users.index')->with('success', $existing ? 'Agency membership updated.' : 'Invitation email sent. The account is pending setup.');
    }
}
