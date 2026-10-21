<?php

namespace Tests\Feature;

use App\Support\DocumentNumber;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InvoiceNumberingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-22 10:00:00', 'Asia/Kuala_Lumpur'));
        Schema::create('AccountBook', function (Blueprint $table): void {
            $table->string('id')->primary();
        });
        Schema::create('CustomerInvoice', function (Blueprint $table): void {
            $table->string('accountBookId');
            $table->string('number');
        });
        Schema::create('document_sequence', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('prefix');
            $table->integer('nextValue');
            $table->timestamp('updatedAt');
            $table->unique(['accountBookId', 'prefix']);
        });
        DB::table('AccountBook')->insert([['id' => 'company'], ['id' => 'other']]);
    }

    public function test_invoices_share_daily_numbering_across_branches_and_restart_next_day(): void
    {
        $numbers = app(DocumentNumber::class);
        $this->assertSame('INV-20261022-01', $numbers->next('company', 'INV'));
        $this->assertSame('INV-20261022-02', $numbers->next('company', 'INV', 5, 'branch-one'));
        $this->assertSame('INV-20261022-03', $numbers->next('company', 'INV', 5, 'branch-two'));
        $this->assertSame('INV-20261022-01', $numbers->next('other', 'INV'));
        $this->travelTo(Carbon::parse('2026-10-23 00:00:00', 'Asia/Kuala_Lumpur'));
        $this->assertSame('INV-20261023-01', $numbers->next('company', 'INV'));
    }

    public function test_invoice_number_uses_malaysia_date_at_midnight(): void
    {
        $this->travelTo(Carbon::parse('2026-10-22 16:00:00', 'UTC'));
        $this->assertSame('INV-20261023-01', app(DocumentNumber::class)->next('company', 'INV'));
    }

    public function test_existing_invoice_numbers_are_preserved_and_never_reused(): void
    {
        DB::table('CustomerInvoice')->insert([
            ['accountBookId' => 'company', 'number' => 'INV-00001'],
            ['accountBookId' => 'company', 'number' => 'INV-20261022-09'],
        ]);
        $this->assertSame('INV-20261022-10', app(DocumentNumber::class)->next('company', 'INV'));
        $this->assertDatabaseHas('CustomerInvoice', ['number' => 'INV-00001']);
        $this->assertDatabaseCount('CustomerInvoice', 2);
    }

    public function test_counter_expands_after_ninety_nine_and_keeps_reserved_numbers(): void
    {
        $numbers = app(DocumentNumber::class);
        $numbers->next('company', 'INV');
        DB::table('document_sequence')->where('accountBookId', 'company')->update(['nextValue' => 99]);
        $this->assertSame('INV-20261022-100', $numbers->next('company', 'INV'));
        $this->assertSame('INV-20261022-101', $numbers->next('company', 'INV'));
    }

    public function test_rolled_back_invoice_does_not_advance_the_daily_counter(): void
    {
        DB::beginTransaction();
        $this->assertSame('INV-20261022-01', app(DocumentNumber::class)->next('company', 'INV'));
        DB::rollBack();
        $this->assertSame('INV-20261022-01', app(DocumentNumber::class)->next('company', 'INV'));
    }

    public function test_manual_invoice_number_cannot_bypass_the_standard(): void
    {
        $this->expectException(ValidationException::class);
        app(DocumentNumber::class)->next('company', 'INV', 5, null, 'CUSTOM-001');
    }
}
