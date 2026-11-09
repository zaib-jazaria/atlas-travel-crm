<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Services\Assistant\AssistantActorResolver;
use App\Services\Assistant\AssistantProposalExecutor;
use App\Services\Auth\AgencyAccess;
use App\Services\Auth\UserInvitationService;
use App\Services\Finance\GeneralLedgerService;
use App\Services\Hr\EmployeeAccessService;
use App\Services\Hr\PayrollWorkflowService;
use App\Support\AccessPermissions;
use App\Support\DocumentNumber;
use App\Support\RecordAccess;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\AgencyContextTestCase;

class TenantBoundaryTest extends AgencyContextTestCase
{
    /** @var array<string, string> */
    private array $records = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['TravelPackage', 'AtlasEmployee'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->text('created_by_id')->nullable();
                $table->date('created_at')->nullable();
                $table->foreign('created_by_id')->references('id')->on('User')->nullOnDelete();
            });
        }
        Schema::table('TravelPackage', function (Blueprint $table): void {
            foreach (['childWithBedListPrice', 'childWithoutBedListPrice', 'infantListPrice', 'singleListPrice'] as $field) {
                $table->decimal($field, 18, 2)->nullable();
            }
        });
        foreach (['a', 'b'] as $suffix) {
            $companyId = $this->agencies->id('agency-'.$suffix);
            $admin = Role::query()->where('accountBookId', $companyId)->where('name', 'ADMIN')->sole();
            foreach (AccessPermissions::all() as $key => $label) {
                $permission = Permission::firstOrCreate(['accountBookId' => $companyId, 'name' => $key], ['display_name' => $label]);
                $admin->permissions()->syncWithoutDetaching([$permission->id]);
            }
            DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-'.$suffix))->update(['role_id' => $admin->id]);
            $packageId = $this->records['package-'.$suffix] = (string) Str::uuid();
            DB::table('TravelPackage')->insert(['id' => $packageId, 'accountBookId' => $companyId, 'code' => 'PKG',
                'name' => 'Package '.$suffix, 'destination' => 'Malaysia', 'durationDays' => 3, 'durationNights' => 2,
                'listPrice' => 100, 'createdAt' => now(), 'updatedAt' => now()]);
            $dayId = $this->records['day-'.$suffix] = (string) Str::uuid();
            DB::table('TravelItineraryDay')->insert(['id' => $dayId, 'packageId' => $packageId, 'dayNumber' => 1,
                'title' => 'Private itinerary '.$suffix, 'description' => 'Private description', 'createdAt' => now(), 'updatedAt' => now()]);
            $customerId = $this->records['customer-'.$suffix] = (string) Str::uuid();
            DB::table('Customer')->insert(['id' => $customerId, 'accountBookId' => $companyId, 'code' => 'C1', 'name' => 'Customer '.$suffix, 'createdAt' => now(), 'updatedAt' => now()]);
            $invoiceId = $this->records['invoice-'.$suffix] = (string) Str::uuid();
            DB::table('CustomerInvoice')->insert(['id' => $invoiceId, 'accountBookId' => $companyId, 'customerId' => $customerId,
                'number' => 'INV-1', 'date' => '2026-01-01', 'dueDate' => '2026-02-01', 'createdAt' => now(), 'updatedAt' => now()]);
        }
        $this->agency('a');
    }

    private function agency(string $suffix): void
    {
        $this->actingAs($this->agencies->user('user-'.$suffix))->withSession(['atlas_account_book_id' => $this->agencies->id('agency-'.$suffix)]);
    }

    public function test_both_agencies_reject_foreign_reads_updates_and_deletes(): void
    {
        foreach (['a' => 'b', 'b' => 'a'] as $own => $foreign) {
            $this->agency($own);
            $package = $this->records['package-'.$foreign];
            $this->get('/travel/packages/'.$package.'/details')->assertNotFound();
            $this->put('/travel/packages/'.$package, [])->assertNotFound();
            $this->delete('/travel/packages/'.$package)->assertNotFound();
            $this->get('/hr/employees/'.$this->agencies->id('employee-'.$foreign).'/edit')->assertNotFound();
            $this->post('/hr/employees/'.$this->agencies->id('employee-'.$foreign).'/terminate')->assertNotFound();
            $this->get('/finance/invoices/'.$this->records['invoice-'.$foreign])->assertNotFound();
            $this->get('/travel/packages/'.$this->records['package-'.$own].'/details')->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('package.name', 'Package '.$own)->has('days', 1));
        }
        $this->assertSame(2, DB::table('TravelPackage')->where('active', true)->count());
        $this->assertSame(4, DB::table('AtlasEmployee')->where('employmentStatus', 'ACTIVE')->count());
    }

    public function test_child_ids_must_belong_to_the_selected_agencys_parent(): void
    {
        foreach (['a' => 'b', 'b' => 'a'] as $own => $foreign) {
            $this->agency($own);
            $this->delete('/travel/packages/'.$this->records['package-'.$own].'/itinerary/'.$this->records['day-'.$foreign])->assertNotFound();
            $this->post('/travel/packages/'.$this->records['package-'.$own].'/itinerary', ['dayId' => $this->records['day-'.$foreign],
                'dayNumber' => 1, 'title' => 'Changed', 'description' => 'Changed'])->assertNotFound();
        }
        $this->assertSame(2, DB::table('TravelItineraryDay')->where('description', 'Private description')->count());
        $this->delete('/travel/packages/'.$this->records['package-b'].'/itinerary/'.$this->records['day-b'])->assertRedirect();
        $this->assertDatabaseMissing('TravelItineraryDay', ['id' => $this->records['day-b']]);
    }

    public function test_staff_selectors_require_membership_even_for_a_primary_agency_user(): void
    {
        $access = app(AgencyAccess::class);
        $this->assertEqualsCanonicalizing([$this->agencies->id('user-a'), $this->agencies->id('shared-user')], $access->users($this->agencies->id('agency-a'))->pluck('id')->all());
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-a'))->update(['active' => false]);
        $this->assertNotContains($this->agencies->id('user-a'), $access->users($this->agencies->id('agency-a'))->pluck('id')->all());
        $this->assertNotContains($this->agencies->id('shared-user'), $access->users($this->agencies->id('agency-b'))->pluck('id')->all());
    }

    public function test_employee_relationships_reject_foreign_branches_and_nonmember_users(): void
    {
        $data = ['employeeNo' => 'NEW', 'fullName' => 'New employee', 'email' => 'new@example.test', 'employmentStatus' => 'ACTIVE', 'citizenship' => 'MY'];
        $this->post('/hr/employees', [...$data, 'branchId' => $this->agencies->id('branch-b'), 'managerUserId' => $this->agencies->id('user-b')])
            ->assertSessionHasErrors(['branchId', 'managerUserId']);
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-a'))->update(['active' => false]);
        $this->actingAs($this->agencies->user('shared-user'));
        $this->post('/hr/employees', [...$data, 'userId' => $this->agencies->id('user-a')])->assertSessionHasErrors('userId');
        $this->assertDatabaseMissing('AtlasEmployee', ['employeeNo' => 'NEW']);
    }

    public function test_legacy_shared_identity_termination_does_not_mutate_the_foreign_membership(): void
    {
        $this->post('/hr/employees/'.$this->agencies->id('shared-employee-a').'/terminate')->assertRedirect();
        $this->assertDatabaseHas('User', ['id' => $this->agencies->id('shared-user'), 'active' => true]);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => $this->agencies->id('shared-a'), 'active' => false]);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => $this->agencies->id('shared-b'), 'active' => true]);
        $this->assertSame(403, $this->contextFor('shared-user', 'agency-a')['status']);
        $this->assertSame(403, $this->contextFor('shared-user', 'agency-b')['status']);
    }

    public function test_single_agency_employee_termination_still_disables_the_login(): void
    {
        $this->actingAs($this->agencies->user('shared-user'));
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('inactive-membership'))->delete();
        $this->post('/hr/employees/'.$this->agencies->id('employee-a').'/terminate')->assertRedirect();
        $this->assertDatabaseHas('User', ['id' => $this->agencies->id('user-a'), 'active' => false]);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => $this->agencies->id('membership-a'), 'active' => false]);
    }

    public function test_termination_service_cannot_disable_a_foreign_identity(): void
    {
        try {
            app(EmployeeAccessService::class)->disable($this->agencies->id('agency-a'), $this->agencies->id('user-b'));
            $this->fail('A foreign identity must be rejected.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
        $this->assertDatabaseHas('User', ['id' => $this->agencies->id('user-b'), 'active' => true]);
    }

    public function test_payroll_rejects_foreign_runs_and_employees_without_writing_lines(): void
    {
        $values = array_fill_keys(PayrollWorkflowService::LINE_AMOUNTS, '0.00');
        foreach ([['payroll-b', 'employee-a', 404], ['payroll-a', 'employee-b', 422]] as [$run, $employee, $status]) {
            $this->post('/hr/payroll/periods/'.$this->agencies->id($run).'/lines', [...$values,
                'employeeId' => $this->agencies->id($employee), 'grossWages' => '100.00'])->assertStatus($status);
        }
        $this->assertSame(2, DB::table('AtlasPayrollLine')->count());
        $this->post('/hr/payroll/periods/'.$this->agencies->id('payroll-a').'/lines', [...$values,
            'employeeId' => $this->agencies->id('employee-a'), 'grossWages' => '100.00'])->assertRedirect();
    }

    public function test_invoice_creation_rejects_a_foreign_customer(): void
    {
        $this->post('/finance/invoices', ['partyId' => $this->records['customer-b'], 'date' => '2026-01-01',
            'dueDate' => '2026-02-01', 'currency' => 'MYR', 'lines' => [['description' => 'Test', 'quantity' => 1, 'unitPrice' => '100.00']]])->assertStatus(422);
        $this->assertSame(2, DB::table('CustomerInvoice')->count());
    }

    public function test_record_scope_always_isolates_agency_administrators(): void
    {
        $request = Request::create('/');
        $request->attributes->set('atlas.company', (object) ['id' => $this->agencies->id('agency-a')]);
        $request->attributes->set('atlas.record_admin', true);
        $this->assertSame([$this->records['package-a']], RecordAccess::table($request, 'TravelPackage')->pluck('id')->all());
        $this->assertSame(0, RecordAccess::table($request, 'TravelPackage')->where('accountBookId', $this->agencies->id('agency-b'))->count());
    }

    public function test_invalid_switch_without_an_existing_session_does_not_silently_choose_another_agency(): void
    {
        $this->flushSession();
        $this->post('/company/switch', ['company_id' => $this->agencies->id('agency-b')])->assertForbidden();
        $this->assertNull(session('atlas_account_book_id'));
    }

    public function test_platform_owner_flag_does_not_authorize_agency_access(): void
    {
        DB::table('User')->where('id', $this->agencies->id('user-a'))->update(['is_platform_owner' => true]);
        $this->assertSame(403, $this->contextFor('user-a', 'agency-b')['status']);
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-a'))->delete();
        $this->assertSame(403, $this->contextFor('user-a', 'agency-a')['status']);
    }

    public function test_no_selected_context_means_no_global_permission_fallback(): void
    {
        $this->flushSession();
        app('request')->attributes->remove('atlas.company');
        $this->assertFalse($this->agencies->user('user-a')->hasPermission('users.users.manage'));
        $this->assertTrue($this->agencies->user('user-a')->hasPermission('users.users.manage', $this->agencies->id('agency-a')));
    }

    public function test_document_number_service_rejects_a_foreign_branch_before_allocating(): void
    {
        $this->expectException(ValidationException::class);
        app(DocumentNumber::class)->next($this->agencies->id('agency-a'), 'INV', 5, $this->agencies->id('branch-b'));
    }

    public function test_reports_do_not_follow_a_foreign_customer_link_even_in_legacy_inconsistent_data(): void
    {
        $url = '/finance/reports?report=sales-by-customer&from=2026-01-01&to=2026-12-31';
        $this->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 1)->where('rows.0.partyName', 'Customer a'));
        $this->get('/finance/invoices/'.$this->records['invoice-a'])->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('party.name', 'Customer a'));
        DB::table('CustomerInvoice')->where('id', $this->records['invoice-a'])->update(['customerId' => $this->records['customer-b']]);
        $this->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 0));
        $this->get('/finance/invoices/'.$this->records['invoice-b'])->assertNotFound();
    }

    public function test_payroll_approval_rejects_a_legacy_line_linked_to_a_foreign_employee(): void
    {
        DB::table('AtlasPayrollLine')->where('id', $this->agencies->id('payroll-line-a'))->update(['employeeId' => $this->agencies->id('employee-b')]);
        $this->actingAs($this->agencies->user('shared-user'))->post('/hr/payroll/periods/'.$this->agencies->id('payroll-a').'/approve')->assertStatus(422);
        $this->assertDatabaseHas('AtlasPayrollRun', ['id' => $this->agencies->id('payroll-a'), 'status' => 'DRAFT']);
    }

    public function test_inactive_user_is_rejected_even_with_an_active_membership_and_session(): void
    {
        DB::table('User')->where('id', $this->agencies->id('user-a'))->update(['active' => false]);
        $this->get('/travel/packages/'.$this->records['package-a'].'/details')->assertRedirect('/login');
    }

    public function test_invitation_cannot_activate_an_identity_after_its_membership_is_removed(): void
    {
        $user = $this->agencies->user('user-a');
        $user->forceFill(['active' => false])->save();
        $url = app(UserInvitationService::class)->issue($user);
        $token = basename($url);
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-a'))->delete();
        $before = $user->passwordHash;
        $this->assertNull(app(UserInvitationService::class)->recipient($token));
        try {
            app(UserInvitationService::class)->accept($token, 'ReplacementPassword123!');
            $this->fail('An invitation must not recreate agency access.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('invitation', $exception->errors());
        }
        $this->assertDatabaseHas('User', ['id' => $user->id, 'active' => false, 'passwordHash' => $before]);
        $this->assertDatabaseHas('AtlasUserInvitation', ['userId' => $user->id, 'acceptedAt' => null]);
    }

    public function test_journal_posting_rejects_a_foreign_account_and_preserves_existing_entries(): void
    {
        DB::table('FiscalYear')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $this->agencies->id('agency-a'),
            'year' => 2026, 'startDate' => '2026-01-01', 'endDate' => '2026-12-31', 'closed' => false]);
        try {
            app(GeneralLedgerService::class)->post($this->agencies->id('agency-a'), '2026-03-01', 'Rejected cross-agency journal', null, [
                ['accountId' => $this->agencies->id('account-a'), 'debitCents' => 10000, 'creditCents' => 0],
                ['accountId' => $this->agencies->id('account-b'), 'debitCents' => 0, 'creditCents' => 10000],
            ]);
            $this->fail('A journal must not link an account from another agency.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('lines', $exception->errors());
        }
        $this->assertDatabaseCount('JournalEntry', 2);
        $this->assertDatabaseCount('JournalLine', 2);
    }

    #[DataProvider('assistantParentEdges')]
    public function test_background_proposals_cannot_follow_foreign_parent_links(string $edge): void
    {
        Schema::create('atlas_ai_conversations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('account_book_id');
            $table->string('user_id');
            $table->foreign('account_book_id')->references('id')->on('AccountBook');
            $table->foreign('user_id')->references('id')->on('User');
        });
        Schema::create('atlas_ai_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('conversation_id');
            $table->foreign('conversation_id')->references('id')->on('atlas_ai_conversations');
        });
        Schema::create('atlas_ai_tasks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('account_book_id');
            $table->string('requesting_user_id');
            $table->uuid('conversation_id');
            $table->foreign('account_book_id')->references('id')->on('AccountBook');
            $table->foreign('requesting_user_id')->references('id')->on('User');
            $table->foreign('conversation_id')->references('id')->on('atlas_ai_conversations');
        });
        Schema::create('atlas_ai_proposals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('account_book_id');
            $table->string('requesting_user_id');
            $table->uuid('conversation_id');
            $table->uuid('message_id');
            $table->uuid('task_id')->nullable();
            $table->string('status');
            $table->foreign('account_book_id')->references('id')->on('AccountBook');
            $table->foreign('requesting_user_id')->references('id')->on('User');
            $table->foreign('conversation_id')->references('id')->on('atlas_ai_conversations');
            $table->foreign('message_id')->references('id')->on('atlas_ai_messages');
            $table->foreign('task_id')->references('id')->on('atlas_ai_tasks');
        });
        $ids = [];
        foreach (['a', 'b'] as $suffix) {
            foreach (['conversation', 'message', 'task'] as $kind) {
                $ids[$kind.'-'.$suffix] = (string) Str::uuid();
            }
            DB::table('atlas_ai_conversations')->insert(['id' => $ids['conversation-'.$suffix], 'account_book_id' => $this->agencies->id('agency-'.$suffix), 'user_id' => $this->agencies->id('user-'.$suffix)]);
            DB::table('atlas_ai_messages')->insert(['id' => $ids['message-'.$suffix], 'conversation_id' => $ids['conversation-'.$suffix]]);
            DB::table('atlas_ai_tasks')->insert(['id' => $ids['task-'.$suffix], 'conversation_id' => $ids['conversation-'.$suffix],
                'account_book_id' => $this->agencies->id('agency-'.$suffix), 'requesting_user_id' => $this->agencies->id('user-'.$suffix)]);
        }
        $proposalId = (string) Str::uuid();
        $proposal = ['id' => $proposalId, 'account_book_id' => $this->agencies->id('agency-a'), 'requesting_user_id' => $this->agencies->id('user-a'),
            'conversation_id' => $ids['conversation-a'], 'message_id' => $ids['message-a'], 'task_id' => $ids['task-a'], 'status' => 'APPROVED'];
        app(AssistantActorResolver::class)->assertProposalContext((object) $proposal);
        $proposal[$edge.'_id'] = $ids[$edge.'-b'];
        DB::table('atlas_ai_proposals')->insert($proposal);
        try {
            app(AssistantProposalExecutor::class)->execute($proposalId);
            $this->fail('A background job must not cross agency parent links.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('atlas_ai_messages', 2);
        $this->assertDatabaseCount('atlas_ai_tasks', 2);
        $this->assertDatabaseHas('atlas_ai_proposals', ['id' => $proposalId, 'status' => 'APPROVED']);
    }

    public static function assistantParentEdges(): array
    {
        return [['conversation'], ['message'], ['task']];
    }

    public function test_deactivating_a_pending_primary_membership_revokes_its_setup_token(): void
    {
        $user = $this->agencies->user('user-a');
        $user->forceFill(['active' => false])->save();
        $url = app(UserInvitationService::class)->issue($user);
        $admin = Role::query()->where('accountBookId', $this->agencies->id('agency-a'))->where('name', 'ADMIN')->sole();
        $this->actingAs($this->agencies->user('shared-user'))->put('/users/users/'.$user->id, [
            'name' => $user->name, 'email' => $user->email, 'role_id' => $admin->id, 'active' => false,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('AtlasUserInvitation', ['userId' => $user->id]);
        $this->assertNull(app(UserInvitationService::class)->recipient(basename($url)));
    }

    public function test_background_actor_resolution_rejects_revoked_membership(): void
    {
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-b'))->update(['active' => false]);
        $this->expectException(AccessDeniedHttpException::class);
        app(AssistantActorResolver::class)->resolve($this->agencies->id('user-b'), $this->agencies->id('agency-b'));
    }
}
