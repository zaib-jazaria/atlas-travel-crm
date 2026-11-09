<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tests\TwoAgencyFixture;

class CompanyProfileSettingsTest extends TestCase
{
    public function test_profile_can_save_without_branches_and_display_a_two_megabyte_logo(): void
    {
        $agencies = TwoAgencyFixture::create(true, true);
        $companyId = $agencies->id('agency-a');
        $adminRoleId = DB::table('roles')->where('accountBookId', $companyId)->where('name', 'ADMIN')->value('id');
        $permissionId = DB::table('permissions')->insertGetId([
            'accountBookId' => $companyId, 'name' => 'settings.company.manage', 'display_name' => 'Manage company profile',
        ]);
        DB::table('permission_role')->insert(['accountBookId' => $companyId, 'role_id' => $adminRoleId, 'permission_id' => $permissionId]);
        Schema::create('AtlasCompanySettings', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('accountBookId', 36)->unique()->references('id')->on('AccountBook');
            $table->string('baseCurrency', 3);
            $table->json('enabledCurrencies');
            $table->json('branchIds');
            $table->string('updatedById', 36);
            $table->timestamp('createdAt');
            $table->timestamp('updatedAt');
        });

        $this->actingAs($agencies->user('user-a'), 'web')->withSession(['atlas_account_book_id' => $companyId]);
        $url = '/settings/company-profile';
        $form = [
            '_method' => 'put', 'companyName' => 'Updated agency', 'baseCurrency' => 'MYR', 'enabledCurrencies' => ['MYR'],
            'registrationType' => 'BRN', 'allowTinSearch' => '0', 'mailingCountry' => 'Malaysia', 'removeLogo' => '0',
        ];
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aB2sAAAAASUVORK5CYII=', true);
        $logo = str_pad($png, 2 * 1024 * 1024, "\0");
        $this->post($url, [...$form, 'logo' => UploadedFile::fake()->createWithContent('logo.png', $logo)])
            ->assertRedirect($url)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('AtlasCompanySettings', ['accountBookId' => $companyId, 'branchIds' => '[]']);
        $this->assertSame($logo, $this->get('/company/logo')->assertOk()->assertHeader('Content-Type', 'image/png')->getContent());

        $this->from($url)->post($url, [...$form, 'logo' => UploadedFile::fake()->createWithContent('oversized.png', $logo."\0")])
            ->assertSessionHasErrors('logo');
        $this->from($url)->post($url, [...$form, 'branchIds' => [$agencies->id('branch-b')]])
            ->assertSessionHasErrors('branches');
    }
}
