<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('AtlasFundTransfer', function (Blueprint $table): void {
            $table->text('id')->primary();
            $table->text('accountBookId');
            $table->string('number', 80);
            $table->text('sourceBankAccountId');
            $table->text('destinationBankAccountId');
            $table->text('journalEntryId');
            $table->date('date');
            $table->decimal('amount', 18, 2);
            $table->string('description', 500);
            $table->string('reference', 120)->nullable();
            $table->string('status', 20)->default('POSTED');
            $table->text('createdById')->nullable();
            $table->timestampTz('createdAt')->useCurrent();
            $table->timestampTz('updatedAt')->useCurrent();

            $table->unique(['accountBookId', 'number']);
            $table->index(['accountBookId', 'date']);
            $table->foreign('accountBookId')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->foreign('sourceBankAccountId')->references('id')->on('BankAccount')->restrictOnDelete();
            $table->foreign('destinationBankAccountId')->references('id')->on('BankAccount')->restrictOnDelete();
            $table->foreign('journalEntryId')->references('id')->on('JournalEntry')->restrictOnDelete();
            $table->foreign('createdById')->references('id')->on('User')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('AtlasFundTransfer');
    }
};
