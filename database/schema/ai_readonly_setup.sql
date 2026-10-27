-- Run once as a PostgreSQL administrator while connected to the CRM database.
-- Replace ONLY the password placeholder before running. Do not commit the password.
-- This script never resets an existing account, changes application users, or writes CRM rows.
-- If any check fails, the transaction rolls back, including the new role and grants.
BEGIN;

DO $setup$
DECLARE
    reporting_role constant text := 'ai_reports';
    reporting_schema constant text := 'public';
    reporting_password constant text := 'REPLACE_WITH_A_UNIQUE_RANDOM_PASSWORD';
    approved_tables constant text[] := ARRAY[
        'TravelEnquiry', 'TravelPackage', 'TravelDeparture', 'TravelBooking', 'TravelCustomer',
        'Customer', 'Supplier', 'CustomerInvoice', 'CustomerPayment', 'SupplierInvoice',
        'SupplierPayment', 'BankAccount', 'AtlasCashTransaction', 'AtlasFundTransfer',
        'CreditNote', 'DebitNote', 'RecurringInvoice', 'Item', 'SalesOrder', 'PurchaseOrder',
        'AtlasEmployee', 'AtlasHrLeaveRequest', 'AtlasHrClaim', 'AtlasHrAttendance', 'AtlasPayrollRun',
        'TravelCompanyProfile', 'AtlasBranch', 'WhatsAppNumberMapping',
        'User', 'roles', 'permissions', 'atlas_marketing_materials',
        'JournalEntry', 'JournalLine', 'Account'
    ];
    table_name text;
    object_oid oid;
    granted_count integer := 0;
BEGIN
    IF EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = reporting_role) THEN
        RAISE EXCEPTION 'Role % already exists. Nothing was changed; inspect its grants instead of resetting it.', reporting_role;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_namespace WHERE nspname = reporting_schema) THEN
        RAISE EXCEPTION 'Reporting schema % does not exist.', reporting_schema;
    END IF;

    EXECUTE format(
        'CREATE ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS NOINHERIT PASSWORD %L',
        reporting_role, reporting_password
    );
    EXECUTE format('GRANT CONNECT ON DATABASE %I TO %I', current_database(), reporting_role);
    EXECUTE format('GRANT USAGE ON SCHEMA %I TO %I', reporting_schema, reporting_role);
    EXECUTE format('ALTER ROLE %I SET default_transaction_read_only = on', reporting_role);
    EXECUTE format('ALTER ROLE %I SET statement_timeout = %L', reporting_role, '3s');
    EXECUTE format('ALTER ROLE %I SET lock_timeout = %L', reporting_role, '500ms');
    EXECUTE format('ALTER ROLE %I SET search_path = pg_catalog', reporting_role);

    -- PUBLIC grants are inherited even by NOINHERIT roles. Do not silently alter
    -- shared PUBLIC permissions: abort if the existing schema grants are unsafe.
    IF pg_catalog.has_schema_privilege(reporting_role, reporting_schema, 'CREATE') THEN
        RAISE EXCEPTION 'The new role inherits CREATE on schema %. Transaction cancelled. Ask the DBA to review PUBLIC CREATE privileges or prepare a dedicated reporting schema.', reporting_schema;
    END IF;

    FOREACH table_name IN ARRAY approved_tables LOOP
        object_oid := pg_catalog.to_regclass(format('%I.%I', reporting_schema, table_name));
        IF object_oid IS NULL THEN
            RAISE NOTICE 'Skipping absent table: %.%', reporting_schema, table_name;
            CONTINUE;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_class WHERE oid = object_oid AND relkind IN ('r', 'p', 'v', 'm')) THEN
            RAISE EXCEPTION 'Unsupported reporting object: %.%', reporting_schema, table_name;
        END IF;
        EXECUTE format('GRANT SELECT ON TABLE %I.%I TO %I', reporting_schema, table_name, reporting_role);
        granted_count := granted_count + 1;
    END LOOP;
    IF granted_count = 0 THEN
        RAISE EXCEPTION 'No approved CRM tables were found. Connect to the correct CRM database.';
    END IF;

    IF EXISTS (
        SELECT 1
        FROM pg_catalog.pg_class c
        JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = reporting_schema AND c.relkind IN ('r', 'p', 'v', 'm', 'f')
          AND (
            pg_catalog.has_table_privilege(reporting_role, c.oid, 'INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER')
            OR pg_catalog.has_any_column_privilege(reporting_role, c.oid, 'INSERT,UPDATE,REFERENCES')
            OR ((pg_catalog.has_table_privilege(reporting_role, c.oid, 'SELECT')
                 OR pg_catalog.has_any_column_privilege(reporting_role, c.oid, 'SELECT'))
                AND NOT (c.relname = ANY(approved_tables)))
          )
    ) THEN
        RAISE EXCEPTION 'Effective PUBLIC/default grants expose writes or unapproved tables. Transaction cancelled; ask the DBA to review these grants.';
    END IF;

    RAISE NOTICE 'Created % with SELECT grants on % approved objects in database %, schema %.', reporting_role, granted_count, current_database(), reporting_schema;
END;
$setup$;

COMMIT;

-- Verify: all flags false, schema_create false, writable false on every row.
SELECT rolname, rolsuper, rolcreaterole, rolcreatedb, rolreplication, rolbypassrls
FROM pg_catalog.pg_roles WHERE rolname = 'ai_reports';

SELECT pg_catalog.has_schema_privilege('ai_reports', 'public', 'CREATE') AS schema_create;

SELECT c.relname AS object_name,
       pg_catalog.has_table_privilege('ai_reports', c.oid, 'SELECT') AS readable,
       (pg_catalog.has_table_privilege('ai_reports', c.oid, 'INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER')
        OR pg_catalog.has_any_column_privilege('ai_reports', c.oid, 'INSERT,UPDATE,REFERENCES')) AS writable
FROM pg_catalog.pg_class c
JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm', 'f')
ORDER BY c.relname;
