<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('AtlasBookingRefund', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('accountBookId');
            $table->string('bookingId');
            $table->string('invoiceId');
            $table->string('customerId');
            $table->decimal('amount', 18, 2);
            $table->string('currency', 3);
            $table->string('status', 20)->default('PENDING');
            $table->text('reason')->nullable();
            $table->text('rejectionReason')->nullable();
            $table->uuid('requestId');
            $table->uuid('debitNoteId')->nullable();
            $table->string('createdById');
            $table->string('decidedById')->nullable();
            $table->timestamp('decidedAt')->nullable();
            $table->timestamp('createdAt');
            $table->timestamp('updatedAt');

            $table->unique(['accountBookId', 'requestId'], 'AtlasBookingRefund_company_request_unique');
            $table->index(['accountBookId', 'invoiceId', 'status'], 'AtlasBookingRefund_company_invoice_status_idx');
            $table->foreign('accountBookId')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->foreign('bookingId')->references('id')->on('TravelBooking')->restrictOnDelete();
            $table->foreign('invoiceId')->references('id')->on('CustomerInvoice')->restrictOnDelete();
            $table->foreign('customerId')->references('id')->on('Customer')->restrictOnDelete();
            $table->foreign('createdById')->references('id')->on('User')->restrictOnDelete();
            $table->foreign('decidedById')->references('id')->on('User')->restrictOnDelete();
            $table->foreign('debitNoteId')->references('id')->on('AtlasBookingRefundDebitNote')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('AtlasBookingRefund');
    }
};
