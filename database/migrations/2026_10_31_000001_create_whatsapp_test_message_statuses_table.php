<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('WhatsAppTestMessageStatus', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('accountBookId', 36);
            $table->string('phoneNumberId', 40);
            $table->string('recipientPhone', 20);
            $table->string('templateName', 512);
            $table->string('templateLanguage', 20);
            $table->string('providerMessageId', 200)->nullable()->unique();
            $table->string('status', 20)->default('ACCEPTED');
            $table->string('providerErrorCode', 40)->nullable();
            $table->text('providerError')->nullable();
            $table->timestampTz('createdAt', 6)->useCurrent();
            $table->timestampTz('updatedAt', 6)->useCurrent();
            $table->foreign('accountBookId')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->index(['accountBookId', 'createdAt']);
            $table->index(['phoneNumberId', 'providerMessageId']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('WhatsAppTestMessageStatus');
    }
};
