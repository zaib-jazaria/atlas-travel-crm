<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('AtlasUserInvitation', function (Blueprint $table): void {
            $table->text('userId')->primary();
            $table->string('email');
            $table->char('tokenHash', 64)->unique();
            $table->timestamp('expiresAt');
            $table->timestamp('acceptedAt')->nullable();
            $table->timestamp('createdAt');
            $table->foreign('userId')->references('id')->on('User')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('AtlasUserInvitation');
    }
};
