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
