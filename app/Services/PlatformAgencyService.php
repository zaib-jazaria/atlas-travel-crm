<?php

namespace App\Services;

use App\Mail\UserAccessRequested;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\AgencyRoleProvisioner;
use App\Services\Auth\UserIdentityProtection;
use App\Services\Auth\UserInvitationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PlatformAgencyService
{
    public function __construct(
        private AgencyRoleProvisioner $roles,
        private UserInvitationService $invitations,
        private UserIdentityProtection $identities,
    ) {}

    /** @return array{id: string, invitation: UserAccessRequested} */
    public function create(User $actor, array $profile, string $adminName, string $adminEmail): array
    {
        return DB::transaction(function () use ($actor, $profile, $adminName, $adminEmail): array {
            $this->authorizeWrite($actor);
            $id = (string) Str::uuid();
            $now = now();
            DB::table('AccountBook')->insert([
                ...$profile, 'id' => $id, 'active' => true, 'createdAt' => $now, 'updatedAt' => $now,
            ]);
            $role = $this->roles->provisionInitialAdmin($id);
            $admin = User::forceCreate([
                'id' => (string) Str::uuid(), 'accountBookId' => $id, 'name' => $adminName,
                'email' => $adminEmail, 'passwordHash' => Hash::make(Str::random(64)), 'active' => false,
                'is_platform_owner' => false, 'role' => 'ADMIN',
            ]);
            DB::table('AtlasCompanyMembership')->insert([
                'id' => (string) Str::uuid(), 'accountBookId' => $id, 'userId' => $admin->id,
                'role_id' => $role->id, 'role' => 'ADMIN', 'active' => false, 'createdAt' => $now,
            ]);
            $setupUrl = $this->invitations->issue($admin);
            $this->audit($actor, $id, 'created', ['profile' => $profile, 'administrator_id' => $admin->id]);
            $this->audit($actor, $id, 'invitation_created', ['administrator_id' => $admin->id]);

            return [
                'id' => $id,
                'invitation' => new UserAccessRequested($admin->name, $profile['name'], $role->display_name, $actor->name, $setupUrl, $profile['code']),
            ];
        });
    }

    /** @return array{email: string, invitation: UserAccessRequested} */
    public function resendInvitation(User $actor, string $id, string $administrator): array
    {
        return DB::transaction(function () use ($actor, $id, $administrator): array {
            $this->authorizeWrite($actor);
            $agency = DB::table('AccountBook')->where('id', $id)->lockForUpdate()->firstOrFail();
            $admin = $this->identities->lockForAgencyUpdate($administrator, $id);
            $membership = DB::table('AtlasCompanyMembership')->where('userId', $admin->id)
                ->where('accountBookId', $id)->lockForUpdate()->firstOrFail();
            $role = Role::query()->whereKey($membership->role_id)->where('accountBookId', $id)->where('name', 'ADMIN')->firstOrFail();
            if (! $agency->active) {
                throw ValidationException::withMessages(['invitation' => 'Reactivate this agency before resending an invitation.']);
            }

            $setupUrl = $this->invitations->resend($admin);
            $this->audit($actor, $id, 'invitation_resent', ['administrator_id' => $admin->id]);

            return [
                'email' => $admin->email,
                'invitation' => new UserAccessRequested($admin->name, $agency->name, $role->display_name, $actor->name, $setupUrl, $agency->code),
            ];
        });
    }

    public function updateProfile(User $actor, string $id, array $profile): void
    {
        $this->update($actor, $id, $profile, 'profile_updated');
    }

    public function setActive(User $actor, string $id, bool $active): void
    {
        $this->update($actor, $id, ['active' => $active], $active ? 'reactivated' : 'suspended');
    }

    private function update(User $actor, string $id, array $attributes, string $action): void
    {
        DB::transaction(function () use ($actor, $id, $attributes, $action): void {
            $this->authorizeWrite($actor);
            $agency = DB::table('AccountBook')->where('id', $id)->lockForUpdate()->first();
            abort_unless($agency, 404);
            $changes = [];
            foreach ($attributes as $field => $value) {
                $previous = $field === 'active' ? (bool) $agency->active : $agency->{$field};
                if ($previous !== $value) {
                    $changes[$field] = ['from' => $previous, 'to' => $value];
                }
            }
            if ($changes === []) {
                return;
            }
            DB::table('AccountBook')->where('id', $id)->update([...$attributes, 'updatedAt' => now()]);
            $this->audit($actor, $id, $action, $changes);
        });
    }

    private function authorizeWrite(User $actor): void
    {
        abort_unless($this->identities->lockUser($actor->id)->isPlatformOwner(), 403);
    }

    private function audit(User $actor, string $id, string $action, array $changes): void
    {
        DB::table('platform_agency_audits')->insert([
            'id' => (string) Str::uuid(), 'account_book_id' => $id, 'actor_user_id' => $actor->id,
            'action' => $action, 'changes' => json_encode($changes, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }
}
