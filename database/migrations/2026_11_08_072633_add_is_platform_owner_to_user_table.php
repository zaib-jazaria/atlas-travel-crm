<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('User', function (Blueprint $table): void {
            $table->boolean('is_platform_owner')->default(false);
        });
    }

    public function down(): void
    {
        throw new LogicException('Platform Owner access is a forward-only migration. Revoke access instead of dropping authorization data.');
    }
};
