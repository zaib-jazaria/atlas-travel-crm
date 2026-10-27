<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Assistant\AssistantActor;
use App\Services\Assistant\OpenAiResponsesModelClient;
use App\Services\Assistant\SqlReportCatalog;
use App\Services\Assistant\SqlReportExecutor;
use App\Services\Assistant\SqlReportService;
use App\Services\Assistant\SqlReportValidator;
use Database\Seeders\CreateAiReadonlyUserSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class SqlReportingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'sql_reporting.max_rows' => 2, 'sql_reporting.schema' => 'main',
            'database.connections.ai_readonly' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::purge('ai_readonly');
        Cache::flush();
        $schema = DB::connection('ai_readonly')->getSchemaBuilder();
        $schema->create('CustomerInvoice', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('customerId');
            $table->string('number');
            $table->date('date');
            $table->date('dueDate');
            $table->decimal('total');
            $table->decimal('paid');
            $table->decimal('balance');
            $table->string('currency');
            $table->string('status');
        });
        $schema->create('Customer', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('name');
            $table->string('currency');
            $table->string('passwordHash');
        });
        DB::connection('ai_readonly')->table('Customer')->insert([
            ['id' => 'customer-a', 'accountBookId' => 'company-a', 'name' => 'Amina', 'currency' => 'MYR', 'passwordHash' => 'never-expose'],
            ['id' => 'customer-b', 'accountBookId' => 'company-b', 'name' => 'Other company', 'currency' => 'MYR', 'passwordHash' => 'other-secret'],
        ]);
        DB::connection('ai_readonly')->table('CustomerInvoice')->insert([
            ['id' => 'a1', 'accountBookId' => 'company-a', 'customerId' => 'customer-a', 'number' => 'INV-A1', 'date' => '2026-01-01', 'dueDate' => '2026-01-31', 'total' => 100, 'paid' => 25, 'balance' => 75, 'currency' => 'MYR', 'status' => 'ISSUED'],
            ['id' => 'a2', 'accountBookId' => 'company-a', 'customerId' => 'customer-a', 'number' => 'INV-A2', 'date' => '2026-02-01', 'dueDate' => '2026-02-28', 'total' => 200, 'paid' => 50, 'balance' => 150, 'currency' => 'MYR', 'status' => 'ISSUED'],
            ['id' => 'b1', 'accountBookId' => 'company-b', 'customerId' => 'customer-b', 'number' => 'INV-B1', 'date' => '2026-01-01', 'dueDate' => '2026-01-31', 'total' => 9999, 'paid' => 0, 'balance' => 9999, 'currency' => 'MYR', 'status' => 'ISSUED'],
        ]);
    }

    public function test_invoice_status_reports_include_drafts_and_zero_balances_but_exclude_paid_and_cancelled(): void
    {
        config(['sql_reporting.max_rows' => 20]);
        $connection = DB::connection('ai_readonly');
        $prototype = (array) $connection->table('CustomerInvoice')->where('id', 'a1')->first();
        foreach (['DRAFT' => 0, 'PARTIAL' => 30, 'PAID' => 90, 'VOID' => 90] as $status => $balance) {
            $connection->table('CustomerInvoice')->insert([...$prototype, 'id' => $status, 'number' => $status, 'status' => $status, 'balance' => $balance]);
        }
        $query = $this->compile('SELECT number, status, balance FROM finance_invoices WHERE status NOT IN (:paid, :cancelled) ORDER BY number', [
            ['name' => 'paid', 'value' => 'PAID'], ['name' => 'cancelled', 'value' => 'VOID'],
        ]);
        $rows = $connection->select($query['sql'], $query['bindings']);
        $this->assertSame(['DRAFT', 'INV-A1', 'INV-A2', 'PARTIAL'], array_column($rows, 'number'));
        $this->assertEquals(0, $rows[0]->balance);
        foreach (['PAID', 'VOID'] as $status) {
            $query = $this->compile('SELECT number FROM finance_invoices WHERE status = :status', [['name' => 'status', 'value' => $status]]);
            $this->assertSame([$status], array_column($connection->select($query['sql'], $query['bindings']), 'number'));
        }
    }

    public function test_partial_customer_name_matching_ignores_case_prefixes_and_extra_spacing(): void
    {
        DB::connection('ai_readonly')->table('Customer')->where('id', 'customer-a')->update(['name' => '[DEMO] Demo Farah    Hassan']);
        $query = $this->compile('SELECT i.number, c.name FROM finance_invoices i JOIN finance_customers c ON c.id = i."customerId" WHERE LOWER(c.name) LIKE :first AND LOWER(c.name) LIKE :last ORDER BY i.number', [
            ['name' => 'first', 'value' => '%farah%'], ['name' => 'last', 'value' => '%hassan%'],
        ]);
        $rows = DB::connection('ai_readonly')->select($query['sql'], $query['bindings']);
        $this->assertSame(['INV-A1', 'INV-A2'], array_column($rows, 'number'));
        $this->assertSame('[DEMO] Demo Farah    Hassan', $rows[0]->name);
        $query = $this->compile('SELECT name FROM finance_customers WHERE name ILIKE :fragment', [['name' => 'fragment', 'value' => '%FaRaH%']]);
        $this->assertStringContainsString('ilike', strtolower($query['sql']));
    }

    public function test_any_name_word_can_match_the_full_customer_name_with_a_different_surname(): void
    {
        DB::connection('ai_readonly')->table('Customer')->where('id', 'customer-a')->update(['name' => '[DEMO] Demo Amina Rahman']);
        $query = $this->compile('SELECT i.number, c.name FROM finance_invoices i JOIN finance_customers c ON c.id = i."customerId" WHERE (LOWER(c.name) LIKE :first OR LOWER(c.name) LIKE :last) ORDER BY i.number', [
            ['name' => 'first', 'value' => '%amina%'], ['name' => 'last', 'value' => '%rehman%'],
        ]);
        $rows = DB::connection('ai_readonly')->select($query['sql'], $query['bindings']);
        $this->assertSame(['INV-A1', 'INV-A2'], array_column($rows, 'number'));
        $this->assertSame('[DEMO] Demo Amina Rahman', $rows[0]->name);
    }

    public function test_single_character_spelling_wildcard_finds_rahman_for_rehman(): void
    {
        DB::connection('ai_readonly')->table('Customer')->where('id', 'customer-a')->update(['name' => '[DEMO] Demo Amina Rahman']);
        $query = $this->compile('SELECT i.number, c.name FROM finance_invoices i JOIN finance_customers c ON c.id = i."customerId" WHERE (LOWER(c.name) LIKE :literal OR LOWER(c.name) LIKE :variant) ORDER BY i.number', [
            ['name' => 'literal', 'value' => '%rehman%'], ['name' => 'variant', 'value' => '%r_hman%'],
        ]);
        $rows = DB::connection('ai_readonly')->select($query['sql'], $query['bindings']);
        $this->assertSame(['INV-A1', 'INV-A2'], array_column($rows, 'number'));
        $this->assertSame('[DEMO] Demo Amina Rahman', $rows[0]->name);
    }

    public function test_employee_name_wildcards_find_leave_records_without_crossing_company_scope(): void
    {
        $connection = DB::connection('ai_readonly');
        $connection->getSchemaBuilder()->create('AtlasEmployee', function (Blueprint $table): void {
            $table->string('id');
            $table->string('accountBookId');
            $table->string('fullName');
        });
        $connection->getSchemaBuilder()->create('AtlasHrLeaveRequest', function (Blueprint $table): void {
            $table->string('id');
            $table->string('accountBookId');
            $table->string('employeeId');
            $table->string('status');
        });
        $connection->table('AtlasEmployee')->insert([
            ['id' => 'own', 'accountBookId' => 'company-a', 'fullName' => '[DEMO] Demo Nur Aisyah'],
            ['id' => 'other', 'accountBookId' => 'company-b', 'fullName' => 'Nur Other Company'],
        ]);
        $connection->table('AtlasHrLeaveRequest')->insert([
            ['id' => 'own-leave', 'accountBookId' => 'company-a', 'employeeId' => 'own', 'status' => 'PENDING'],
            ['id' => 'mismatched', 'accountBookId' => 'company-a', 'employeeId' => 'other', 'status' => 'PENDING'],
            ['id' => 'foreign', 'accountBookId' => 'company-b', 'employeeId' => 'other', 'status' => 'PENDING'],
        ]);
        $query = $this->compile('SELECT l.id, e."fullName" AS "employeeName" FROM hr_leave l JOIN hr_employees e ON e.id = l."employeeId" WHERE LOWER(e."fullName") LIKE :fragment', [['name' => 'fragment', 'value' => '%nur%']]);
        $rows = $connection->select($query['sql'], $query['bindings']);
        $this->assertCount(1, $rows);
        $this->assertSame('own-leave', $rows[0]->id);
        $this->assertSame('[DEMO] Demo Nur Aisyah', $rows[0]->employeeName);
    }

    public function test_a_single_statement_terminator_is_accepted(): void
    {
        $query = $this->compile('SELECT COUNT(*) AS invoice_count FROM finance_invoices; ');
        $rows = DB::connection('ai_readonly')->select($query['sql'], $query['bindings']);
        $this->assertEquals(2, $rows[0]->invoice_count);
    }

    public function test_scoped_join_group_and_aggregate_cannot_include_another_company(): void
    {
        $query = $this->compile('SELECT c.name, SUM(i.balance) AS outstanding FROM finance_invoices i JOIN finance_customers c ON c.id = i."customerId" WHERE 1 = 1 OR TRUE GROUP BY c.name HAVING SUM(i.balance) > 0');
        $rows = DB::connection('ai_readonly')->select($query['sql'], $query['bindings']);
        $this->assertCount(1, $rows);
        $this->assertSame('Amina', $rows[0]->name);
        $this->assertEquals(225, $rows[0]->outstanding);
        $this->assertStringNotContainsString('never-expose', json_encode($rows));
    }

    public function test_bound_dates_and_cte_subqueries_keep_scope(): void
    {
        $query = $this->compile('WITH monthly AS (SELECT number, balance FROM finance_invoices WHERE date >= :from AND date < :to) SELECT number, balance FROM monthly ORDER BY number', [
            ['name' => 'from', 'value' => '2026-01-01'], ['name' => 'to', 'value' => '2026-02-01'],
        ]);
        $rows = DB::connection('ai_readonly')->select($query['sql'], $query['bindings']);
        $this->assertSame('INV-A1', $rows[0]->number);
        $this->assertCount(1, $rows);
    }

    public function test_nested_exists_and_case_queries_are_scoped(): void
    {
        $query = $this->compile('SELECT SUM(CASE WHEN balance > 0 THEN balance ELSE 0 END) AS outstanding FROM finance_invoices i WHERE EXISTS (SELECT 1 FROM finance_customers c WHERE c.id = i."customerId")');
        $rows = DB::connection('ai_readonly')->select($query['sql'], $query['bindings']);
        $this->assertEquals(225, $rows[0]->outstanding);
    }

    public function test_column_projection_hides_secrets_even_with_star(): void
    {
        $query = $this->compile('SELECT * FROM finance_customers');
        $rows = DB::connection('ai_readonly')->select($query['sql'], $query['bindings']);
        $this->assertArrayNotHasKey('passwordHash', (array) $rows[0]);
        $this->assertArrayNotHasKey('accountBookId', (array) $rows[0]);
    }

    #[DataProvider('unsafeQueries')]
    public function test_unsafe_sql_is_rejected(string $sql): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->compile($sql);
    }

    public static function unsafeQueries(): array
    {
        return [
            ['SELECT FROM'], ['SELECT * FROM finance_invoices; SELECT * FROM finance_customers'],
            ['SELECT * FROM finance_invoices; DELETE FROM finance_invoices;'],
            ['INSERT INTO finance_invoices (id) VALUES (\'x\')'], ['UPDATE finance_invoices SET balance = 0'],
            ['DELETE FROM finance_invoices'], ['DROP TABLE finance_invoices'], ['TRUNCATE finance_invoices'],
            ['SELECT * FROM "CustomerInvoice"'], ['SELECT * FROM public.finance_invoices'], ['SELECT * FROM pg_catalog.pg_authid'],
            ['SELECT "passwordHash" FROM finance_customers'], ['SELECT pg_sleep(5) FROM finance_invoices'],
            ['SELECT pg_read_file(\'/etc/passwd\') FROM finance_invoices'], ['SELECT * FROM finance_invoices FOR UPDATE'],
            ['WITH removed AS (DELETE FROM finance_invoices RETURNING *) SELECT * FROM removed'],
            ['WITH finance_invoices AS (SELECT 1) SELECT * FROM finance_invoices'],
            ['WITH RECURSIVE x AS (SELECT * FROM finance_invoices) SELECT * FROM x'],
            ['SELECT balance::regclass FROM finance_invoices'], ['SELECT * FROM ONLY finance_invoices'],
            ['SELECT 99999 AS invented_revenue'], ['SELECT * INTO TEMP TABLE leaked FROM finance_invoices'],
            ['SELECT dblink(\'connection\', \'select 1\') FROM finance_invoices'],
            ['SELECT balance FROM finance_invoices UNION SELECT 1 FROM "User"'],
            ['WITH pg_class AS (SELECT * FROM finance_invoices) SELECT * FROM pg_class'],
            ['SELECT * FROM (WITH hidden AS (SELECT * FROM finance_invoices) SELECT * FROM hidden) d JOIN hidden h ON TRUE'],
            ['WITH a AS (SELECT * FROM b), b AS (SELECT * FROM finance_invoices) SELECT * FROM a'],
            ['SELECT i."passwordHash" FROM finance_invoices i JOIN (SELECT name AS "passwordHash" FROM finance_customers) c ON TRUE'],
        ];
    }

    public function test_named_parameters_cannot_override_the_company_or_be_missing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->compile('SELECT number FROM finance_invoices WHERE balance > :__atlas_company', [['name' => '__atlas_company', 'value' => 'company-b']]);
    }

    public function test_permissions_filter_sources_before_sql_is_validated(): void
    {
        $actor = new AssistantActor($this->actor()->user, 'company-a', 'ADMIN', ['hr.leave.view']);
        $sources = app(SqlReportCatalog::class)->authorized($actor);
        $this->assertArrayNotHasKey('finance_invoices', $sources);
        $this->expectException(InvalidArgumentException::class);
        app(SqlReportValidator::class)->validate('SELECT * FROM finance_invoices', [], $sources);
    }

    public function test_clerk_booking_scope_is_enforced_inside_the_source(): void
    {
        DB::connection('ai_readonly')->getSchemaBuilder()->create('TravelBooking', function (Blueprint $table): void {
            $table->string('id');
            $table->string('accountBookId');
            $table->string('reference');
            $table->string('salesUserId');
        });
        DB::connection('ai_readonly')->table('TravelBooking')->insert([
            ['id' => 'mine', 'accountBookId' => 'company-a', 'reference' => 'MINE', 'salesUserId' => 'user-a'],
            ['id' => 'other', 'accountBookId' => 'company-a', 'reference' => 'NOT-MINE', 'salesUserId' => 'user-b'],
        ]);
        $actor = new AssistantActor($this->actor()->user, 'company-a', 'CLERK');
        $query = app(SqlReportValidator::class)->validate('SELECT * FROM travel_bookings WHERE TRUE', [], app(SqlReportCatalog::class)->authorized($actor));
        $rows = DB::connection('ai_readonly')->select($query['sql'], $query['bindings']);
        $this->assertCount(1, $rows);
        $this->assertSame('MINE', $rows[0]->reference);
    }

    #[DataProvider('languages')]
    public function test_reporting_responses_use_actual_rows_and_the_users_language(string $language, string $expected): void
    {
        $this->enableService();
        $executor = Mockery::mock(SqlReportExecutor::class);
        $executor->shouldReceive('execute')->once()->andReturn(['rows' => [['number' => 'INV-A1', 'balance' => 75]], 'truncated' => false]);
        $service = new SqlReportService(app(SqlReportCatalog::class), app(SqlReportValidator::class), $executor);
        $response = $service->answer($this->actor(), ['reportStatus' => 'query', 'sql' => 'SELECT number, balance FROM finance_invoices', 'parameters' => []], $language, 'request-a');
        $this->assertStringContainsString($expected, $response['reply']);
        $this->assertSame(75, $response['metadata']['data']['report'][0]['balance']);
        $this->assertArrayNotHasKey('sql', $response['metadata']);
    }

    public static function languages(): array
    {
        return [['en', '1 rows'], ['ms', '1 baris']];
    }

    public function test_clarification_does_not_execute_sql(): void
    {
        $this->enableService();
        $executor = Mockery::mock(SqlReportExecutor::class);
        $executor->shouldNotReceive('execute');
        $response = (new SqlReportService(app(SqlReportCatalog::class), app(SqlReportValidator::class), $executor))
            ->answer($this->actor(), ['reportStatus' => 'clarification', 'clarification' => 'Which period?'], 'en', 'request-a');
        $this->assertSame('Which period?', $response['reply']);
    }

    public function test_execution_errors_and_malformed_reports_do_not_expose_database_details(): void
    {
        $this->enableService();
        $executor = Mockery::mock(SqlReportExecutor::class);
        $executor->shouldReceive('execute')->once()->andThrow(new RuntimeException('password=secret SELECT private_table'));
        $service = new SqlReportService(app(SqlReportCatalog::class), app(SqlReportValidator::class), $executor);
        $response = $service->answer($this->actor(), ['reportStatus' => 'query', 'sql' => 'SELECT number FROM finance_invoices', 'parameters' => []], 'en', 'request-a');
        $this->assertStringNotContainsString('secret', json_encode($response));
        $response = $service->answer($this->actor(), ['reportStatus' => 'query', 'sql' => ['invalid']], 'en', 'request-b');
        $this->assertSame('unsupported', $response['metadata']['intent']);
    }

    public function test_row_limit_wraps_queries_instead_of_changing_aggregate_inputs(): void
    {
        $query = $this->compile('SELECT SUM(balance) AS balance FROM finance_invoices');
        $this->assertStringEndsWith('LIMIT 3', $query['sql']);
        $this->assertEquals(225, DB::connection('ai_readonly')->select($query['sql'], $query['bindings'])[0]->balance);
    }

    public function test_mysql_seeder_rejects_postgresql_without_changing_accounts(): void
    {
        config(['database.connections.ai_readonly.driver' => 'pgsql']);
        $this->expectException(RuntimeException::class);
        (new CreateAiReadonlyUserSeeder)->run();
    }

    #[DataProvider('unsafeGrants')]
    public function test_mysql_seeder_rejects_existing_accounts_with_excess_privileges(string $grant): void
    {
        $this->expectException(RuntimeException::class);
        (new CreateAiReadonlyUserSeeder)->verifyGrants([(object) ['grant' => $grant]], 'crm', ['CustomerInvoice']);
    }

    public static function unsafeGrants(): array
    {
        return [['GRANT ALL PRIVILEGES ON `crm`.* TO `ai_reports`@`localhost`'],
            ['GRANT SELECT ON `other`.`CustomerInvoice` TO `ai_reports`@`localhost`'],
            ['GRANT SELECT ON `crm`.`User` TO `ai_reports`@`localhost`'],
            ['GRANT SELECT ON `crm`.`CustomerInvoice` TO `ai_reports`@`localhost` WITH GRANT OPTION']];
    }

    public function test_rejected_leave_reporting_preserves_status_and_tenant_filters(): void
    {
        DB::connection('ai_readonly')->getSchemaBuilder()->create('AtlasHrLeaveRequest', function (Blueprint $table): void {
            $table->string('id');
            $table->string('accountBookId');
            $table->string('status');
            $table->date('startDate');
        });
        DB::connection('ai_readonly')->table('AtlasHrLeaveRequest')->insert([
            ['id' => 'a', 'accountBookId' => 'company-a', 'status' => 'REJECTED', 'startDate' => '2026-01-01'],
            ['id' => 'b', 'accountBookId' => 'company-a', 'status' => 'APPROVED', 'startDate' => '2026-01-01'],
            ['id' => 'c', 'accountBookId' => 'company-b', 'status' => 'REJECTED', 'startDate' => '2026-01-01'],
        ]);
        $query = $this->compile('SELECT id, status FROM hr_leave WHERE status = :status', [['name' => 'status', 'value' => 'REJECTED']]);
        $rows = DB::connection('ai_readonly')->select($query['sql'], $query['bindings']);
        $this->assertCount(1, $rows);
        $this->assertSame('a', $rows[0]->id);
        $this->enableService();
        $executor = Mockery::mock(SqlReportExecutor::class);
        $executor->shouldReceive('execute')->once()->andReturn(['rows' => array_map(fn ($row): array => (array) $row, $rows), 'truncated' => false]);
        $response = (new SqlReportService(app(SqlReportCatalog::class), app(SqlReportValidator::class), $executor))->answer($this->actor(), [
            'reportStatus' => 'query', 'sql' => 'SELECT id, status FROM hr_leave WHERE status = :status',
            'parameters' => [['name' => 'status', 'value' => 'REJECTED']],
        ], 'en', 'leave-report-display');
        $this->assertTrue($response['metadata']['report']['contains_leave_requests']);
        $this->assertSame('a', $response['metadata']['data']['report'][0]['id']);
    }

    public function test_postgres_date_functions_and_aggregate_expressions_are_validated(): void
    {
        $query = $this->compile("SELECT date_trunc('month', date)::date AS month, COALESCE(SUM(balance), 0) AS outstanding FROM finance_invoices WHERE date >= CURRENT_DATE - INTERVAL '3 months' GROUP BY date_trunc('month', date) ORDER BY month");
        $this->assertSame(['finance_invoices'], $query['sources']);
    }

    #[DataProvider('invoiceQuestions')]
    public function test_openai_generates_the_reporting_contract_for_english_and_malay(string $question, string $language, bool $omitUnusedMetadata = false): void
    {
        $this->enableService();
        config(['services.openai.api_key' => 'test-only', 'assistant.decisions.enabled' => false]);
        Http::preventStrayRequests();
        $arguments = ['reportStatus' => 'query', 'sql' => 'SELECT number, balance FROM finance_invoices WHERE balance > :minimum',
            'parameters' => [['name' => 'minimum', 'value' => 0]]];
        $response = [
            'reply' => 'Preparing report.', 'intent' => 'readonly_report', 'action_name' => 'report.sql.v1', 'schema_version' => 1,
            'arguments' => $arguments, 'missing_fields' => [], 'candidate_selections' => [], 'warnings' => [], 'requires_confirmation' => false,
        ];
        if ($omitUnusedMetadata) {
            $response = array_diff_key($response, array_flip(['missing_fields', 'candidate_selections', 'warnings', 'requires_confirmation']));
        }
        Http::fake(['api.openai.com/v1/responses' => Http::response(['output_text' => json_encode($response), 'usage' => ['input_tokens' => 100, 'output_tokens' => 50]])]);
        $context = ['sql_reporting' => app(SqlReportCatalog::class)->context($this->actor(), $question)];
        $generated = app(OpenAiResponsesModelClient::class)->interpret($question, $context);
        $this->assertSame('report.sql.v1', $generated['response']['action_name']);
        $this->assertSame([], $generated['response']['missing_fields']);
        $this->assertSame([], $generated['response']['candidate_selections']);
        $this->assertSame([], $generated['response']['warnings']);
        $this->assertFalse($generated['response']['requires_confirmation']);
        $query = $this->compile($generated['response']['arguments']['sql'], $arguments['parameters']);
        $rows = DB::connection('ai_readonly')->select($query['sql'], $query['bindings']);
        $this->assertCount(2, $rows);
        $this->assertSame('INV-A1', $rows[0]->number);
        Http::assertSent(fn ($request): bool => str_contains($request['input'], $question)
            && $request['text']['format']['type'] === 'json_schema'
            && str_contains($request['instructions'], 'English or Malay')
            && str_contains($request['instructions'], 'a supplied date range applies to invoice date')
            && str_contains($request['instructions'], 'outstanding means every status except PAID and VOID')
            && str_contains($request['instructions'], 'even if balance is zero')
            && str_contains($request['instructions'], 'case-insensitive substring matching')
            && str_contains($request['instructions'], 'Employee read searches follow the same case-insensitive wildcard rules')
            && str_contains($request['instructions'], 'any matching word is sufficient')
            && str_contains($request['instructions'], 'The customer source column is name, not customerName')
            && str_contains($request['instructions'], 'never repeat a clarification'));
    }

    public function test_pending_leave_response_defaults_unused_metadata_without_changing_its_action(): void
    {
        config(['services.openai.api_key' => 'test-only', 'assistant.decisions.enabled' => false]);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/v1/responses' => Http::response(['output_text' => json_encode([
            'reply' => 'Here are the pending leaves.', 'intent' => 'leave_pending',
            'action_name' => 'leave.pending.v1', 'schema_version' => 1, 'arguments' => [],
        ])])]);
        $generated = app(OpenAiResponsesModelClient::class)->interpret('ok can show me all pending leaves', []);
        $this->assertSame('leave.pending.v1', $generated['response']['action_name']);
        Http::assertSent(fn ($request): bool => str_contains($request['instructions'], 'An approval queue is not the same as all pending leave records'));
        $this->assertSame([], $generated['response']['missing_fields']);
        $this->assertSame([], $generated['response']['candidate_selections']);
        $this->assertSame([], $generated['response']['warnings']);
        $this->assertFalse($generated['response']['requires_confirmation']);
    }

    #[DataProvider('leaveActionContracts')]
    public function test_openai_leave_action_contracts_keep_validated_parameters_and_require_confirmation(string $question, string $action, array $arguments): void
    {
        config(['services.openai.api_key' => 'test-only', 'assistant.decisions.enabled' => false]);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/v1/responses' => Http::response(['output_text' => json_encode([
            'reply' => 'Review the proposed action.', 'intent' => 'leave_action', 'action_name' => $action, 'schema_version' => 1, 'arguments' => $arguments,
        ])])]);
        $generated = app(OpenAiResponsesModelClient::class)->interpret($question, ['leave_actions' => ['policies' => [['name' => 'Sick']]]]);
        $this->assertSame($action, $generated['response']['action_name']);
        $this->assertSame($arguments, $generated['response']['arguments']);
        $this->assertTrue($generated['response']['requires_confirmation']);
        $this->assertSame([], $generated['response']['missing_fields']);
    }

    public static function leaveActionContracts(): array
    {
        $claim = ['employeeName' => 'Amina', 'claimDate' => '2026-10-26', 'category' => 'Travel', 'amount' => 85, 'description' => 'Airport transfer'];
        $apply = ['employeeName' => 'Amina', 'leaveType' => 'Sick', 'startDate' => '2026-11-16', 'endDate' => '2026-11-17'];
        $requestId = '44444444-4444-4444-8444-444444444444';

        return [
            ['Submit a travel claim for Amina for RM85.', 'claim.apply.v1', $claim],
            ['Mohon tuntutan perjalanan untuk Amina sebanyak RM85.', 'claim.apply.v1', $claim],
            ['Approve this claim.', 'claim.decide.v1', ['requestId' => $requestId, 'decision' => 'APPROVED']],
            ['Luluskan tuntutan ini.', 'claim.decide.v1', ['requestId' => $requestId, 'decision' => 'APPROVED']],
            ['Reject this claim because the receipt is invalid.', 'claim.decide.v1', ['requestId' => $requestId, 'decision' => 'REJECTED', 'reason' => 'Invalid receipt.']],
            ['Tolak tuntutan kerana resit tidak sah.', 'claim.decide.v1', ['requestId' => $requestId, 'decision' => 'REJECTED', 'reason' => 'Resit tidak sah.']],
            ['Open October 2026 payroll.', 'payroll.period.open.v1', ['year' => 2026, 'month' => 10]],
            ['Buka tempoh gaji Oktober 2026.', 'payroll.period.open.v1', ['year' => 2026, 'month' => 10]],
            ['Save reviewed payroll figures for Amina in October 2026.', 'payroll.line.save.v1', ['year' => 2026, 'month' => 10, 'employeeName' => 'Amina', 'grossWages' => 1000]],
            ['Apply sick leave for Amina from 16 November to 17 November 2026.', 'leave.apply.v1', $apply],
            ['Tolong mohon cuti sakit untuk Amina dari 16 November hingga 17 November 2026.', 'leave.apply.v1', $apply],
            ['Approve this leave request.', 'leave.decide.v1', ['requestId' => $requestId, 'decision' => 'APPROVED']],
            ['Luluskan permohonan cuti ini.', 'leave.decide.v1', ['requestId' => $requestId, 'decision' => 'APPROVED']],
            ['Reject this leave because the balance is insufficient.', 'leave.decide.v1', ['requestId' => $requestId, 'decision' => 'REJECTED', 'reason' => 'Insufficient balance.']],
            ['Tolak cuti ini kerana baki cuti tidak mencukupi.', 'leave.decide.v1', ['requestId' => $requestId, 'decision' => 'REJECTED', 'reason' => 'Baki cuti tidak mencukupi.']],
        ];
    }

    public static function invoiceQuestions(): array
    {
        return [['Show me outstanding invoices.', 'en'], ['Berikan saya senarai invois yang belum dibayar.', 'ms'],
            ['How many travel bookings do we have in each status?', 'en', true]];
    }

    #[DataProvider('badModelReplies')]
    public function test_openai_failures_do_not_reach_query_execution(int $status, string $content): void
    {
        config(['services.openai.api_key' => 'test-only', 'assistant.decisions.enabled' => false]);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/v1/responses' => Http::response(['output_text' => $content], $status)]);
        $this->expectException(\Throwable::class);
        app(OpenAiResponsesModelClient::class)->interpret('Show invoices', ['sql_reporting' => ['available' => true]]);
    }

    public static function badModelReplies(): array
    {
        return [[500, ''], [200, 'not-json'], [200, 'null']];
    }

    public function test_empty_and_truncated_results_are_not_claimed_to_be_complete_totals(): void
    {
        $this->enableService();
        $executor = Mockery::mock(SqlReportExecutor::class);
        $executor->shouldReceive('execute')->once()->andReturn(['rows' => [], 'truncated' => false]);
        $executor->shouldReceive('execute')->once()->andReturn(['rows' => [['balance' => 75]], 'truncated' => true]);
        $service = new SqlReportService(app(SqlReportCatalog::class), app(SqlReportValidator::class), $executor);
        $arguments = ['reportStatus' => 'query', 'sql' => 'SELECT balance FROM finance_invoices', 'parameters' => []];
        $this->assertStringContainsString('No matching records', $service->answer($this->actor(), $arguments, 'en', 'a')['reply']);
        $response = $service->answer($this->actor(), $arguments, 'en', 'b');
        $this->assertTrue($response['metadata']['report']['truncated']);
        $this->assertStringContainsString('not the total count', $response['reply']);
    }

    public function test_rate_limiting_rejects_reports_before_execution(): void
    {
        $this->enableService();
        config(['sql_reporting.requests_per_minute' => 1]);
        RateLimiter::hit('ai-sql:company-a:user-a', 60);
        $executor = Mockery::mock(SqlReportExecutor::class);
        $executor->shouldNotReceive('execute');
        $response = (new SqlReportService(app(SqlReportCatalog::class), app(SqlReportValidator::class), $executor))
            ->answer($this->actor(), ['reportStatus' => 'query', 'sql' => 'SELECT * FROM finance_invoices', 'parameters' => []], 'en', 'a');
        $this->assertSame('unsupported', $response['metadata']['intent']);
    }

    #[DataProvider('boundedResults')]
    public function test_executor_enforces_transaction_timeout_and_result_limits(array $rows, int $expectedRows): void
    {
        config(['sql_reporting.timeout_ms' => 250, 'sql_reporting.schema' => 'public', 'sql_reporting.max_result_bytes' => 1024]);
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->andReturn('pgsql');
        $connection->shouldReceive('getConfig')->with('username')->andReturn('ai_test');
        $connection->shouldReceive('disableQueryLog')->once();
        $connection->shouldReceive('transaction')->once()->andReturnUsing(fn ($callback) => $callback());
        $connection->shouldReceive('statement')->once()->with('SET TRANSACTION READ ONLY')->andReturn(true);
        $connection->shouldReceive('select')->once()->with("SELECT pg_catalog.set_config('statement_timeout', ?, true)", ['250'])->andReturn([]);
        $connection->shouldReceive('select')->with("SELECT pg_catalog.set_config('lock_timeout', '500ms', true)")->once()->andReturn([]);
        $connection->shouldReceive('select')->with("SELECT pg_catalog.set_config('search_path', 'pg_catalog', true)")->once()->andReturn([]);
        $connection->shouldReceive('select')->with("SELECT pg_catalog.set_config('standard_conforming_strings', 'on', true)")->once()->andReturn([]);
        $connection->shouldReceive('select')->with("SELECT pg_catalog.set_config('TimeZone', 'Asia/Kuala_Lumpur', true)")->once()->andReturn([]);
        $connection->shouldReceive('selectOne')->twice()->andReturn((object) ['unsafe' => 0]);
        $connection->shouldReceive('select')->with(Mockery::on(fn ($sql) => str_contains($sql, 'pg_class')), ['public'])->once()->andReturn([]);
        $connection->shouldReceive('cursor')->with('validated-query', [])->once()->andReturn(new \ArrayIterator($rows));
        DB::shouldReceive('connection')->with('ai_readonly')->once()->andReturn($connection);
        $result = (new SqlReportExecutor)->execute(['sql' => 'validated-query', 'bindings' => [], 'sources' => ['finance_invoices']]);
        $this->assertCount($expectedRows, $result['rows']);
        $this->assertTrue($result['truncated']);
    }

    public static function boundedResults(): array
    {
        return [
            'row cap' => [[(object) ['number' => 1], (object) ['number' => 2], (object) ['number' => 3]], 2],
            'byte cap' => [[(object) ['description' => str_repeat('x', 1100)]], 0],
        ];
    }

    public function test_profit_uses_only_posted_ledger_entries_and_same_company_accounts(): void
    {
        $connection = DB::connection('ai_readonly');
        $connection->getSchemaBuilder()->create('JournalEntry', function (Blueprint $table): void {
            $table->string('id');
            $table->string('accountBookId');
            $table->date('date');
            $table->string('status');
        });
        $connection->getSchemaBuilder()->create('Account', function (Blueprint $table): void {
            $table->string('id');
            $table->string('accountBookId');
            $table->string('currency');
            $table->string('code');
            $table->string('name');
            $table->string('type');
        });
        $connection->getSchemaBuilder()->create('JournalLine', function (Blueprint $table): void {
            $table->string('journalId');
            $table->string('accountId');
            $table->decimal('debit');
            $table->decimal('credit');
        });
        $connection->table('JournalEntry')->insert([
            ['id' => 'posted', 'accountBookId' => 'company-a', 'date' => '2026-01-01', 'status' => 'POSTED'],
            ['id' => 'draft', 'accountBookId' => 'company-a', 'date' => '2026-01-01', 'status' => 'DRAFT'],
            ['id' => 'other', 'accountBookId' => 'company-b', 'date' => '2026-01-01', 'status' => 'POSTED'],
        ]);
        foreach (['revenue' => ['company-a', 'REVENUE'], 'expense' => ['company-a', 'EXPENSE'], 'foreign' => ['company-b', 'REVENUE']] as $id => [$company, $type]) {
            $connection->table('Account')->insert(['id' => $id, 'accountBookId' => $company, 'currency' => 'MYR', 'code' => $id, 'name' => $id, 'type' => $type]);
        }
        $connection->table('JournalLine')->insert([
            ['journalId' => 'posted', 'accountId' => 'revenue', 'debit' => 0, 'credit' => 500],
            ['journalId' => 'posted', 'accountId' => 'expense', 'debit' => 200, 'credit' => 0],
            ['journalId' => 'draft', 'accountId' => 'revenue', 'debit' => 0, 'credit' => 9999],
            ['journalId' => 'other', 'accountId' => 'revenue', 'debit' => 0, 'credit' => 9999],
            ['journalId' => 'posted', 'accountId' => 'foreign', 'debit' => 0, 'credit' => 9999],
        ]);
        $query = $this->compile('SELECT currency, SUM(CASE WHEN "accountType" IN (\'REVENUE\', \'EXPENSE\') THEN credit - debit ELSE 0 END) AS profit FROM finance_ledger GROUP BY currency');
        $rows = $connection->select($query['sql'], $query['bindings']);
        $this->assertCount(1, $rows);
        $this->assertSame('MYR', $rows[0]->currency);
        $this->assertEquals(300, $rows[0]->profit);
    }

    #[DataProvider('invalidParameters')]
    public function test_parameter_sets_must_match_exactly(array $parameters): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->compile('SELECT number FROM finance_invoices WHERE balance > :minimum', $parameters);
    }

    public static function invalidParameters(): array
    {
        return [
            'missing' => [[]],
            'unexpected' => [[['name' => 'minimum', 'value' => 0], ['name' => 'other', 'value' => 1]]],
            'duplicate null' => [[['name' => 'minimum', 'value' => null], ['name' => 'minimum', 'value' => 0]]],
            'nonscalar' => [[['name' => 'minimum', 'value' => ['unsafe']]]],
        ];
    }

    public function test_executor_refuses_elevated_database_roles(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('selectOne')->once()->andReturn((object) ['unsafe' => 1]);
        $connection->shouldNotReceive('cursor');
        $this->expectException(RuntimeException::class);
        (new SqlReportExecutor)->assertRestrictedRole($connection);
    }

    public function test_mysql_seeder_reports_insufficient_provisioning_privileges_without_secrets(): void
    {
        config(['database.connections.ai_readonly' => ['driver' => 'mysql', 'username' => 'ai_reports', 'password' => 'Test-only-Password-123456789!', 'database' => 'crm'],
            'database.connections.ai_provisioning' => ['driver' => 'mysql', 'username' => 'provisioner', 'password' => 'provision-test-only', 'database' => 'crm'],
            'sql_reporting.provision_host' => 'localhost', 'sql_reporting.allowed_tables' => ['CustomerInvoice']]);
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('disableQueryLog')->once();
        $connection->shouldReceive('selectOne')->once()->andThrow(new RuntimeException('access denied: secret-password'));
        $connection->shouldNotReceive('unprepared');
        DB::shouldReceive('connection')->with('ai_provisioning')->once()->andReturn($connection);
        DB::shouldReceive('disconnect')->with('ai_account_verification')->once();
        $this->expectExceptionMessage('Read-only account provisioning could not be verified.');
        (new CreateAiReadonlyUserSeeder)->run();
    }

    public function test_mysql_seeder_reruns_without_resetting_or_recreating_an_existing_account(): void
    {
        config(['database.connections.ai_readonly' => ['driver' => 'mysql', 'username' => 'ai_reports', 'password' => 'Test-only-Password-123456789!', 'database' => 'crm'],
            'database.connections.ai_provisioning' => ['driver' => 'mysql', 'username' => 'provisioner', 'password' => 'test-only', 'database' => 'crm'],
            'sql_reporting.provision_host' => 'localhost', 'sql_reporting.allowed_tables' => ['CustomerInvoice']]);
        $pdo = Mockery::mock(\PDO::class);
        $pdo->shouldReceive('quote')->with('ai_reports')->twice()->andReturn("'ai_reports'");
        $pdo->shouldReceive('quote')->with('localhost')->twice()->andReturn("'localhost'");
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('disableQueryLog')->twice();
        $connection->shouldReceive('selectOne')->with('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', ['crm', 'CustomerInvoice'])->twice()->andReturn((object) ['TABLE_NAME' => 'CustomerInvoice']);
        $connection->shouldReceive('selectOne')->with('SELECT User FROM mysql.user WHERE User = ? AND Host = ?', ['ai_reports', 'localhost'])->twice()->andReturn((object) ['User' => 'ai_reports']);
        $connection->shouldReceive('getPdo')->twice()->andReturn($pdo);
        $connection->shouldReceive('select')->with("SHOW GRANTS FOR 'ai_reports'@'localhost'")->times(4)->andReturn([
            (object) ['grant' => "GRANT USAGE ON *.* TO 'ai_reports'@'localhost'"],
            (object) ['grant' => "GRANT SELECT ON `crm`.`CustomerInvoice` TO 'ai_reports'@'localhost'"],
        ]);
        $connection->shouldReceive('unprepared')->with("GRANT SELECT ON `crm`.`CustomerInvoice` TO 'ai_reports'@'localhost'")->twice()->andReturn(true);
        $verification = Mockery::mock(Connection::class);
        $verification->shouldReceive('disableQueryLog')->twice();
        $verification->shouldReceive('getPdo')->twice()->andReturn($pdo);
        DB::shouldReceive('connection')->with('ai_provisioning')->twice()->andReturn($connection);
        DB::shouldReceive('purge')->with('ai_account_verification')->twice();
        DB::shouldReceive('connection')->with('ai_account_verification')->twice()->andReturn($verification);
        DB::shouldReceive('disconnect')->with('ai_account_verification')->twice();
        (new CreateAiReadonlyUserSeeder)->run();
        (new CreateAiReadonlyUserSeeder)->run();
        $this->assertNull(config('database.connections.ai_account_verification'));
    }

    private function actor(): AssistantActor
    {
        $user = new User;
        $user->forceFill(['id' => 'user-a', 'name' => 'User A', 'role' => 'OWNER']);

        return new AssistantActor($user, 'company-a', 'OWNER');
    }

    /** @param list<array{name: string, value: mixed}> $parameters
     * @return array<string, mixed>
     */
    private function compile(string $sql, array $parameters = []): array
    {
        return app(SqlReportValidator::class)->validate($sql, $parameters, app(SqlReportCatalog::class)->authorized($this->actor()));
    }

    private function enableService(): void
    {
        // Keep the isolated SQLite catalog; only the executor is replaced in these orchestration tests.
        DB::connection('ai_readonly');
        config(['sql_reporting.enabled' => true, 'database.connections.ai_readonly.driver' => 'pgsql',
            'database.connections.ai_readonly.database' => 'test-reporting', 'database.connections.ai_readonly.username' => 'ai_test',
            'database.connections.ai_readonly.password' => 'test-only-not-a-real-password']);
    }
}
