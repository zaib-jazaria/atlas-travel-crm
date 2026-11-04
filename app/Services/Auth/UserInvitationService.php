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
        $token = bin2hex(random_bytes(32));
        DB::table('AtlasUserInvitation')->insert([
            'userId' => $user->id, 'email' => $user->email, 'tokenHash' => hash('sha256', $token),
            'expiresAt' => now()->addHours(48), 'acceptedAt' => null, 'createdAt' => now(),
        ]);

        $baseUrl = rtrim((string) (config('atlas.public_url') ?: config('app.url')), '/');

        return $baseUrl.route('user-invitations.show', ['token' => $token], false);
    }

    public function recipient(string $token): ?User
    {
        $invitation = $this->invitation($token);
        if (! $invitation) {
            return null;
        }

        return User::query()->where('id', $invitation->userId)->where('email', $invitation->email)->where('active', false)
            ->whereIn('accountBookId', DB::table('AccountBook')->where('active', true)->select('id'))->first();
    }

    public function accept(string $token, string $password): void
    {
        DB::transaction(function () use ($token, $password): void {
            $invitation = $this->invitation($token, true);
            $user = $invitation ? User::query()->where('id', $invitation->userId)->lockForUpdate()->first() : null;
            if (! $invitation || ! $user || $user->active || $user->email !== $invitation->email
                || ! DB::table('AccountBook')->where('id', $user->accountBookId)->where('active', true)->exists()) {
                throw ValidationException::withMessages(['invitation' => 'This invitation has expired or has already been used. Please ask your administrator for a new invitation.']);
            }
            $user->forceFill(['passwordHash' => Hash::make($password), 'active' => true])->save();
            DB::table('AtlasCompanyMembership')->where('userId', $user->id)->where('accountBookId', $user->accountBookId)
                ->update(['active' => true]);
            DB::table('AtlasUserInvitation')->where('userId', $user->id)->update(['acceptedAt' => now()]);
        });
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
