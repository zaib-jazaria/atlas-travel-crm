<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class AtlasAccessTest extends TestCase
{
    public function test_existing_node_bcrypt_password_can_sign_in_with_mixed_case_email(): void
    {
        $user = $this->seedCompanies();
        $nodeHash = '$2a$'.substr(password_hash('test-password', PASSWORD_BCRYPT), 4);
        DB::table('User')->where('id', $user->id)->update(['passwordHash' => $nodeHash]);

        $this->post('/login', ['email' => strtoupper($user->email), 'password' => 'test-password'])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->assertSame($nodeHash, DB::table('User')->where('id', $user->id)->value('passwordHash'));
    }

    public function test_staff_sees_only_own_company_enquiries(): void
    {
        $user = $this->seedCompanies();
        $response = $this->actingAs($user)->get('/modules/travel/enquiries');

        $response->assertOk()->assertSee('EN-OWN')->assertDontSee('EN-OTHER');
    }

    public function test_staff_cannot_open_another_company_enquiry(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->get('/travel/enquiries/enquiry-other/edit')->assertNotFound();
    }

    public function test_staff_cannot_open_finance_records(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->get('/modules/finance/invoices')->assertForbidden();
    }

    public function test_staff_can_create_an_enquiry_only_in_their_company(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->post('/travel/enquiries', [
            'customerName' => 'New Lead', 'travelers' => 2, 'status' => 'NEW',
        ])->assertRedirect('/modules/travel/enquiries');

        $created = DB::table('TravelEnquiry')->where('customerName', 'New Lead')->first();
        $this->assertNotNull($created);
        $this->assertSame('company-own', $created->accountBookId);
        $this->assertSame('staff-own', $created->assignedToUserId);
    }

    public function test_enquiry_form_accepts_day_month_year_dates_and_rejects_iso_input(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->post('/travel/enquiries', [
            'customerName' => 'Dated Lead', 'travelers' => 1, 'status' => 'NEW',
            'requestedTravelDate' => '20/11/2026', 'followUpAt' => '05/11/2026 09:30',
        ])->assertRedirect('/modules/travel/enquiries');
        $this->assertDatabaseHas('TravelEnquiry', ['customerName' => 'Dated Lead', 'requestedTravelDate' => '2026-11-20']);
        $this->assertSame('2026-11-05 01:30:00', DB::table('TravelEnquiry')->where('customerName', 'Dated Lead')->value('followUpAt'));

        $enquiryId = DB::table('TravelEnquiry')->where('customerName', 'Dated Lead')->value('id');
        $this->actingAs($user)->put('/travel/enquiries/'.$enquiryId, [
            'customerName' => 'Dated Lead', 'travelers' => 1, 'status' => 'CONTACTED',
            'requestedTravelDate' => '21/11/2026', 'followUpAt' => '06/11/2026 10:15',
        ])->assertRedirect('/modules/travel/enquiries');
        $this->assertDatabaseHas('TravelEnquiry', ['id' => $enquiryId, 'requestedTravelDate' => '2026-11-21',
            'followUpAt' => '2026-11-06 02:15:00']);
        $this->actingAs($user)->get('/modules/travel/enquiries')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Modules/Resource')
                ->where('columns', fn ($columns): bool => $columns[4] === 'requestedTravelDate'
                    && $columns[5] === 'status' && ! $columns->contains('followUpAt')));

        $this->actingAs($user)->post('/travel/enquiries', [
            'customerName' => 'Wrong Date', 'travelers' => 1, 'status' => 'NEW',
            'requestedTravelDate' => '2026-11-20', 'followUpAt' => '2026-11-05 09:30',
        ])->assertSessionHasErrors(['requestedTravelDate', 'followUpAt']);
        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Wrong Date']);
    }

    public function test_enquiry_import_saves_valid_rows_in_the_current_company(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'First Lead', 'travelers' => 2, 'status' => 'CONTACTED', 'email' => 'FIRST@EXAMPLE.TEST',
                'requestedTravelDate' => '20/11/2026', 'followUpAt' => '05/11/2026', 'assignedToEmail' => 'staff@example.test'],
            ['customerName' => 'Second Lead', 'travelers' => 1, 'status' => 'NEW'],
        ]])->assertRedirect('/modules/travel/enquiries')->assertSessionHas('success', '2 enquiries imported.');

        $first = DB::table('TravelEnquiry')->where('customerName', 'First Lead')->first();
        $second = DB::table('TravelEnquiry')->where('customerName', 'Second Lead')->first();
        $this->assertSame('company-own', $first->accountBookId);
        $this->assertSame('staff-own', $first->assignedToUserId);
        $this->assertSame('first@example.test', $first->email);
        $this->assertSame('CONTACTED', $first->status);
        $this->assertSame('2026-11-20', $first->requestedTravelDate);
        $this->assertSame('2026-11-05 01:00:00', $first->followUpAt);
        $this->assertSame(1, (int) $second->travelers);
        $this->assertSame('NEW', $second->status);
        $this->assertNotNull($second->followUpAt);
    }

    public function test_enquiry_import_rejects_the_entire_batch_when_a_row_fails_form_validation(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'Valid Lead', 'travelers' => 1, 'status' => 'NEW'],
            ['customerName' => 'Invalid Lead', 'travelers' => 201, 'email' => 'invalid-email', 'status' => 'UNKNOWN'],
            ['customerName' => ' ', 'travelers' => 1, 'status' => 'NEW', 'requestedTravelDate' => 'not-a-date'],
        ]])->assertSessionHasErrors(['rows.1.travelers', 'rows.1.email', 'rows.1.status', 'rows.2.customerName', 'rows.2.requestedTravelDate']);

        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Valid Lead']);
        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Invalid Lead']);
    }

    public function test_enquiry_import_requires_the_columns_marked_with_an_asterisk(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'Incomplete Lead'],
        ]])->assertSessionHasErrors(['rows.0.travelers', 'rows.0.status']);
        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Incomplete Lead']);
    }

    public function test_enquiry_import_rejects_duplicate_destination_date_and_email_or_phone(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'First Lead', 'travelers' => 1, 'status' => 'NEW', 'requestedDestination' => 'Dubai', 'requestedTravelDate' => '20/11/2026',
                'email' => 'Guest@Example.Test', 'phone' => '+60 12-345 6789'],
            ['customerName' => 'Email Match', 'travelers' => 1, 'status' => 'NEW', 'requestedDestination' => ' dubai ', 'requestedTravelDate' => '20/11/2026',
                'email' => 'guest@example.test', 'phone' => '60111111111'],
            ['customerName' => 'Phone Match', 'travelers' => 1, 'status' => 'NEW', 'requestedDestination' => 'DUBAI', 'requestedTravelDate' => '20/11/2026',
                'email' => 'different@example.test', 'phone' => '60123456789'],
        ]])->assertSessionHasErrors([
            'rows.1.email' => 'Row 2: Duplicate enquiry: matches row 1 by destination, preferred travel date, and email.',
            'rows.2.phone' => 'Row 3: Duplicate enquiry: matches row 1 by destination, preferred travel date, and phone.',
        ]);

        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'First Lead']);
        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Email Match']);
        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Phone Match']);
    }

    public function test_enquiry_import_allows_same_contact_for_a_different_date_or_destination(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'First Lead', 'travelers' => 1, 'status' => 'NEW', 'requestedDestination' => 'Dubai', 'requestedTravelDate' => '20/11/2026',
                'email' => 'guest@example.test'],
            ['customerName' => 'Later Trip', 'travelers' => 1, 'status' => 'NEW', 'requestedDestination' => 'Dubai', 'requestedTravelDate' => '21/11/2026',
                'email' => 'guest@example.test'],
            ['customerName' => 'Other Trip', 'travelers' => 1, 'status' => 'NEW', 'requestedDestination' => 'Tokyo', 'requestedTravelDate' => '20/11/2026',
                'email' => 'guest@example.test'],
        ]])->assertRedirect('/modules/travel/enquiries')->assertSessionHasNoErrors();

        $this->assertDatabaseHas('TravelEnquiry', ['customerName' => 'First Lead']);
        $this->assertDatabaseHas('TravelEnquiry', ['customerName' => 'Later Trip']);
        $this->assertDatabaseHas('TravelEnquiry', ['customerName' => 'Other Trip']);
    }

    public function test_enquiry_import_rejects_an_assignee_outside_the_company(): void
    {
        $user = $this->seedCompanies();
        DB::table('User')->where('id', $user->id)->update(['role' => 'ADMIN']);
        DB::table('User')->insert(['id' => '11111111-1111-4111-8111-111111111111', 'email' => 'other@example.test',
            'name' => 'Other', 'passwordHash' => 'unused', 'role' => 'ADMIN', 'accountBookId' => 'company-other', 'active' => true]);

        $this->actingAs(User::query()->findOrFail($user->id))->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'Wrong Assignee', 'travelers' => 1, 'status' => 'NEW', 'assignedToEmail' => 'other@example.test'],
        ]])->assertSessionHasErrors(['rows.0.assignedToEmail']);

        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Wrong Assignee']);
    }

    public function test_enquiry_import_reports_each_assignee_error_separately(): void
    {
        $user = $this->seedCompanies();
        DB::table('User')->where('id', $user->id)->update(['role' => 'ADMIN']);
        $rows = array_map(fn (int $index): array => ['customerName' => 'Lead '.$index, 'travelers' => 1, 'status' => 'NEW',
            'assignedToEmail' => 'missing@example.test'], range(1, 4));

        $this->actingAs(User::query()->findOrFail($user->id))
            ->from('/modules/travel/enquiries')
            ->post('/travel/enquiries/import', ['rows' => $rows])
            ->assertRedirect('/modules/travel/enquiries')
            ->assertSessionHasErrors(['rows.0.assignedToEmail', 'rows.1.assignedToEmail',
                'rows.2.assignedToEmail', 'rows.3.assignedToEmail']);
        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Lead 1']);
    }

    public function test_enquiry_import_assigns_an_active_member_by_email_and_denies_viewers(): void
    {
        $user = $this->seedCompanies();
        DB::table('User')->where('id', $user->id)->update(['role' => 'ADMIN']);
        $memberId = '22222222-2222-4222-8222-222222222222';
        DB::table('User')->insert(['id' => $memberId, 'email' => 'member@example.test', 'name' => 'Member',
            'passwordHash' => 'unused', 'role' => 'CLERK', 'accountBookId' => 'company-other', 'active' => true]);
        DB::table('AtlasCompanyMembership')->insert(['id' => 'member-company-own', 'userId' => $memberId,
            'accountBookId' => 'company-own', 'role' => 'CLERK', 'active' => true]);

        $this->actingAs(User::query()->findOrFail($user->id))->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'Member Lead', 'travelers' => 1, 'status' => 'NEW', 'assignedToEmail' => 'MEMBER@EXAMPLE.TEST'],
        ]])->assertRedirect('/modules/travel/enquiries');
        $this->assertDatabaseHas('TravelEnquiry', ['customerName' => 'Member Lead', 'assignedToUserId' => $memberId]);

        DB::table('User')->where('id', $user->id)->update(['role' => 'VIEWER']);
        $this->actingAs(User::query()->findOrFail($user->id))->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'Forbidden Lead', 'travelers' => 1, 'status' => 'NEW'],
        ]])->assertForbidden();
        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Forbidden Lead']);
    }

    public function test_selected_company_membership_role_overrides_primary_role(): void
    {
        $user = $this->seedCompanies();
        DB::table('User')->where('id', $user->id)->update(['role' => 'OWNER']);
        DB::table('AtlasCompanyMembership')->insert([
            'id' => 'membership-other', 'userId' => $user->id, 'accountBookId' => 'company-other', 'role' => 'VIEWER', 'active' => true,
        ]);

        $this->actingAs($user)->withSession(['atlas_account_book_id' => 'company-other'])
            ->get('/modules/finance/invoices')->assertForbidden();
    }

    public function test_package_required_errors_are_reported_for_each_field(): void
    {
        $user = $this->seedPackageAdmin();

        $this->actingAs($user)->from('/travel/packages/create')->post('/travel/packages', [])
            ->assertRedirect('/travel/packages/create')
            ->assertSessionHasErrors([
                'code' => 'Enter a package code.',
                'name' => 'Enter a package name.',
                'destination' => 'Enter a destination.',
                'listPrice' => 'Enter the regular price.',
                'durationDays', 'durationNights', 'commissionType', 'commissionValue', 'commissionUnit',
            ]);
        $this->assertDatabaseCount('TravelPackage', 0);
    }

    public function test_package_saves_a_regular_list_price_for_each_passenger_category(): void
    {
        $user = $this->seedPackageAdmin();
        $this->actingAs($user)->post('/travel/packages', $this->packageData([
            'childWithBedListPrice' => 2800,
            'childWithoutBedListPrice' => 2300,
            'infantListPrice' => 500,
            'singleListPrice' => 4100,
        ]))->assertRedirect('/modules/travel/packages')->assertSessionHasNoErrors();

        $this->assertDatabaseHas('TravelPackage', [
            'code' => 'PKG-001', 'listPrice' => 3500, 'childWithBedListPrice' => 2800,
            'childWithoutBedListPrice' => 2300, 'infantListPrice' => 500, 'singleListPrice' => 4100,
        ]);
    }

    public function test_package_import_saves_valid_rows_with_optional_price_defaults(): void
    {
        $user = $this->seedPackageAdmin();

        $this->actingAs($user)->post('/travel/packages/import', ['rows' => [
            $this->packageData(),
            $this->packageData(['code' => ' pkg-002 ', 'name' => 'Tokyo holiday', 'destination' => 'Tokyo',
                'childWithBedListPrice' => 2800, 'region' => ' East Asia ']),
        ]])->assertRedirect('/modules/travel/packages')->assertSessionHas('success', '2 packages imported.');

        $this->assertDatabaseHas('TravelPackage', ['accountBookId' => 'company-own', 'code' => 'PKG-001',
            'childWithBedListPrice' => 3500, 'currency' => 'MYR', 'active' => true]);
        $this->assertDatabaseHas('TravelPackage', ['accountBookId' => 'company-own', 'code' => 'PKG-002',
            'childWithBedListPrice' => 2800, 'region' => 'East Asia']);
    }

    public function test_package_import_accepts_commission_labels_from_the_create_form(): void
    {
        $user = $this->seedPackageAdmin();

        $this->actingAs($user)->post('/travel/packages/import', ['rows' => [
            $this->packageData(['commissionType' => 'Fixed amount', 'commissionUnit' => 'Per booking']),
            $this->packageData(['code' => 'PKG-002', 'name' => 'Tokyo holiday', 'commissionType' => ' Percentage ', 'commissionUnit' => ' Per traveller ']),
        ]])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('TravelPackage', ['code' => 'PKG-001', 'commissionType' => 'FIXED', 'commissionUnit' => 'PER_BOOKING']);
        $this->assertDatabaseHas('TravelPackage', ['code' => 'PKG-002', 'commissionType' => 'PERCENT', 'commissionUnit' => 'PER_TRAVELER']);
    }

    public function test_package_import_rejects_the_whole_batch_when_any_row_is_invalid(): void
    {
        $user = $this->seedPackageAdmin();

        $this->actingAs($user)->post('/travel/packages/import', ['rows' => [
            $this->packageData(),
            $this->packageData(['code' => 'PKG-002', 'listPrice' => null, 'durationDays' => 0]),
            $this->packageData(['code' => 'PKG-003', 'defaultMinPax' => 10, 'defaultMaxPax' => 5]),
        ]])->assertSessionHasErrors(['rows.1.listPrice', 'rows.1.durationDays', 'rows.2.defaultMaxPax']);

        $this->assertDatabaseCount('TravelPackage', 0);
    }

    public function test_package_import_rejects_invalid_integer_and_decimal_columns(): void
    {
        $user = $this->seedPackageAdmin();

        $invalidNumbers = [
            'durationDays' => '2.5', 'durationNights' => 'three',
            'listPrice' => 'RM 100', 'childWithBedListPrice' => 'wrong',
            'childWithoutBedListPrice' => 'wrong', 'infantListPrice' => 'wrong',
            'singleListPrice' => 'wrong', 'promoPrice' => 'wrong',
            'defaultMinPax' => '1.5', 'defaultMaxPax' => 'many',
            'commissionValue' => 'ten',
        ];

        $response = $this->actingAs($user)->post('/travel/packages/import', ['rows' => [
            $this->packageData(['code' => 'PKG-001', 'name' => 'Valid package', 'listPrice' => '125.50', 'commissionValue' => '5.5']),
            $this->packageData(['code' => 'PKG-002', 'name' => 'Invalid package', ...$invalidNumbers]),
        ]]);

        $response->assertSessionHasErrors(array_map(fn (string $field): string => 'rows.1.'.$field, array_keys($invalidNumbers)));
        $this->assertDatabaseCount('TravelPackage', 0);
    }

    public function test_package_import_rejects_a_repeated_code_in_the_file_and_an_existing_company_code(): void
    {
        $user = $this->seedPackageAdmin();

        $this->actingAs($user)->post('/travel/packages/import', ['rows' => [
            $this->packageData(), $this->packageData(['code' => ' pkg-001 ']),
        ]])->assertSessionHasErrors([
            'rows.1.code' => 'Row 2: Package code is repeated in record 1.',
            'rows.1.name' => 'Row 2: Package name is repeated in record 1.',
        ]);
        $this->assertDatabaseCount('TravelPackage', 0);

        $this->actingAs($user)->post('/travel/packages', $this->packageData())->assertSessionHasNoErrors();
        $this->post('/travel/packages/import', ['rows' => [$this->packageData()]])
            ->assertSessionHasErrors(['rows.0.code']);
        $this->assertDatabaseCount('TravelPackage', 1);
    }

    public function test_package_import_rejects_a_repeated_name_ignoring_case_and_spacing(): void
    {
        $user = $this->seedPackageAdmin();

        $this->actingAs($user)->post('/travel/packages/import', ['rows' => [
            $this->packageData(),
            $this->packageData(['code' => 'PKG-002', 'name' => '  DUBAI   HOLIDAY  ']),
        ]])->assertSessionHasErrors(['rows.1.name' => 'Row 2: Package name is repeated in record 1.']);

        $this->assertDatabaseCount('TravelPackage', 0);
    }

    public function test_package_import_is_forbidden_to_a_clerk(): void
    {
        $user = $this->seedPackageAdmin();
        DB::table('User')->where('id', $user->id)->update(['role' => 'CLERK']);

        $this->actingAs(User::query()->findOrFail($user->id))
            ->post('/travel/packages/import', ['rows' => [$this->packageData()]])->assertForbidden();
        $this->assertDatabaseCount('TravelPackage', 0);
    }

    public function test_package_duplicate_code_shows_a_friendly_field_error(): void
    {
        $user = $this->seedPackageAdmin();
        $this->actingAs($user)->post('/travel/packages', $this->packageData())->assertSessionHasNoErrors();

        $this->from('/travel/packages/create')->post('/travel/packages', $this->packageData(['code' => ' pkg-001 ']))
            ->assertRedirect('/travel/packages/create')
            ->assertSessionHasErrors(['code' => 'This package code already exists in your company. Please choose a different code.']);
        $this->assertDatabaseCount('TravelPackage', 1);
    }

    public function test_package_code_can_be_reused_in_another_company(): void
    {
        $user = $this->seedPackageAdmin();
        DB::table('TravelPackage')->insert([
            'id' => 'other-package', 'accountBookId' => 'company-other', ...$this->packageData(),
            'currency' => 'MYR', 'active' => true, 'createdAt' => now(), 'updatedAt' => now(),
        ]);

        $this->actingAs($user)->post('/travel/packages', $this->packageData())
            ->assertRedirect('/modules/travel/packages')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('TravelPackage', 2);
    }

    public function test_package_edit_keeps_its_own_code_but_rejects_another_package_code(): void
    {
        $user = $this->seedPackageAdmin();
        $this->actingAs($user)->post('/travel/packages', $this->packageData())->assertSessionHasNoErrors();
        $id = DB::table('TravelPackage')->value('id');

        $this->put('/travel/packages/'.$id, $this->packageData(['name' => 'Updated package']))
            ->assertSessionHasNoErrors()->assertRedirect('/modules/travel/packages');
        $this->post('/travel/packages', $this->packageData(['code' => 'PKG-002']))->assertSessionHasNoErrors();
        $this->put('/travel/packages/'.$id, $this->packageData(['code' => 'PKG-002']))
            ->assertSessionHasErrors('code');
        $this->assertDatabaseHas('TravelPackage', ['id' => $id, 'code' => 'PKG-001', 'name' => 'Updated package']);
    }

    public function test_package_numeric_errors_are_returned_on_the_correct_fields(): void
    {
        $user = $this->seedPackageAdmin();

        $this->actingAs($user)->post('/travel/packages', $this->packageData([
            'durationDays' => 0, 'durationNights' => -1, 'listPrice' => -1,
            'promoPrice' => -1, 'defaultMinPax' => 0, 'defaultMaxPax' => 10001, 'commissionValue' => -1,
        ]))->assertSessionHasErrors([
            'durationDays', 'durationNights', 'listPrice', 'promoPrice', 'defaultMinPax', 'defaultMaxPax', 'commissionValue',
        ]);
        $this->assertDatabaseCount('TravelPackage', 0);
    }

    public function test_new_itinerary_days_must_use_the_next_number_without_overwriting_existing_days(): void
    {
        $user = $this->seedPackageAdmin();
        $this->actingAs($user)->post('/travel/packages', $this->packageData())->assertSessionHasNoErrors();
        $id = DB::table('TravelPackage')->value('id');
        $url = '/travel/packages/'.$id.'/itinerary';
        $data = ['dayNumber' => 1, 'title' => 'Arrival', 'description' => 'Arrive in Dubai.'];

        $this->post($url, $data)->assertSessionHasNoErrors();
        $this->post($url, [...$data, 'title' => 'Duplicate'])->assertSessionHasErrors('dayNumber');
        $this->assertDatabaseHas('TravelItineraryDay', ['dayNumber' => 1, 'title' => 'Arrival']);
        $this->post($url, [...$data, 'dayNumber' => 3])->assertSessionHasErrors('dayNumber');
        $this->post($url, [...$data, 'dayNumber' => 2])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('TravelItineraryDay', 2);
    }

    public function test_itinerary_edit_preserves_the_original_day_number(): void
    {
        $user = $this->seedPackageAdmin();
        $this->actingAs($user)->post('/travel/packages', $this->packageData())->assertSessionHasNoErrors();
        $id = DB::table('TravelPackage')->value('id');
        $url = '/travel/packages/'.$id.'/itinerary';
        $data = ['dayNumber' => 1, 'title' => 'Arrival', 'description' => 'Arrive in Dubai.'];
        $this->post($url, $data)->assertSessionHasNoErrors();
        $dayId = DB::table('TravelItineraryDay')->value('id');

        $this->post($url, [...$data, 'dayId' => $dayId, 'title' => 'Updated arrival'])->assertSessionHasNoErrors();
        $this->post($url, [...$data, 'dayId' => $dayId, 'dayNumber' => 2])->assertSessionHasErrors('dayNumber');
        $this->assertDatabaseHas('TravelItineraryDay', ['id' => $dayId, 'dayNumber' => 1, 'title' => 'Updated arrival']);
        $this->assertDatabaseCount('TravelItineraryDay', 1);
    }

    public function test_itinerary_edit_cannot_target_a_day_from_another_package(): void
    {
        $user = $this->seedPackageAdmin();
        $this->actingAs($user)->post('/travel/packages', $this->packageData())->assertSessionHasNoErrors();
        $id = DB::table('TravelPackage')->value('id');
        $data = ['dayNumber' => 1, 'title' => 'Arrival', 'description' => 'Arrive in Dubai.'];
        $this->post('/travel/packages/'.$id.'/itinerary', $data)->assertSessionHasNoErrors();
        $dayId = DB::table('TravelItineraryDay')->value('id');
        $this->post('/travel/packages', $this->packageData(['code' => 'PKG-002']))->assertSessionHasNoErrors();
        $otherId = DB::table('TravelPackage')->where('code', 'PKG-002')->value('id');

        $this->post('/travel/packages/'.$otherId.'/itinerary', [...$data, 'dayId' => $dayId])->assertNotFound();
        $this->assertDatabaseCount('TravelItineraryDay', 1);
    }

    public function test_departure_list_shows_linked_package_code_without_exposing_other_companies(): void
    {
        $user = $this->seedPackageAdmin();
        $this->actingAs($user)->post('/travel/packages', $this->packageData())->assertSessionHasNoErrors();
        $packageId = DB::table('TravelPackage')->value('id');
        DB::table('TravelPackage')->insert([
            'id' => 'foreign-package', 'accountBookId' => 'company-other', ...$this->packageData(['code' => 'PRIVATE']),
            'currency' => 'MYR', 'active' => true, 'createdAt' => now(), 'updatedAt' => now(),
        ]);
        Schema::create('TravelDeparture', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('packageId');
            $table->date('departureDate');
            $table->date('returnDate');
            $table->integer('minimumPax');
            $table->integer('maximumPax')->nullable();
            $table->string('status');
        });
        foreach ([['own', 'company-own', $packageId], ['mismatched', 'company-own', 'foreign-package'], ['foreign', 'company-other', 'foreign-package']] as [$id, $companyId, $linkedPackageId]) {
            DB::table('TravelDeparture')->insert([
                'id' => $id, 'accountBookId' => $companyId, 'packageId' => $linkedPackageId,
                'departureDate' => '2026-12-01', 'returnDate' => '2026-12-08', 'minimumPax' => 1, 'status' => 'OPEN',
            ]);
        }

        $this->get('/modules/travel/departures')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Modules/Resource')->where('columns.0', 'package')->where('rows.total', 2)
                ->where('rows.data', function ($data): bool {
                    $rows = collect($data)->keyBy('id');

                    return $rows['own']['package'] === 'PKG-001'
                        && $rows['mismatched']['package'] === null
                        && ! $rows->has('foreign');
                }));
    }

    /** @return array<string, mixed> */
    private function packageData(array $overrides = []): array
    {
        return array_replace([
            'code' => 'PKG-001', 'name' => 'Dubai holiday', 'destination' => 'Dubai',
            'durationDays' => 8, 'durationNights' => 7, 'listPrice' => 3500,
            'commissionType' => 'PERCENT', 'commissionValue' => 0, 'commissionUnit' => 'PER_TRAVELER',
        ], $overrides);
    }

    private function seedPackageAdmin(): User
    {
        $user = $this->seedCompanies();
        DB::table('User')->where('id', $user->id)->update(['role' => 'ADMIN']);
        $user->refresh();

        Schema::create('TravelPackage', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            foreach (['code', 'name', 'destination', 'currency', 'commissionType', 'commissionUnit'] as $column) {
                $table->string($column);
            }
            $table->string('region')->nullable();
            $table->integer('durationDays');
            $table->integer('durationNights');
            $table->decimal('listPrice', 14, 2);
            $table->decimal('childWithBedListPrice', 14, 2)->nullable();
            $table->decimal('childWithoutBedListPrice', 14, 2)->nullable();
            $table->decimal('infantListPrice', 14, 2)->nullable();
            $table->decimal('singleListPrice', 14, 2)->nullable();
            $table->decimal('promoPrice', 14, 2)->nullable();
            $table->integer('defaultMinPax')->nullable();
            $table->integer('defaultMaxPax')->nullable();
            $table->decimal('commissionValue', 14, 4);
            $table->boolean('active');
            $table->timestamp('createdAt');
            $table->timestamp('updatedAt');
            $table->unique(['accountBookId', 'code']);
        });

        Schema::create('TravelItineraryDay', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('packageId');
            $table->integer('dayNumber');
            $table->string('title');
            $table->text('description');
            $table->string('meals')->nullable();
            $table->timestamp('createdAt');
            $table->timestamp('updatedAt');
            $table->unique(['packageId', 'dayNumber']);
        });

        return $user;
    }

    private function seedCompanies(): User
    {
        Schema::create('AccountBook', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('code');
            $table->string('baseCurrency');
            $table->boolean('active');
        });
        Schema::create('User', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('email');
            $table->string('name');
            $table->string('passwordHash');
            $table->string('role');
            $table->string('accountBookId');
            $table->boolean('active');
        });
        Schema::create('AtlasCompanyMembership', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('userId');
            $table->string('accountBookId');
            $table->string('role');
            $table->boolean('active');
        });
        Schema::create('AtlasEmployee', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('userId')->nullable();
            $table->string('fullName');
            $table->string('employmentStatus');
        });
        Schema::create('TravelCompanyProfile', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->text('logoData')->nullable();
            $table->string('logoMimeType')->nullable();
        });
        Schema::create('TravelEnquiry', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('reference');
            $table->string('customerName');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('source')->nullable();
            $table->string('requestedDestination')->nullable();
            $table->date('requestedTravelDate')->nullable();
            $table->integer('travelers')->default(1);
            $table->text('notes')->nullable();
            $table->string('status');
            $table->string('assignedToUserId');
            $table->dateTime('followUpAt')->nullable();
            $table->dateTime('createdAt');
            $table->dateTime('updatedAt')->nullable();
        });

        DB::table('AccountBook')->insert([
            ['id' => 'company-own', 'name' => 'Own Company', 'code' => 'OWN', 'baseCurrency' => 'MYR', 'active' => true],
            ['id' => 'company-other', 'name' => 'Other Company', 'code' => 'OTHER', 'baseCurrency' => 'MYR', 'active' => true],
        ]);
        DB::table('User')->insert([
            'id' => 'staff-own', 'email' => 'staff@example.test', 'name' => 'Staff', 'passwordHash' => password_hash('test-password', PASSWORD_BCRYPT),
            'role' => 'CLERK', 'accountBookId' => 'company-own', 'active' => true,
        ]);
        DB::table('TravelEnquiry')->insert([
            ['id' => 'enquiry-own', 'accountBookId' => 'company-own', 'reference' => 'EN-OWN', 'customerName' => 'Own Lead', 'status' => 'NEW', 'assignedToUserId' => 'staff-own', 'createdAt' => now()],
            ['id' => 'enquiry-other', 'accountBookId' => 'company-other', 'reference' => 'EN-OTHER', 'customerName' => 'Other Lead', 'status' => 'NEW', 'assignedToUserId' => 'staff-own', 'createdAt' => now()],
        ]);

        return User::query()->findOrFail('staff-own');
    }
}
