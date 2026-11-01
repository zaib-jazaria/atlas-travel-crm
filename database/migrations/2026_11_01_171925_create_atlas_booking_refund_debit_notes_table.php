<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('AtlasBookingRefundDebitNote', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('accountBookId');
            $table->string('bookingId');
            $table->string('invoiceId');
            $table->string('customerId');
            $table->string('number', 80);
            $table->date('date');
            $table->decimal('amount', 18, 2);
            $table->string('currency', 3);
            $table->string('status', 20)->default('RECORDED');
            $table->text('reason')->nullable();
            $table->uuid('requestId');
            $table->string('createdById');
            $table->timestamp('createdAt');
            $table->timestamp('updatedAt');

            $table->unique(['accountBookId', 'number'], 'AtlasBookingRefundDebitNote_company_number_unique');
            $table->unique(['accountBookId', 'requestId'], 'AtlasBookingRefundDebitNote_company_request_unique');
            $table->index(['accountBookId', 'invoiceId'], 'AtlasBookingRefundDebitNote_company_invoice_idx');
            $table->foreign('accountBookId')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->foreign('bookingId')->references('id')->on('TravelBooking')->restrictOnDelete();
            $table->foreign('invoiceId')->references('id')->on('CustomerInvoice')->restrictOnDelete();
            $table->foreign('customerId')->references('id')->on('Customer')->restrictOnDelete();
            $table->foreign('createdById')->references('id')->on('User')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('AtlasBookingRefundDebitNote');
    }
};
