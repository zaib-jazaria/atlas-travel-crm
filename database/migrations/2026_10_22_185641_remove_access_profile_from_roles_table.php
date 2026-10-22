<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table): void {
            $table->dropColumn('access_profile');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table): void {
            $table->string('access_profile', 20)->default('VIEWER');
        });
        foreach (['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER'] as $profile) {
            DB::table('roles')->where('name', $profile)->update(['access_profile' => $profile]);
        }
    }
};
