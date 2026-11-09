<?php

namespace Tests\Feature;

use App\Services\Auth\AgencyIdentity;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;
use Tests\TwoAgencyFixture;

class AgencyIdentityMigrationTest extends TestCase
{
    public function test_shared_legacy_identity_requires_an_explicit_split_without_modifying_data(): void
    {
        TwoAgencyFixture::create();
        $users = DB::table('User')->orderBy('id')->get()->toJson();
        $memberships = DB::table('AtlasCompanyMembership')->orderBy('id')->get()->toJson();
        try {
            DB::transaction(fn () => app(AgencyIdentity::class)->assertLegacyCompatible());
            $this->fail('A legacy shared identity must not be silently split.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('approved split', $exception->getMessage());
        }
        $this->assertSame($users, DB::table('User')->orderBy('id')->get()->toJson());
        $this->assertSame($memberships, DB::table('AtlasCompanyMembership')->orderBy('id')->get()->toJson());
    }
}
