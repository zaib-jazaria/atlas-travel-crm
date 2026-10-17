<?php

namespace App\Services\Assistant;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class AssistantActorResolver
{
    public function resolve(string $userId, string $companyId): AssistantActor
    {
        $user = User::query()->where('id', $userId)->where('active', true)->first();
        $company = DB::table('AccountBook')->where('id', $companyId)->where('active', true)->exists();
        if (! $user || ! $company) {
            throw new AccessDeniedHttpException('Assistant access is no longer available.');
        }
        if ($user->accountBookId === $companyId) {
            $role = (string) $user->role;
        } else {
            $role = (string) DB::table('AtlasCompanyMembership')->where('userId', $userId)->where('accountBookId', $companyId)
                ->where('active', true)->value('role');
            if ($role === '') {
                throw new AccessDeniedHttpException('Assistant access is no longer available.');
            }
        }

        return new AssistantActor($user, $companyId, $role);
    }
}
