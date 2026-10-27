# MyAtlas Today: read-only SQL reporting

## Status and architecture

The existing assistant now supports `report.sql.v1`, using the existing OpenAI Responses integration, model configuration, monthly usage budget, queue, language selection and conversation interface. Existing action/proposal and confirmation workflows remain in place. No new frontend framework, migration, production-data update or automatic account provisioning is involved.

**Reporting is disabled by default.** Configure and verify a dedicated restricted PostgreSQL account before enabling it. Runtime execution currently supports PostgreSQL only, matching this application's default driver. The approved parser is `sad_spirit/pg_builder` 3.3.1. MySQL/MariaDB account provisioning is available as a separate manual seeder; this does not enable MySQL SQL execution. The application's normal database connection is unchanged.

Flow: question -> existing structured model response -> approved catalogue/AST validation -> server-owned scoped sources -> dedicated connection/read-only transaction -> real result rows -> existing assistant tables. The model never receives connection credentials or server-owned source SQL, and never executes SQL. The response uses a deterministic English/Malay summary, so no second model call is needed to explain results.

## Configuration

All credentials are separate from the normal `DB_*` connection. There is no fallback to application credentials or `DB_URL`.

| Variable | Default / purpose |
| --- | --- |
| `AI_SQL_ENABLED` | `false`; enable only after verifying the account |
| `AI_DB_DRIVER` | `pgsql`; runtime rejects other drivers |
| `AI_DB_HOST`, `AI_DB_PORT` | `127.0.0.1`, `5432` |
| `AI_DB_DATABASE`, `AI_DB_USERNAME`, `AI_DB_PASSWORD` | Required dedicated reporting credentials |
| `AI_DB_SSLMODE` | `require`; configure for the database's TLS setup |
| `AI_DB_SCHEMA` | `public`; explicit approved physical schema |
| `AI_DB_ALLOWED_TABLES` | Comma-separated physical names; blank means the code-defined catalogue; can restrict, never expand it |
| `AI_SQL_MAX_ROWS` | `100`, clamped to 1–500 |
| `AI_SQL_MAX_RESULT_BYTES` | `131072`, clamped to 1024–1048576 serialized row bytes |
| `AI_SQL_TIMEOUT_MS` | `3000`, clamped to 100–10000 milliseconds |
| `AI_SQL_REQUESTS_PER_MINUTE` | `8`, clamped to 1–30 per company/user; existing chat limits also apply |
| `AI_DB_PROVISION_DRIVER` | `mysql`; manual seeder only, also supports `mariadb` |
| `AI_DB_PROVISION_HOST`, `AI_DB_PROVISION_PORT` | `127.0.0.1`, `3306`; manual provisioning connection |
| `AI_DB_PROVISION_USER`, `AI_DB_PROVISION_PASSWORD` | Separate privileged credentials; never runtime query credentials |
| `AI_DB_ACCOUNT_HOST` | `localhost`; exact MySQL account host, no wildcard |

Keep secrets outside version control. Remove provisioning credentials from the runtime environment after manual setup. Refresh Laravel's configuration cache through the normal deployment process after configuring these values. Schema metadata is cached for five minutes; clear the application's cache after changing reporting views/columns.

## PostgreSQL account setup

Have the DBA create a **new dedicated login**, with a strong generated password provided securely, without superuser, role/database creation, replication or RLS-bypass privileges. Do not reuse or change an existing application account. The following illustrates the grants for an invoice-only reporting setup, using example identifiers; review and adapt in a suitable non-production environment first:

```sql
CREATE ROLE ai_reports LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS;
-- In psql, set a generated password without putting it in a checked-in SQL file:
-- \password ai_reports
GRANT CONNECT ON DATABASE your_crm_database TO ai_reports;
GRANT USAGE ON SCHEMA ai_reporting TO ai_reports;
GRANT SELECT ON ai_reporting."CustomerInvoice", ai_reporting."Customer" TO ai_reports;
ALTER ROLE ai_reports SET default_transaction_read_only = on;
ALTER ROLE ai_reports SET statement_timeout = '3s';
```

Recommended: the DBA prepares an `ai_reporting` schema of explicitly approved tables or views with the catalogue's physical names. Views must expose the required tenant key (`accountBookId`, or marketing's `account_book_id`) and only approved business columns, and must preserve the application's data access rules. Review view ownership, underlying permissions and any RLS behavior. Do not give the reporting role schema ownership/CREATE, write privileges, broad role memberships or SELECT on unrelated objects. Do not grant SELECT on every future table. Set `AI_DB_SCHEMA=ai_reporting` and explicitly set `AI_DB_ALLOWED_TABLES=CustomerInvoice,Customer` for this example.

