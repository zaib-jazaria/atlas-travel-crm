<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('AccountBook') || ! Schema::hasTable('Account')) {
            return;
        }

        foreach (DB::table('AccountBook')->get(['id', 'baseCurrency']) as $company) {
            $exists = DB::table('Account')->where('accountBookId', $company->id)->where('code', '2200')->exists();
            if ($exists) {
                continue;
            }

            DB::table('Account')->insert([
                'id' => (string) Str::uuid(),
                'accountBookId' => $company->id,
                'code' => '2200',
                'name' => 'Customer deposits',
                'type' => 'LIABILITY',
                'currency' => $company->baseCurrency ?: 'MYR',
                'active' => true,
                'parentId' => null,
                'taxCodeId' => null,
                'createdAt' => now(),
                'updatedAt' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Keep this chart account on rollback because receipts may already reference it.
    }
};
