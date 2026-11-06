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
        Schema::table('WhatsAppNumberMapping', function (Blueprint $table): void {
            $table->timestamp('removedAt')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('WhatsAppNumberMapping', function (Blueprint $table): void {
            $table->dropColumn('removedAt');
        });
    }
};
