<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('TravelUnallocatedDeposit', 'bookingId')) {
            Schema::table('TravelUnallocatedDeposit', function (Blueprint $table): void {
                $table->text('bookingId')->nullable();
            });
        }

        $indexes = collect(Schema::getIndexes('TravelUnallocatedDeposit'));
        if (! $indexes->contains(fn (array $index): bool => $index['columns'] === ['bookingId'])) {
            Schema::table('TravelUnallocatedDeposit', function (Blueprint $table): void {
                $table->index('bookingId');
            });
        }

        $foreignKeys = collect(Schema::getForeignKeys('TravelUnallocatedDeposit'));
        if (! $foreignKeys->contains(fn (array $foreignKey): bool => $foreignKey['columns'] === ['bookingId'])) {
            Schema::table('TravelUnallocatedDeposit', function (Blueprint $table): void {
                $table->foreign('bookingId')->references('id')->on('TravelBooking')->nullOnDelete();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('TravelUnallocatedDeposit', 'bookingId')) {
            return;
        }

        $foreignKeys = collect(Schema::getForeignKeys('TravelUnallocatedDeposit'));
        if ($foreignKeys->contains(fn (array $foreignKey): bool => $foreignKey['columns'] === ['bookingId'])) {
            Schema::table('TravelUnallocatedDeposit', function (Blueprint $table): void {
                $table->dropForeign(['bookingId']);
            });
        }

        $indexes = collect(Schema::getIndexes('TravelUnallocatedDeposit'));
        if ($indexes->contains(fn (array $index): bool => $index['columns'] === ['bookingId'])) {
            Schema::table('TravelUnallocatedDeposit', function (Blueprint $table): void {
                $table->dropIndex(['bookingId']);
            });
        }

        Schema::table('TravelUnallocatedDeposit', function (Blueprint $table): void {
            $table->dropColumn('bookingId');
        });
    }
};
