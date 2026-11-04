<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['TravelDeparture', 'TravelBookingPayment', 'TravelUnallocatedDeposit'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->text('created_by_id')->nullable()->index();
                $table->date('created_at')->nullable();
                $table->foreign('created_by_id')->references('id')->on('User')->nullOnDelete();
            });

            $column = DB::connection()->getQueryGrammar()->wrap('createdAt');
            DB::table($tableName)->update(['created_at' => DB::raw("DATE({$column})")]);
        }
    }

    public function down(): void
    {
        foreach (['TravelDeparture', 'TravelBookingPayment', 'TravelUnallocatedDeposit'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropForeign(['created_by_id']);
                $table->dropIndex(['created_by_id']);
                $table->dropColumn(['created_by_id', 'created_at']);
            });
        }
    }
};
