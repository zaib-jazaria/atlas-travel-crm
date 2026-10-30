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
        Schema::create('WhatsAppBusinessIntegration', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('accountBookId', 36)->unique();
            $table->string('businessAccountId', 40);
            $table->text('accessToken');
            $table->string('graphVersion', 8);
            $table->json('phoneNumbers');
            $table->boolean('connected')->default(false);
            $table->timestampTz('verifiedAt', 6)->nullable();
            $table->timestampTz('createdAt', 6)->useCurrent();
            $table->timestampTz('updatedAt', 6)->useCurrent();
            $table->foreign('accountBookId')->references('id')->on('AccountBook')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('WhatsAppBusinessIntegration');
    }
};
