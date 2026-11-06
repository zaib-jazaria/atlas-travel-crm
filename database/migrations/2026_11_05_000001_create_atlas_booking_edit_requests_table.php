<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('AtlasBookingEditRequest', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('accountBookId');
            $table->string('bookingId');
            $table->string('requestedById');
            $table->text('reason');
            $table->string('status', 20)->default('PENDING');
            $table->string('decidedById')->nullable();
            $table->text('decisionNote')->nullable();
            $table->timestamp('decidedAt')->nullable();
            $table->timestamp('consumedAt')->nullable();
            $table->timestamps();
            $table->index(['accountBookId', 'status', 'created_at'], 'booking_edit_company_status_idx');
            $table->index(['bookingId', 'status'], 'booking_edit_booking_status_idx');
            $table->foreign('accountBookId')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->foreign('bookingId')->references('id')->on('TravelBooking')->restrictOnDelete();
            $table->foreign('requestedById')->references('id')->on('User')->restrictOnDelete();
            $table->foreign('decidedById')->references('id')->on('User')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('AtlasBookingEditRequest');
    }
};
