<?php

use App\Services\Auth\AgencyIdentity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Reuse existing User IDs, owning AccountBook IDs and hashes; no records are cloned or rewritten. */
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new LogicException('Rehearse this migration on a disposable PostgreSQL copy. SQLite tests build their own schema.');
        }
        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
            DB::statement('SET LOCAL search_path TO public');
            DB::statement('LOCK TABLE public."AccountBook", public."User", public."AtlasCompanyMembership", public."AtlasEmployee" IN SHARE ROW EXCLUSIVE MODE');
            app(AgencyIdentity::class)->assertLegacyCompatible();
            DB::statement('CREATE UNIQUE INDEX account_book_login_code_unique ON public."AccountBook" (LOWER(BTRIM(code)))');
            DB::statement('CREATE UNIQUE INDEX user_agency_email_unique ON public."User" ("accountBookId", LOWER(BTRIM(email))) WHERE "accountBookId" IS NOT NULL');
            DB::statement('CREATE UNIQUE INDEX user_platform_email_unique ON public."User" (LOWER(BTRIM(email))) WHERE "accountBookId" IS NULL');
            DB::statement('ALTER TABLE public."User" ADD CONSTRAINT user_platform_identity_check CHECK (NOT is_platform_owner OR "accountBookId" IS NULL)');
            DB::statement('ALTER TABLE public."User" ADD CONSTRAINT user_identity_agency_id_unique UNIQUE ("accountBookId", id)');
            DB::statement('ALTER TABLE public."AtlasCompanyMembership" ADD CONSTRAINT membership_user_identity_agency_fk FOREIGN KEY ("accountBookId", "userId") REFERENCES public."User" ("accountBookId", id) ON DELETE CASCADE ON UPDATE RESTRICT');
            DB::statement('ALTER TABLE public."User" DROP CONSTRAINT "User_accountBookId_fkey"');
            DB::statement('ALTER TABLE public."User" ADD CONSTRAINT "User_accountBookId_fkey" FOREIGN KEY ("accountBookId") REFERENCES public."AccountBook" (id) ON DELETE RESTRICT ON UPDATE RESTRICT');
            DB::statement('DROP INDEX public."User_email_key"');
        });
    }

    public function down(): void
    {
        throw new LogicException('Forward-only: independent accounts may share emails. Reinstating global uniqueness would require deleting or changing identities. Use a reviewed corrective migration or restore a coordinated backup.');
    }
};