If using `public`, check effective PUBLIC privileges: older PostgreSQL setups can grant schema CREATE through PUBLIC. The executor refuses an account with effective CREATE on the reporting schema. Resolve this through a dedicated reporting schema or DBA-reviewed permission changes; do not bypass the check.

Before enabling, connect **as the reporting login** in a disposable integration database and verify:

```sql
SELECT current_user;
SELECT rolsuper, rolcreaterole, rolcreatedb, rolreplication, rolbypassrls
FROM pg_catalog.pg_roles WHERE rolname = current_user;
SELECT pg_catalog.has_schema_privilege(current_user, 'ai_reporting', 'CREATE');
SELECT pg_catalog.has_table_privilege(current_user, 'ai_reporting."CustomerInvoice"', 'SELECT');
SELECT pg_catalog.has_table_privilege(current_user, 'ai_reporting."CustomerInvoice"', 'INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER');
```

Expected: role flags false, CREATE false, SELECT true, write check false. In that disposable database, verify an approved SELECT succeeds, and actual INSERT/UPDATE/DELETE/DDL attempts against DBA-provided test objects fail with insufficient privileges. Verify joins and aggregates for two seeded companies through chat, with the other company's records excluded. Do not perform write probes against production data. Runtime repeats effective role/schema/table privilege checks before generated SQL execution; this supplements integration verification.

No restricted PostgreSQL credentials were supplied for this implementation. Live grant enforcement has therefore **not** been integration-tested or provisioned here. Ordinary automated tests use an isolated SQLite catalogue/query fixture plus mocked PostgreSQL executor interactions; these do not prove PostgreSQL grants.

## Explicit MySQL/MariaDB seeder

`CreateAiReadonlyUserSeeder` is deliberately absent from `DatabaseSeeder`. It requires both provisioning and reporting drivers to be MySQL/MariaDB, separate credentials, the same database, an exact host, an `ai_`-prefixed username, a password of at least 24 characters with at least 12 distinct characters, and a nonempty explicit approved table list.

```powershell
php artisan db:seed --class=CreateAiReadonlyUserSeeder --no-interaction
```

Run manually only after reviewing the configuration. It verifies tables, creates a missing account, grants SELECT on each approved object only, and verifies `SHOW GRANTS`. An existing account must authenticate with the configured password and already have only acceptable grants; it never resets passwords or strips privileges. Re-running adds only the same SELECT grants. Excess grants, account ownership uncertainty and insufficient provisioning privileges produce a generic failure. Partial creation/grants can remain after failure: inspect before retrying. PostgreSQL is rejected before any provisioning operation.

Inspect `SHOW GRANTS FOR 'ai_reports'@'localhost'` using the provisioning account, then connect as the reporting account to verify SELECT succeeds and writes fail in a disposable integration database. Runtime intentionally remains unavailable for MySQL/MariaDB until a compatible dialect validator/executor is implemented and tested.

## Catalogue, permissions and business rules

`SqlReportCatalog` derives approved physical tables and business columns from `AtlasResources::MODULES` (Travel, Finance/Bank, HR and Settings), adds users/roles/permissions and limited marketing activity, and adds the posted ledger. `AI_DB_ALLOWED_TABLES` can narrow this list. Missing tables/columns are omitted. The model sees only relevant module sources selected from English/Malay question keywords, with approved names/types and explicit join/metric/date definitions. It does not receive the full database schema. The source catalogue is extensible in this service after reviewing permissions, fields and business rules.

Each available source also requires the existing role and module permission. Laravel projects approved columns and binds the authenticated company inside server-owned MATERIALIZED CTEs. Joining or nesting a source cannot remove its company restriction. Clerks' bookings/enquiries additionally bind their user ID. Shared role/permission definitions are global metadata available only to authorized administrators. Clerk traveller SQL and personal/manager-scoped HR SQL are omitted; existing audited read actions remain available instead. Secrets, password hashes, tokens and tenant discriminator columns are not projected into model-visible results.

Source names use `module_resource`, replacing hyphens with underscores, such as `finance_invoices`, `finance_customers`, `travel_bookings`, `hr_leave`, `users_users`, `settings_branches`, and `marketing_materials`. Only fields actually present in the context may be used. Join keys are explicitly included for the supported relationships. Marketing exposes activity status/timestamps only, without prompts, assets or provider payloads.

Outstanding invoices use every status except PAID and VOID (cancelled), including DRAFT and PARTIAL even with zero balance; overdue uses dueDate before CURRENT_DATE. Rejected leave uses REJECTED. Profit/revenue use `finance_ledger`, which joins JournalLine to POSTED JournalEntry and Account, checking company on both journal and account. REVENUE is credit minus debit; EXPENSE is debit minus credit; profit is revenue minus expense. Currency is grouped separately. Dates use Asia/Kuala_Lumpur. Ambiguous periods/metrics should trigger clarification before execution.

