# Atlas Laravel migration

This is the **in-progress** Laravel, Inertia, Vue and Tailwind implementation of Atlas. It reads the existing PostgreSQL `vibe` database. The existing React/NestJS application remains the production implementation; do not switch the gateway to this app until the parity checklist below is complete and signed off.

## Local preview

From the repository root, use `docker compose -f compose.atlas.yml up --build -d postgres accounting-migrator atlas-laravel`. The preview is available at `http://localhost:8081`. It uses the same account login and company memberships as Atlas. The root `.env` must provide the existing `DB_PASSWORD` and a private `ATLAS_LARAVEL_APP_KEY`. The latter must be stable across restarts so sessions remain valid. The app does not run its own schema migration against the live database.

## Implemented here

- Single login, company switch, role-aware navigation and dashboard.
- Company-scoped, searchable, paginated record lists for Travel, Finance, HR and Settings.
- Enquiry, package, departure and branch create/edit/delete flows with company and role checks.
- PC attendance clock in/out linked to an active employee and existing HR settings.
- Leave and claim submission, edits, attachments, policy checks and approval decisions.
- Read-only customer invoice/payment and supplier bill/payment detail with lines and allocations.
- Responsive Vue/Inertia UI built with the Atlas theme.

## Required before cutover

- **Travel:** quote creation/acceptance, booking confirmation, custom departures, passengers and rooming, tour costing and allotments, deposits and payment allocation, supplier matching, WhatsApp lead routing and customer messaging. Preserve existing automation and audit trails.
- **Finance:** create/edit/void for invoices, receipts, bills and payments; ledger postings, bank reconciliation, e-invoicing/MyInvois, reports and attachments. Treat accounting postings as atomic operations and preserve posted records rather than deleting them.
- **HR:** employee profile and import, full leave/claim parity review against configured policies and edge cases, attendance review, payroll processing/import/TP3, statutory exports, settings and documents.
- **Settings:** company profile, users, permissions, WhatsApp configuration, legal companies and branch controls.
- **Release gates:** reconcile record counts and sample amounts against the existing app; verify every role and company boundary; test end-to-end critical workflows; back up the PostgreSQL database; rehearse rollback; only then route production traffic to Laravel.

The Laravel source lives in `integrations/atlas-app`. `integrations/atlas-laravel` is an older local scaffold and is ignored by the root repository.
