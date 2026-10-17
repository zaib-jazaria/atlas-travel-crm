<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('AtlasCompanySettings', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('accountBookId', 36)->unique();
            $table->string('baseCurrency', 3)->default('MYR');
            $table->json('enabledCurrencies');
            $table->json('branchIds');
            $table->string('updatedById', 36);
            $table->timestampTz('createdAt', 6)->useCurrent();
            $table->timestampTz('updatedAt', 6)->useCurrent();
            $table->foreign('accountBookId')->references('id')->on('AccountBook')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('AtlasCompanySettings');
    }
};
