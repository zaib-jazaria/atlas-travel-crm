<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('AtlasPayrollRemuneration', function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('accountBookId', 36);
            $table->string('payrollRunId', 36);
            $table->string('employeeId', 36);
            $table->decimal('basicSalary', 18, 2)->default(0);
            $table->decimal('allowances', 18, 2)->default(0);
            $table->decimal('commission', 18, 2)->default(0);
            $table->decimal('bonus', 18, 2)->default(0);
            $table->decimal('overtime', 18, 2)->default(0);
            $table->decimal('benefitsInKind', 18, 2)->default(0);
            $table->decimal('livingAccommodation', 18, 2)->default(0);
            $table->decimal('gratuity', 18, 2)->default(0);
            $table->decimal('taxBorneByEmployer', 18, 2)->default(0);
            $table->decimal('taxExemptRemuneration', 18, 2)->default(0);
            $table->decimal('employeeEpf', 18, 2)->default(0);
            $table->decimal('employeeSocso', 18, 2)->default(0);
            $table->decimal('employeeEis', 18, 2)->default(0);
            $table->decimal('pcb', 18, 2)->default(0);
            $table->decimal('cp38', 18, 2)->default(0);
            $table->string('reviewedById', 36);
            $table->timestampTz('reviewedAt', 6);
            $table->timestampTz('createdAt', 6)->useCurrent();
            $table->timestampTz('updatedAt', 6)->useCurrent();
            $table->unique(['payrollRunId', 'employeeId'], 'AtlasPayrollRemuneration_run_employee_unique');
            $table->index(['accountBookId', 'employeeId', 'payrollRunId'], 'AtlasPayrollRemuneration_annual_lookup');
            $table->foreign('accountBookId')->references('id')->on('AccountBook')->cascadeOnDelete();
            $table->foreign('payrollRunId')->references('id')->on('AtlasPayrollRun')->cascadeOnDelete();
            $table->foreign('employeeId')->references('id')->on('AtlasEmployee')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('AtlasPayrollRemuneration');
    }
};
