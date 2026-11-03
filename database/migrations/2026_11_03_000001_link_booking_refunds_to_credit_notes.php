<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // PostgreSQL DDL may leave the new column and index in place if a later
        // statement in this migration fails, so clean up that partial attempt.
        if (Schema::hasColumn('AtlasBookingRefund', 'creditNoteId')) {
            Schema::table('AtlasBookingRefund', function (Blueprint $table): void {
                $table->dropUnique('AtlasBookingRefund_creditNoteId_unique');
                $table->dropColumn('creditNoteId');
            });
        }

        Schema::table('AtlasBookingRefund', function (Blueprint $table): void {
            $table->text('creditNoteId')->nullable();
            $table->unique('creditNoteId', 'AtlasBookingRefund_creditNoteId_unique');
            $table->foreign('creditNoteId', 'AtlasBookingRefund_creditNoteId_foreign')
                ->references('id')->on('CreditNote')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('AtlasBookingRefund', function (Blueprint $table): void {
            $table->dropForeign('AtlasBookingRefund_creditNoteId_foreign');
            $table->dropUnique('AtlasBookingRefund_creditNoteId_unique');
            $table->dropColumn('creditNoteId');
        });
    }
};
