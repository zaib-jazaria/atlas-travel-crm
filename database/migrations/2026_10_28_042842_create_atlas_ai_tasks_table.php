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
        Schema::create('atlas_ai_tasks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('account_book_id');
            $table->string('requesting_user_id');
            $table->uuid('conversation_id');
            $table->uuid('source_message_id')->unique();
            $table->string('title', 160);
            $table->string('workflow_key', 100)->nullable();
            $table->string('module', 32)->nullable();
            $table->string('status', 32)->default('IN_PROGRESS');
            $table->json('resolved_records')->nullable();
            $table->json('supplied_fields')->nullable();
            $table->json('missing_fields')->nullable();
            $table->json('planned_steps')->nullable();
            $table->uuid('proposal_id')->nullable();
            $table->json('result')->nullable();
            $table->string('next_step', 500)->nullable();
            $table->string('pause_reason', 500)->nullable();
            $table->uuid('correlation_id')->unique();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->foreign('account_book_id')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->foreign('requesting_user_id')->references('id')->on('User')->cascadeOnDelete();
            $table->foreign('conversation_id')->references('id')->on('atlas_ai_conversations')->cascadeOnDelete();
            $table->foreign('source_message_id')->references('id')->on('atlas_ai_messages')->cascadeOnDelete();
            $table->foreign('proposal_id')->references('id')->on('atlas_ai_proposals')->nullOnDelete();
            $table->index(['account_book_id', 'requesting_user_id', 'status', 'updated_at'], 'atlas_ai_tasks_owner_status_index');
            $table->index(['account_book_id', 'workflow_key', 'status'], 'atlas_ai_tasks_workflow_status_index');
        });

        Schema::table('atlas_ai_proposals', function (Blueprint $table): void {
            $table->uuid('task_id')->nullable()->after('message_id');
            $table->foreign('task_id')->references('id')->on('atlas_ai_tasks')->nullOnDelete();
            $table->index(['task_id', 'status'], 'atlas_ai_proposals_task_status_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('atlas_ai_proposals', function (Blueprint $table): void {
            $table->dropForeign(['task_id']);
            $table->dropIndex('atlas_ai_proposals_task_status_index');
            $table->dropColumn('task_id');
        });
        Schema::dropIfExists('atlas_ai_tasks');
    }
};
