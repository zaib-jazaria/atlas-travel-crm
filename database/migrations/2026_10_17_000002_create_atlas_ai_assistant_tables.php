<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('atlas_ai_conversations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('account_book_id');
            $table->string('user_id');
            $table->string('title', 160)->nullable();
            $table->string('status', 32)->default('ACTIVE');
            $table->timestamps();
            $table->foreign('account_book_id')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('User')->cascadeOnDelete();
            $table->index(['account_book_id', 'user_id', 'created_at']);
        });

        Schema::create('atlas_ai_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('conversation_id');
            $table->string('role', 16);
            $table->text('content');
            $table->string('status', 24)->default('COMPLETED');
            $table->json('response_metadata')->nullable();
            $table->timestamps();
            $table->foreign('conversation_id')->references('id')->on('atlas_ai_conversations')->cascadeOnDelete();
            $table->index(['conversation_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('atlas_ai_attachments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('account_book_id');
            $table->uuid('message_id');
            $table->string('disk', 32)->default('local');
            $table->string('storage_path');
            $table->string('original_name', 180);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->timestamps();
            $table->foreign('account_book_id')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->foreign('message_id')->references('id')->on('atlas_ai_messages')->cascadeOnDelete();
            $table->index(['account_book_id', 'created_at']);
        });

        Schema::create('atlas_ai_proposals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('account_book_id');
            $table->string('requesting_user_id');
            $table->uuid('conversation_id');
            $table->uuid('message_id');
            $table->string('action_name', 80);
            $table->unsignedSmallInteger('schema_version');
            $table->json('arguments');
            $table->json('preview');
            $table->json('missing_fields')->nullable();
            $table->json('warnings')->nullable();
            $table->json('side_effects')->nullable();
            $table->json('target_fingerprint')->nullable();
            $table->string('required_permission', 100)->nullable();
            $table->string('risk_level', 24)->default('STANDARD');
            $table->string('status', 32)->default('READY_FOR_REVIEW');
            $table->unsignedInteger('revision')->default(1);
            $table->char('content_hash', 64);
            $table->char('idempotency_key', 64);
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->foreign('account_book_id')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->foreign('requesting_user_id')->references('id')->on('User')->cascadeOnDelete();
            $table->foreign('conversation_id')->references('id')->on('atlas_ai_conversations')->cascadeOnDelete();
            $table->foreign('message_id')->references('id')->on('atlas_ai_messages')->cascadeOnDelete();
            $table->unique(['account_book_id', 'idempotency_key'], 'atlas_ai_proposal_idempotency_unique');
            $table->index(['account_book_id', 'status', 'expires_at']);
            $table->index(['account_book_id', 'requesting_user_id', 'created_at']);
        });

        Schema::create('atlas_ai_approvals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('proposal_id');
            $table->string('account_book_id');
            $table->string('approver_user_id');
            $table->unsignedInteger('revision');
            $table->char('content_hash', 64);
            $table->string('decision', 16);
            $table->timestamp('decided_at');
            $table->timestamps();
            $table->foreign('proposal_id')->references('id')->on('atlas_ai_proposals')->cascadeOnDelete();
            $table->foreign('account_book_id')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->foreign('approver_user_id')->references('id')->on('User')->cascadeOnDelete();
            $table->index(['account_book_id', 'approver_user_id', 'created_at']);
            $table->index(['proposal_id', 'revision', 'decision']);
        });

        Schema::create('atlas_ai_executions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('proposal_id');
            $table->string('account_book_id');
            $table->string('executing_user_id');
            $table->string('status', 24);
            $table->json('result')->nullable();
            $table->json('affected_record_ids')->nullable();
            $table->text('failure_code')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->foreign('proposal_id')->references('id')->on('atlas_ai_proposals')->cascadeOnDelete();
            $table->foreign('account_book_id')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->foreign('executing_user_id')->references('id')->on('User')->cascadeOnDelete();
            $table->unique('proposal_id');
            $table->index(['account_book_id', 'status', 'created_at']);
        });

        Schema::create('atlas_ai_usage_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('account_book_id');
            $table->string('user_id');
            $table->uuid('conversation_id')->nullable();
            $table->string('provider', 40);
            $table->string('model', 100);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('estimated_cost_myr', 12, 6)->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->foreign('account_book_id')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('User')->cascadeOnDelete();
            $table->foreign('conversation_id')->references('id')->on('atlas_ai_conversations')->nullOnDelete();
            $table->index(['account_book_id', 'created_at']);
            $table->index(['account_book_id', 'user_id', 'created_at']);
        });

        Schema::create('atlas_ai_jobs', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('atlas_ai_jobs');
        Schema::dropIfExists('atlas_ai_usage_entries');
        Schema::dropIfExists('atlas_ai_executions');
        Schema::dropIfExists('atlas_ai_approvals');
        Schema::dropIfExists('atlas_ai_proposals');
        Schema::dropIfExists('atlas_ai_attachments');
        Schema::dropIfExists('atlas_ai_messages');
        Schema::dropIfExists('atlas_ai_conversations');
    }
};
