<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_agency_audits', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->text('account_book_id');
            $table->text('actor_user_id');
            $table->string('action', 32);
            $table->json('changes');
            $table->timestamp('created_at');
            $table->foreign('account_book_id')->references('id')->on('AccountBook')->restrictOnDelete();
            $table->foreign('actor_user_id')->references('id')->on('User')->restrictOnDelete();
            $table->index(['account_book_id', 'created_at']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Platform agency audit history must be retained.');
    }
};
