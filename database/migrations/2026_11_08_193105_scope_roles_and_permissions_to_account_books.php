<?php

use App\Services\Auth\AgencyRoleBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new LogicException('Rehearse this PostgreSQL migration on a disposable PostgreSQL copy; SQLite tests cover backfill separately.');
        }
        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement("SET LOCAL statement_timeout = '60s'");
            DB::statement('SET LOCAL search_path TO public');
            DB::statement('LOCK TABLE public."AccountBook", public."User", public."AtlasCompanyMembership", public.roles, public.permissions, public.permission_role IN SHARE ROW EXCLUSIVE MODE');
            $backfill = app(AgencyRoleBackfill::class);
            $backfill->validateLegacy(AgencyRoleBackfill::ZAFIRAH_ID);
            DB::statement('ALTER TABLE public.roles ADD COLUMN "accountBookId" text');
            DB::statement('ALTER TABLE public.permissions ADD COLUMN "accountBookId" text');
            DB::statement('ALTER TABLE public.permission_role ADD COLUMN "accountBookId" text');
            DB::statement('ALTER TABLE public."AtlasCompanyMembership" ADD COLUMN role_id bigint');
            DB::statement('ALTER TABLE public.roles DROP CONSTRAINT roles_name_unique');
            DB::statement('ALTER TABLE public.permissions DROP CONSTRAINT permissions_name_unique');
            $backfill->run(AgencyRoleBackfill::ZAFIRAH_ID);
            foreach (['roles', 'permissions'] as $table) {
                DB::statement('ALTER TABLE public.'.$table.' ALTER COLUMN "accountBookId" SET NOT NULL');
                DB::statement('ALTER TABLE public.'.$table.' ADD CONSTRAINT '.$table.'_agency_fk FOREIGN KEY ("accountBookId") REFERENCES public."AccountBook" (id) ON DELETE RESTRICT');
                DB::statement('ALTER TABLE public.'.$table.' ADD CONSTRAINT '.$table.'_agency_name_unique UNIQUE ("accountBookId", name)');
                DB::statement('ALTER TABLE public.'.$table.' ADD CONSTRAINT '.$table.'_agency_id_unique UNIQUE ("accountBookId", id)');
            }
            DB::statement('ALTER TABLE public.permission_role ALTER COLUMN "accountBookId" SET NOT NULL');
            DB::statement('ALTER TABLE public.permission_role ADD CONSTRAINT permission_role_agency_role_fk FOREIGN KEY ("accountBookId", role_id) REFERENCES public.roles ("accountBookId", id) ON DELETE CASCADE');
            DB::statement('ALTER TABLE public.permission_role ADD CONSTRAINT permission_role_agency_permission_fk FOREIGN KEY ("accountBookId", permission_id) REFERENCES public.permissions ("accountBookId", id) ON DELETE CASCADE');
            DB::statement('ALTER TABLE public."AtlasCompanyMembership" ALTER COLUMN role_id SET NOT NULL');
            DB::statement('ALTER TABLE public."AtlasCompanyMembership" ADD CONSTRAINT membership_agency_role_fk FOREIGN KEY ("accountBookId", role_id) REFERENCES public.roles ("accountBookId", id) ON DELETE RESTRICT');
            DB::statement('CREATE INDEX membership_agency_role_idx ON public."AtlasCompanyMembership" ("accountBookId", role_id)');
        });
    }

    public function down(): void
    {
        throw new LogicException('Agency role ownership is forward-only; dropping it would merge agency authorization boundaries.');
    }
};
