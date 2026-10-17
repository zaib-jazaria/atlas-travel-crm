<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TravelerWorkflowTest extends TestCase
{
    public function test_manager_can_create_and_update_traveller(): void
    {
        $this->seedData();
        $this->actingAs(User::query()->findOrFail('owner'))->post('/travel/travellers', [
            'name' => 'Nadia', 'email' => 'NADIA@EXAMPLE.TEST', 'phone' => '60123456789',
        ])->assertRedirect('/modules/travel/travellers');
        $traveler = DB::table('TravelCustomer')->first();
        $this->assertSame('nadia@example.test', $traveler->email);
        $this->actingAs(User::query()->findOrFail('owner'))->put("/travel/travellers/{$traveler->id}", [
            'name' => 'Nadia B', 'email' => 'nadia@example.test',
        ])->assertRedirect('/modules/travel/travellers');
        $this->assertSame('Nadia B', DB::table('TravelCustomer')->where('id', $traveler->id)->value('name'));
    }

    public function test_cross_company_traveller_cannot_be_edited(): void
    {
        $this->seedData();
        DB::table('TravelCustomer')->insert(['id' => 'foreign', 'accountBookId' => 'other', 'name' => 'Other']);
        $this->actingAs(User::query()->findOrFail('owner'))->get('/travel/travellers/foreign/edit')->assertNotFound();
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
        Schema::create('TravelCustomer', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->text('notes')->nullable();
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        DB::table('AccountBook')->insert(['id' => 'company', 'name' => 'Atlas', 'code' => 'AT', 'baseCurrency' => 'MYR', 'active' => true]);
        DB::table('User')->insert(['id' => 'owner', 'name' => 'Owner', 'email' => 'owner@example.test', 'passwordHash' => 'hash', 'role' => 'OWNER', 'accountBookId' => 'company', 'active' => true]);
    }
}