## Validation, limits and display

The AST validator accepts a conservative PostgreSQL SELECT subset: joins, WHERE, GROUP BY/HAVING, ORDER BY/LIMIT, approved aggregates/functions, CASE, dates, numeric operations, nested SELECTs and nonrecursive SELECT CTEs. It validates source visibility, column scopes, named bindings, functions, operators and casts. Unknown node types fail closed. SQL length, AST depth/node count, parameter count and literal size are bounded.

Mutations, multiple statements, SELECT INTO, locks, system/physical/schema-qualified tables, unknown columns, recursive/data-modifying CTEs, unsafe functions, custom operators/types and reserved source/parameter overrides are rejected. Reporting sources are supplied by Laravel; model-written tenant predicates are never trusted. Query parameters cannot override server bindings. Canonical parsed SQL is nested inside the secure source envelope and capped at maximum rows plus one, preserving aggregate semantics.

Execution uses only `ai_readonly`, a read-only transaction, statement/lock timeouts, pg_catalog-only search path, standard-conforming strings, and the configured result caps. The role is checked for elevated flags, schema CREATE, table write privileges and readable nonapproved tables within the reporting schema. This is intentionally stricter than simply setting a transaction to read only. A dedicated role and trusted reporting schema remain required.

Actual rows are stored in the existing conversation metadata as `data.report` and displayed by AssistantDrawer's existing safe table renderer. Metadata includes returned row count, truncation and timezone. No generated SQL or query bindings are returned to the browser or retained in conversation metadata. Empty results and bilingual clarification are supported. A limited response explicitly warns that its row count is incomplete; no financial total is inferred by summing a truncated page. Aggregate values come directly from the validated query. Query/API failures return a generic message.

Logs contain actor/company/request IDs, configured model, classification, validation outcome, duration, row count/truncation and safe failure category. SQL, credentials and row contents are not logged by these services. Review any external database monitoring/debug tooling separately before production use.

Examples:

- “Show outstanding invoices issued in January 2026, with customer names.”
- “Senaraikan invois belum dibayar bagi Januari 2026.”
- “Show rejected leave requests starting in January 2026.”
- “Berikan keuntungan bulanan dari Januari hingga Mac 2026, mengikut mata wang.”
- “Show travel bookings for departures in November 2026.”

## Verification and changed files

Verified: **92 tests passed, 341 assertions** across `SqlReportingTest.php`, `AssistantWorkflowTest.php` and `AtlasAccessTest.php`. Laravel Pint formatting and `git diff --check` also completed. Tests mock OpenAI and do not require live provider calls. Grant verification requires the separate integration environment described above.

To repeat: `php artisan test --compact tests/Feature/SqlReportingTest.php tests/Feature/AssistantWorkflowTest.php tests/Feature/AtlasAccessTest.php`.

SQL feature files:

- `.env.example`, `composer.json`, `composer.lock`
- `config/database.php`, `config/sql_reporting.php`
- `app/Services/Assistant/SqlReportCatalog.php`
- `app/Services/Assistant/SqlReportValidator.php`
- `app/Services/Assistant/SqlReportExecutor.php`
- `app/Services/Assistant/SqlReportService.php`
- `app/Services/Assistant/AssistantActionRegistry.php`
- `app/Services/Assistant/AssistantContextBuilder.php`
- `app/Services/Assistant/AssistantInterpretationService.php`
- `app/Services/Assistant/OpenAiResponsesModelClient.php`
- `database/seeders/CreateAiReadonlyUserSeeder.php`
- `tests/Feature/SqlReportingTest.php`
- `tests/Feature/AssistantWorkflowTest.php` (SQL conversation response regression)
- `AI_SQL_REPORTING.md`

The working tree also contains the previously requested MyAtlas Today interface and landing-page changes; those are preserved separately from this SQL feature.

## Confirmed leave actions in MyAtlas Today

Leave writes use the existing `leave.apply.v1` and `leave.decide.v1` structured actions and `LeaveWorkflowService`; they never use generated SQL or `ai_readonly` to mutate data. The actions cover create, approve and reject, including English/Malay instructions and configured Annual/Sick type aliases. The model interprets intent and parameters; Laravel resolves and validates every employee, leave type, request and decision.

Applications resolve self from the authenticated user. Authorized HR roles may apply on behalf of an active employee; other users remain limited to themselves. Partial employee names require all supplied words and a unique match. Multiple matches show safe employee names/numbers and server-validated ID choices; fuzzy read-search rules do not choose identities for writes. Types must match an enabled company leave policy. Missing fields, required reasons and required attachments leave the action unconfirmable. Follow-ups refer to an owned, unexpired pending proposal; stored details are merged and independently revalidated.

