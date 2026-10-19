# Atlas database schema

`atlas_baseline.sql` is the PostgreSQL bootstrap snapshot for the accounting and travel models declared in `integrations/vibe-accounting-malaysia/apps/api/prisma/schema.prisma`. The baseline migration loads this file for fresh installations and safely skips existing objects, so it can also be applied to databases initialized by the previous Prisma `db push` setup.

Laravel migrations own schema creation and upgrades. The baseline deliberately leaves the Laravel `migrations` table to Laravel, and leaves `AtlasPayrollRemuneration` and `AtlasCompanySettings` to their existing focused migrations. Password recovery and Atlas assistant tables are also created by their focused migrations.

When the Prisma data model changes, update it together with a Laravel migration. Do not run Prisma `db push` to change a deployed database. The Prisma schema remains the API client's model definition; it is no longer the deployment migration mechanism.

`compose.atlas.yml` runs `php artisan migrate --force` before starting the Laravel app and the Prisma-backed API. For an existing database, the baseline uses `IF NOT EXISTS` and duplicate-constraint guards; it does not drop or rewrite existing records.
