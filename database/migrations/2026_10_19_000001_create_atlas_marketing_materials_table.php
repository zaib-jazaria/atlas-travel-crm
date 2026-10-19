<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('atlas_marketing_materials', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('account_book_id', 36);
            $table->string('user_id');
            $table->text('brief');
            $table->json('package_details');
            $table->text('facebook_ad_copy');
            $table->text('instagram_caption');
            $table->text('whatsapp_blast_copy');
            $table->text('image_prompt');
            $table->string('image_path')->nullable();
            $table->string('model', 100);
            $table->string('image_model', 100);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('budget_reserved_myr', 10, 2)->default(0);
            $table->string('status', 20)->default('PENDING');
            $table->timestamps();

            $table->foreign('account_book_id')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('User')->cascadeOnDelete();
            $table->index(['account_book_id', 'status', 'created_at'], 'atlas_marketing_company_budget_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('atlas_marketing_materials');
    }
};
