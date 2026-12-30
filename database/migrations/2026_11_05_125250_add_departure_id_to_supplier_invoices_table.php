<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('SupplierInvoice', 'departureId')) {
            Schema::table('SupplierInvoice', function (Blueprint $table) {
                $table->string('departureId', 36)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('SupplierInvoice', 'departureId')) {
            Schema::table('SupplierInvoice', function (Blueprint $table) {
                $table->dropIndex(['departureId']);
                $table->dropColumn('departureId');
            });
        }
    }
};
