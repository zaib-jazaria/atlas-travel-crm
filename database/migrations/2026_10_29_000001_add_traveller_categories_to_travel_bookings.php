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
            $table->unsignedInteger('adults')->default(1);
            $table->unsignedInteger('children')->default(0);
            $table->unsignedInteger('infants')->default(0);
        });

        DB::table('TravelBooking')->update(['adults' => DB::raw('"travelers"')]);
    }

    public function down(): void
    {
        Schema::table('TravelBooking', function (Blueprint $table): void {
            $table->dropColumn(['adults', 'children', 'infants']);
        });
    }
};
