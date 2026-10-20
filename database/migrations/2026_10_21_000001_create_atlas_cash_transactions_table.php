<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('AtlasCashTransaction', function (Blueprint $table): void {
            $table->text('id')->primary();
            $table->text('accountBookId');
            $table->string('kind', 12);
            $table->string('number', 80);
            $table->text('cashBankAccountId');
            $table->text('counterpartAccountId');
            $table->text('journalEntryId');
            $table->date('date');
            $table->decimal('amount', 18, 2);
            $table->string('method', 20);
            $table->string('description', 500);
            $table->string('reference', 120)->nullable();
            $table->string('status', 20)->default('POSTED');
            $table->text('createdById')->nullable();
            $table->timestampTz('createdAt')->useCurrent();
            $table->timestampTz('updatedAt')->useCurrent();

            $table->unique(['accountBookId', 'number']);
            $table->index(['accountBookId', 'kind', 'date']);
            $table->foreign('accountBookId')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->foreign('cashBankAccountId')->references('id')->on('BankAccount')->restrictOnDelete();
            $table->foreign('counterpartAccountId')->references('id')->on('Account')->restrictOnDelete();
            $table->foreign('journalEntryId')->references('id')->on('JournalEntry')->restrictOnDelete();
            $table->foreign('createdById')->references('id')->on('User')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('AtlasCashTransaction');
    }
};
