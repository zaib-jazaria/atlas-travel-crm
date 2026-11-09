<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_access_audits', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('target_user_id', 36);
            $table->boolean('previous_value');
            $table->boolean('new_value');
            $table->string('action', 16);
            $table->string('source', 80);
            $table->string('actor_user_id', 36)->nullable();
            $table->string('actor_identity', 255);
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign('target_user_id')->references('id')->on('User')->restrictOnDelete();
            $table->index(['target_user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Platform access audit history is retained through forward-only migrations.');
    }
};
