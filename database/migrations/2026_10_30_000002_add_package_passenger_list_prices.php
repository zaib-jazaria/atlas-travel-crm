<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('TravelPackage', function (Blueprint $table): void {
            $table->decimal('childWithBedListPrice', 18, 2)->nullable();
            $table->decimal('childWithoutBedListPrice', 18, 2)->nullable();
            $table->decimal('infantListPrice', 18, 2)->nullable();
            $table->decimal('singleListPrice', 18, 2)->nullable();
        });

        DB::table('TravelPackage')->update([
            'childWithBedListPrice' => DB::raw('"listPrice"'),
            'childWithoutBedListPrice' => DB::raw('"listPrice"'),
            'infantListPrice' => DB::raw('"listPrice"'),
            'singleListPrice' => DB::raw('"listPrice"'),
        ]);
    }

    public function down(): void
    {
        Schema::table('TravelPackage', function (Blueprint $table): void {
            $table->dropColumn(['childWithBedListPrice', 'childWithoutBedListPrice', 'infantListPrice', 'singleListPrice']);
        });
    }
};
