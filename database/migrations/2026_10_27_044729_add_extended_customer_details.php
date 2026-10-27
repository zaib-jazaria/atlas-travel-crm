<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('Customer', function (Blueprint $table): void {
            $table->string('customerType', 24)->default('BUSINESS');
            $table->text('description')->nullable();
            $table->string('defaultPaymentTerm', 100)->nullable();
            $table->string('salesperson', 100)->nullable();
            $table->string('phone2', 40)->nullable();
            $table->string('fax', 40)->nullable();
            $table->string('website', 180)->nullable();
            $table->string('emailCc', 180)->nullable();
            $table->boolean('governmentExempt')->default(false);
            $table->boolean('requiresEinvoice')->default(false);
            $table->string('salesTaxExemptionCertNo', 100)->nullable();
            $table->string('sstRegistrationNo', 50)->nullable();
            $table->date('sstCommenceDate')->nullable();
            $table->date('sstCeaseDate')->nullable();
            $table->string('deliveryAddressLine1', 180)->nullable();
            $table->string('deliveryAddressLine2', 180)->nullable();
            $table->string('deliveryCity', 100)->nullable();
            $table->string('deliveryState', 100)->nullable();
            $table->string('deliveryPostalCode', 20)->nullable();
            $table->string('deliveryCountry', 2)->nullable();
        });
        DB::table('Customer')->whereIn('identificationType', ['NRIC', 'PASSPORT', 'ARMY'])->update(['customerType' => 'INDIVIDUAL']);

        Schema::create('CustomerContactPerson', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('customerId');
            $table->string('name', 160);
            $table->string('phone', 40)->nullable();
            $table->string('email', 180)->nullable();
            $table->string('jobTitle', 100)->nullable();
            $table->timestamp('createdAt')->useCurrent();
            $table->timestamp('updatedAt')->nullable();
            $table->foreign('accountBookId')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->foreign('customerId')->references('id')->on('Customer')->cascadeOnDelete();
            $table->index(['accountBookId', 'customerId']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('CustomerContactPerson');
        Schema::table('Customer', function (Blueprint $table): void {
            $table->dropColumn([
                'customerType', 'description', 'defaultPaymentTerm', 'salesperson', 'phone2', 'fax', 'website', 'emailCc',
                'governmentExempt', 'requiresEinvoice', 'salesTaxExemptionCertNo', 'sstRegistrationNo', 'sstCommenceDate',
                'sstCeaseDate', 'deliveryAddressLine1', 'deliveryAddressLine2', 'deliveryCity', 'deliveryState',
                'deliveryPostalCode', 'deliveryCountry',
            ]);
        });
    }
};
