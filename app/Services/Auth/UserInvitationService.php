<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class UserInvitationService
{
    public function issue(User $user): string
    {
        abort_unless($user->accountBookId !== null && ! $user->active && $user->getAttribute('is_platform_owner') !== true
            && $this->hasAgencyMembership($user), 403, 'An invitation must target a pending agency identity with an assigned role.');

        return $this->writeToken($user, false);
    }

    /** Call inside the transaction holding the company, user and membership locks. */
    public function resend(User $user): string
    {
        $invitation = DB::table('AtlasUserInvitation')->where('userId', $user->id)->lockForUpdate()->first();
        if (! $invitation || $invitation->acceptedAt !== null || $user->active) {
            throw ValidationException::withMessages(['invitation' => 'Only pending or expired invitations for inactive administrators can be resent.']);
        }

        return $this->writeToken($user, true);
    }

    private function writeToken(User $user, bool $replace): string
    {
        $token = bin2hex(random_bytes(32));
        $invitation = ['email' => $user->email, 'tokenHash' => hash('sha256', $token), 'expiresAt' => now()->addHours(48)];
        $query = DB::table('AtlasUserInvitation');
        if ($replace) {
            $query->where('userId', $user->id)->update($invitation);
        } else {
            $query->insert([...$invitation, 'userId' => $user->id, 'acceptedAt' => null, 'createdAt' => now()]);
        }

        $baseUrl = rtrim((string) (config('atlas.public_url') ?: config('app.url')), '/');

        return $baseUrl.route('user-invitations.show', ['token' => $token], false);
    }

    public function recipient(string $token): ?User
    {
        $invitation = $this->invitation($token);
        if (! $invitation) {
            return null;
        }

        $user = User::query()->where('id', $invitation->userId)->where('email', $invitation->email)->where('active', false)
            ->whereIn('accountBookId', DB::table('AccountBook')->where('active', true)->select('id'))->first();

        return $user && $user->getAttribute('is_platform_owner') !== true && $this->hasAgencyMembership($user) ? $user : null;
    }

    public function accept(string $token, string $password): void
    {
        DB::transaction(function () use ($token, $password): void {
            $candidate = $this->invitation($token);
            $candidateUser = $candidate ? User::query()->find($candidate->userId) : null;
            if (! $candidateUser || ! $candidateUser->accountBookId) {
                throw ValidationException::withMessages(['invitation' => 'This invitation has expired or has already been used. Please ask your administrator for a new invitation.']);
            }
            $identities = app(UserIdentityProtection::class);
            $identities->lockCompany((string) $candidateUser->accountBookId);
            $user = $identities->lockUser((string) $candidateUser->id);
            DB::table('AtlasCompanyMembership')->where('userId', $user->id)
                ->where('accountBookId', $user->accountBookId)->lockForUpdate()->first();
            $invitation = $this->invitation($token, true);
            if (! $invitation || $invitation->userId !== $user->id || $user->accountBookId !== $candidateUser->accountBookId || $user->getAttribute('is_platform_owner') === true || $user->active || $user->email !== $invitation->email || ! $this->hasAgencyMembership($user)
                || ! DB::table('AccountBook')->where('id', $user->accountBookId)->where('active', true)->exists()) {
                throw ValidationException::withMessages(['invitation' => 'This invitation has expired or has already been used. Please ask your administrator for a new invitation.']);
            }
            $user->forceFill(['passwordHash' => Hash::make($password), 'active' => true])->save();
            DB::table('AtlasCompanyMembership')->where('userId', $user->id)->where('accountBookId', $user->accountBookId)
                ->update(['active' => true]);
            DB::table('AtlasUserInvitation')->where('userId', $user->id)->update(['acceptedAt' => now()]);
        });
    }

    /** Pending invitations may activate an inactive membership, but cannot invent one or its role. */
    private function hasAgencyMembership(User $user): bool
    {
        return DB::table('AtlasCompanyMembership as membership')->join('roles as role', function ($join): void {
            $join->on('role.id', '=', 'membership.role_id')->on('role.accountBookId', '=', 'membership.accountBookId');
        })->where('membership.userId', $user->id)->where('membership.accountBookId', $user->accountBookId)->exists();
    }

    private function invitation(string $token, bool $lock = false): ?object
    {
        $query = DB::table('AtlasUserInvitation')->where('tokenHash', hash('sha256', $token))->whereNull('acceptedAt');
        if ($lock) {
            $query->lockForUpdate();
        }
        $invitation = $query->first();

        return $invitation && Carbon::parse($invitation->expiresAt)->isFuture() ? $invitation : null;
    }
}
