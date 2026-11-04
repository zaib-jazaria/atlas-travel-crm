<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TourOperationsTest extends TestCase
{
    public function test_cost_sheet_and_component_are_scoped_to_departure(): void
    {
        $this->seedData();
        $this->actingAs(User::query()->findOrFail('owner'))
            ->put('/travel/departures/departure/cost-sheet', ['sellingCurrency' => 'MYR', 'notes' => 'Group costs'])
            ->assertRedirect();
        $this->actingAs(User::query()->findOrFail('owner'))
            ->post('/travel/departures/departure/cost-components', [
                'type' => 'AIR', 'name' => 'Flight block', 'costBasis' => 'FIXED', 'quantity' => 1,
                'originalCurrency' => 'MYR', 'unitCostOriginal' => 2000, 'lockedFxRate' => 1,
            ])->assertRedirect();
        $this->assertSame('company', DB::table('TourCostSheet')->value('accountBookId'));
        $this->assertSame('Flight block', DB::table('TourCostComponent')->value('name'));
        $this->actingAs(User::query()->findOrFail('owner'))
            ->put('/travel/departures/foreign/cost-sheet', ['sellingCurrency' => 'MYR'])
            ->assertNotFound();
    }

    public function test_allotment_release_deadline_cannot_follow_departure(): void
    {
        $this->seedData();
        $this->actingAs(User::query()->findOrFail('owner'))
            ->post('/travel/departures/departure/allotments', [
                'type' => 'AIR', 'supplierName' => 'Airline', 'blockedQuantity' => 30, 'releasedQuantity' => 0,
                'depositCurrency' => 'MYR', 'depositAmount' => 100, 'releaseDeadlineDate' => '2026-12-02', 'status' => 'ACTIVE',
            ])->assertSessionHasErrors('releaseDeadlineDate');
        $this->assertSame(0, DB::table('TourAllotment')->count());
    }

    public function test_viewer_cannot_change_cost_sheet(): void
    {
        $this->seedData();
        $this->actingAs(User::query()->findOrFail('viewer'))
            ->put('/travel/departures/departure/cost-sheet', ['sellingCurrency' => 'MYR'])
            ->assertForbidden();
    }

    private function seedData(): void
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
            $table->string('name');
            $table->string('email');
            $table->string('passwordHash');
            $table->string('role');
            $table->string('accountBookId');
            $table->boolean('active');
        });
        Schema::create('AtlasCompanyMembership', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('userId');
            $table->string('role');
            $table->boolean('active');
        });
        Schema::create('TravelDeparture', function (Blueprint $table): void {
            $table->text('created_by_id')->nullable();
            $table->date('created_at')->nullable();
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('packageId');
            $table->date('departureDate');
            $table->date('returnDate');
            $table->integer('minimumPax');
            $table->integer('maximumPax')->nullable();
            $table->string('status');
        });
        Schema::create('TourCostSheet', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('departureId')->unique();
            $table->string('sellingCurrency');
            $table->text('notes')->nullable();
            $table->dateTime('createdAt');
            $table->dateTime('updatedAt');
        });
        Schema::create('TourCostComponent', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('costSheetId');
            $table->string('type');
            $table->string('name');
            $table->string('supplierName')->nullable();
            $table->string('costBasis');
            $table->decimal('quantity', 18, 4);
            $table->string('originalCurrency');
            $table->decimal('unitCostOriginal', 18, 4);
            $table->decimal('lockedFxRate', 18, 8);
            $table->decimal('currentFxRate', 18, 8)->nullable();
            $table->dateTime('fxCheckedAt')->nullable();
            $table->text('notes')->nullable();
            $table->dateTime('createdAt');
            $table->dateTime('updatedAt');
        });
        Schema::create('TourAllotment', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('departureId');
            $table->string('type');
            $table->string('supplierName');
            $table->string('reference')->nullable();
            $table->integer('blockedQuantity');
            $table->integer('releasedQuantity');
            $table->string('depositCurrency');
            $table->decimal('depositAmount', 18, 2);
            $table->date('materializationDate')->nullable();
            $table->date('releaseDeadlineDate');
            $table->string('status');
            $table->text('notes')->nullable();
            $table->dateTime('createdAt');
            $table->dateTime('updatedAt');
        });
        DB::table('AccountBook')->insert(['id' => 'company', 'name' => 'Atlas', 'code' => 'AT', 'baseCurrency' => 'MYR', 'active' => true]);
        DB::table('User')->insert([
            ['id' => 'owner', 'name' => 'Owner', 'email' => 'owner@example.test', 'passwordHash' => 'hash', 'role' => 'OWNER', 'accountBookId' => 'company', 'active' => true],
            ['id' => 'viewer', 'name' => 'Viewer', 'email' => 'viewer@example.test', 'passwordHash' => 'hash', 'role' => 'VIEWER', 'accountBookId' => 'company', 'active' => true],
        ]);
        DB::table('TravelDeparture')->insert([
            ['id' => 'departure', 'accountBookId' => 'company', 'packageId' => 'package', 'departureDate' => '2026-12-01', 'returnDate' => '2026-12-08', 'minimumPax' => 15, 'status' => 'OPEN'],
            ['id' => 'foreign', 'accountBookId' => 'other', 'packageId' => 'package-other', 'departureDate' => '2026-12-01', 'returnDate' => '2026-12-08', 'minimumPax' => 15, 'status' => 'OPEN'],
        ]);
    }
}
