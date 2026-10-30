<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('TravelBooking', function (Blueprint $table): void {
            $table->unsignedInteger('childrenWithBed')->default(0);
            $table->unsignedInteger('childrenWithoutBed')->default(0);
            $table->unsignedInteger('single')->default(0);
            $table->decimal('adultUnitPrice', 18, 2)->nullable();
            $table->decimal('childWithBedUnitPrice', 18, 2)->nullable();
            $table->decimal('childWithoutBedUnitPrice', 18, 2)->nullable();
            $table->decimal('infantUnitPrice', 18, 2)->nullable();
            $table->decimal('singleUnitPrice', 18, 2)->nullable();
        });

        DB::table('TravelBooking')->update([
            'childrenWithBed' => DB::raw('"children"'),
            'adultUnitPrice' => DB::raw('"listUnitPrice" - "discountPerTraveler"'),
            'childWithBedUnitPrice' => DB::raw('"listUnitPrice" - "discountPerTraveler"'),
            'childWithoutBedUnitPrice' => DB::raw('"listUnitPrice" - "discountPerTraveler"'),
            'infantUnitPrice' => DB::raw('"listUnitPrice" - "discountPerTraveler"'),
        ]);
    }

    public function down(): void
    {
        Schema::table('TravelBooking', function (Blueprint $table): void {
            $table->dropColumn([
                'childrenWithBed', 'childrenWithoutBed', 'single', 'adultUnitPrice',
                'childWithBedUnitPrice', 'childWithoutBedUnitPrice', 'infantUnitPrice', 'singleUnitPrice',
            ]);
        });
    }
};
