<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('AtlasHrAttendance', function (Blueprint $table): void {
            $table->unsignedSmallInteger('breakMinutes')->default(0);
            $table->string('reviewedById', 36)->nullable();
            $table->timestampTz('reviewedAt', 6)->nullable();
            $table->text('reviewNote')->nullable();
            $table->foreign('reviewedById')->references('id')->on('User')->nullOnDelete()->cascadeOnUpdate();
            $table->index(['accountBookId', 'status', 'clockIn'], 'AtlasHrAttendance_payroll_review_idx');
        });
    }

    public function down(): void
    {
        Schema::table('AtlasHrAttendance', function (Blueprint $table): void {
            $table->dropForeign(['reviewedById']);
            $table->dropIndex('AtlasHrAttendance_payroll_review_idx');
            $table->dropColumn(['breakMinutes', 'reviewedById', 'reviewedAt', 'reviewNote']);
        });
    }
};
