<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

/** Identity ownership is separate from the membership required to access agency business data. */
final class AgencyIdentity
{
    /** Fail closed: splitting legacy users requires an approved mapping of their operational references. */
    public function assertLegacyCompatible(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Identity migration preflight requires an enclosing transaction.');
        }
        if (DB::table('User')->where('is_platform_owner', true)->whereNotNull('accountBookId')->exists()
            || DB::table('User')->where('is_platform_owner', false)->whereNull('accountBookId')->exists()) {
            throw new RuntimeException('Unresolved central or agency identity ownership. Review legacy identities before migration.');
        }
        if (DB::table('User as user')->leftJoin('AccountBook as agency', 'agency.id', '=', 'user.accountBookId')
            ->whereNotNull('user.accountBookId')->whereNull('agency.id')->exists()) {
            throw new RuntimeException('A user references a missing agency. No agency is assigned automatically.');
        }
        if (DB::table('AtlasCompanyMembership as membership')->join('User as user', 'user.id', '=', 'membership.userId')
            ->where(fn ($query) => $query->whereColumn('membership.accountBookId', '!=', 'user.accountBookId')->orWhereNull('user.accountBookId'))->exists()) {
            throw new RuntimeException('Legacy cross-agency shared identities require an approved split before migration. No users or memberships were changed.');
        }
        foreach (['userId', 'managerUserId'] as $column) {
            if (DB::table('AtlasEmployee as employee')->join('User as user', 'user.id', '=', 'employee.'.$column)
                ->where(fn ($query) => $query->whereColumn('employee.accountBookId', '!=', 'user.accountBookId')->orWhereNull('user.accountBookId'))->exists()) {
                throw new RuntimeException('An employee links an identity owned by another agency. Review the mapping before migration.');
            }
        }
        if (DB::table('User')->select('accountBookId')->selectRaw('LOWER(TRIM(email)) as email_key')
            ->groupBy('accountBookId')->groupByRaw('LOWER(TRIM(email))')->havingRaw('COUNT(*) > 1')->exists()
            || DB::table('User')->whereRaw("TRIM(email) = ''")->exists()) {
            throw new RuntimeException('Duplicate normalized emails within an identity realm or empty emails require review.');
        }
        if (DB::table('AccountBook')->selectRaw('LOWER(TRIM(code)) as code_key')->groupByRaw('LOWER(TRIM(code))')->havingRaw('COUNT(*) > 1')->exists()
            || DB::table('AccountBook')->whereRaw("TRIM(code) = ''")->exists()) {
            throw new RuntimeException('Agency codes must be nonempty and unique without regard to case or surrounding whitespace.');
        }
    }

    public function agency(string $code): ?object
    {
        $companies = DB::table('AccountBook')->whereRaw('LOWER(TRIM(code)) = ?', [mb_strtolower(trim($code))])
            ->where('active', true)->limit(2)->get();

        return $companies->count() === 1 ? $companies->first() : null;
    }

    public function find(string $email, ?string $companyId, bool $platform = false): ?User
    {
        if (! $platform && $companyId === null) {
            return null;
        }
        $users = User::query()->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower(trim($email))])
            ->where('active', true)->where('is_platform_owner', $platform)
            ->when($platform, fn ($query) => $query->whereNull('accountBookId'), fn ($query) => $query->where('accountBookId', $companyId))
            ->limit(2)->get();
        $user = $users->count() === 1 ? $users->first() : null;

        return $user && ($platform || app(AgencyAccess::class)->role($user, $companyId) !== null) ? $user : null;
    }
}