Every ready action displays the actual employee/type/dates, existing working-day calculation, balance, reason and intended side effects. The existing card now labels leave controls **Edit**, **Approve** and **Cancel**. Cancel rejects the proposal, not the employee's leave request. Confirmation requires the same requester, original conversation ID, current revision/hash and unexpired proposal. Plain chat replies such as “yes” never execute writes. Candidate selection and editing produce a new reviewable revision; continued chat proposals invalidate the earlier incomplete proposal.

Execution re-resolves the live actor and permissions, locks the employee/request/settings, checks the reviewed fingerprint, and calls the canonical service in a transaction. Submission and approval check active employment, overlap, configured entitlement/attachment/reason rules and the correct approval step. Approval checks exclude the current request from its own entitlement/overlap totals. Concurrent submissions serialize on the employee lock. Retries and double confirmation cannot duplicate a successful action or failed execution audit. Changed permissions, dates, settings, balance or approval status invalidate or block an action.

Rejection reasons are recorded in the existing reviewTrail JSON with actor, time, decision and step. Creation is audited through the existing assistant proposal/approval/execution tables. Actual UUID/status/reason are returned to chat. An ordinary manager approval can remain PENDING for the next configured step. ADMIN/OWNER approval finalises remaining steps and records this explicitly in reviewTrail. The canonical configured approval workflow is preserved, including automatic approval when the company explicitly disables approval. No new notification channel or parallel balance deduction was introduced; the existing leave service has no notification dispatch to replicate.

The normal HR review pages also submit the review reason when required. Attachments remain limited to the authenticated user's chat, accept PDF/PNG/JPG up to the normal leave limit of 3 MB, and are copied through the existing attachment workflow. No schema migration or dependency change was needed for these leave enhancements.

Limitations established from the current CRM:

- Backdated application policy is not configured; chat stops safely and directs users to HR instead of assuming permission. Existing HR form backdating behavior is unchanged.
- The canonical duration calculation counts Monday–Friday full days. There is no implemented holiday-calendar or half-day leave calculation; chat does not silently convert half-day requests to full days.
- Leave request IDs are UUIDs, not sequential numbers such as #125. Users can supply the actual ID or employee/type/date details and choose an authorized request.
- Leave policies must be configured in HR before applying through chat. Existing server validation messages and general UI labels follow the application's existing localization conventions.
- Approval lookup choices are bounded; use an exact request ID if the desired request is not among the displayed choices.

Files changed for leave automation (earlier SQL/Today work remains separate in the working tree):

- `app/Services/Hr/LeaveWorkflowService.php`
- `app/Services/Assistant/AssistantDomainActions.php`
- `app/Services/Assistant/AssistantContextBuilder.php`
- `app/Services/Assistant/AssistantInterpretationService.php`
- `app/Services/Assistant/AssistantProposalExecutor.php`
- `app/Services/Assistant/OpenAiResponsesModelClient.php`
- `app/Http/Controllers/AssistantProposalController.php`
- `app/Http/Controllers/LeaveController.php`
- `app/Http/Controllers/ResourceController.php`
- `resources/js/Components/Assistant/AssistantDrawer.vue`
- `resources/js/Pages/Hr/LeaveForm.vue`
- `resources/js/Pages/Modules/Resource.vue`
- `tests/Feature/AssistantWorkflowTest.php`
- `tests/Feature/SqlReportingTest.php`
- `AI_SQL_REPORTING.md`

Verification uses isolated fixtures and mocked OpenAI, not production leave mutations. Run the AssistantWorkflowTest, LeaveWorkflowTest, SqlReportingTest and AtlasAccessTest feature files. Coverage includes English/Malay action contracts, confirmed creation/review, ambiguity, follow-ups, attachment requirements, invalid/past/half-day dates, insufficient balance, overlap, cross-company and self/on-behalf restrictions, wrong user/chat, expiry, staleness, multi-step review, cancellation, permission revocation and execution-time policy changes. The frontend is verified with `npm run build`.

Final leave-automation verification: **139 tests passed, 631 assertions** across AssistantWorkflowTest, LeaveWorkflowTest, SqlReportingTest and AtlasAccessTest. The final single-failure-message refinement also passed its focused regression (1 test, 11 assertions). `npm run build`, Laravel Pint and `git diff --check` completed successfully. No live leave records were created, approved or rejected during verification.

Administrator review update: ADMIN/OWNER can review at any configured leave approval step, including the direct-manager step. Manager approvals advance to the next configured step; ADMIN/OWNER approval finalises the request and audits any remaining-step completion. Self-review remains prohibited. Existing direct managers retain review authority at their configured step.
