<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class BookingWorkflowTest extends TestCase
{
    private const PACKAGE_ID = '11111111-1111-4111-8111-111111111111';

    public function test_custom_travel_role_keeps_quotation_links_and_advance_payments_scoped_to_assigned_bookings(): void
    {
        $this->seedData();
        Storage::fake('local');
        $salesUser = $this->assignCustomTravelRole();
        $payload = ['customerName' => 'Amina', 'customerPhone' => '+60123456789', 'packageId' => self::PACKAGE_ID,
            'departureDate' => '2026-12-15', 'travelers' => 2];
        $this->actingAs($salesUser)->post('/travel/bookings', $payload)
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('quoteUrl');
        $bookingId = DB::table('TravelBooking')->value('id');
        $this->assertDatabaseHas('TravelQuoteRevision', ['bookingId' => $bookingId, 'status' => 'LINK_READY']);

        $this->put('/travel/bookings/'.$bookingId, [...$payload, 'travelers' => 3])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('quoteUrl');
        $this->assertDatabaseHas('TravelQuoteRevision', ['bookingId' => $bookingId, 'version' => 2, 'status' => 'LINK_READY']);
        $this->assertDatabaseHas('TravelQuoteRevision', ['bookingId' => $bookingId, 'version' => 1, 'status' => 'SUPERSEDED']);
        $foreignBooking = (array) DB::table('TravelBooking')->where('id', $bookingId)->first();
        DB::table('TravelBooking')->insert([...$foreignBooking, 'id' => 'another-booking', 'reference' => 'OTHER', 'salesUserId' => 'another-user']);
        $this->put('/travel/bookings/another-booking', $payload)->assertNotFound();
        $this->post('/travel/bookings/another-booking/quote-link')->assertNotFound();

        $payment = ['requestId' => '33333333-3333-4333-8333-333333333333', 'date' => '2026-11-06', 'amount' => 200, 'method' => 'BANK'];
        $this->post('/travel/payments/bookings/another-booking', [...$payment,
            'proof' => UploadedFile::fake()->createWithContent('slip.pdf', "%PDF-1.4\n1 0 obj\n")])->assertNotFound();
        $this->post('/travel/payments/bookings/'.$bookingId, [...$payment,
            'proof' => UploadedFile::fake()->createWithContent('slip.pdf', "%PDF-1.4\n1 0 obj\n")])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('TravelUnallocatedDeposit', ['bookingId' => $bookingId, 'amount' => 200, 'created_by_id' => 'owner']);
        $this->assertDatabaseCount('CustomerPayment', 1);
        $this->assertDatabaseCount('CustomerInvoice', 0);
        Schema::create('AtlasEmployee', function (Blueprint $table): void {
            $table->string('id');
            $table->string('fullName');
            $table->string('accountBookId');
            $table->string('userId');
            $table->string('employmentStatus');
        });
        $this->get('/travel/payments')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('invoices', 1)->where('invoices.0.id', $bookingId)->where('invoices.0.paymentAvailable', 2500));
        $this->get('/travel/payments/'.DB::table('CustomerPayment')->value('id').'/proof')->assertOk();
    }

    public function test_custom_travel_role_can_request_superior_approval_only_for_its_own_accepted_quotation(): void
    {
        $this->seedData();
        $this->actingAs($this->assignCustomTravelRole())->post('/travel/bookings', [
            'customerName' => 'Amina', 'customerPhone' => '+60123456789', 'packageId' => self::PACKAGE_ID,
            'departureDate' => '2026-12-15', 'travelers' => 2,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $bookingId = DB::table('TravelBooking')->value('id');
        $this->acceptQuoteForTest($bookingId);
        $foreignBooking = (array) DB::table('TravelBooking')->where('id', $bookingId)->first();
        DB::table('TravelBooking')->insert([...$foreignBooking, 'id' => 'another-booking', 'reference' => 'OTHER', 'salesUserId' => 'another-user']);
        $this->post('/travel/bookings/another-booking/edit-requests', ['reason' => 'Customer wants to change travel dates.'])->assertNotFound();
        $this->post('/travel/bookings/'.$bookingId.'/edit-requests', ['reason' => 'Customer wants to change travel dates.'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('AtlasBookingEditRequest', ['bookingId' => $bookingId, 'requestedById' => 'owner', 'status' => 'PENDING']);
        $this->assertDatabaseCount('AtlasBookingEditRequest', 1);
        $this->post('/travel/booking-edit-requests/'.DB::table('AtlasBookingEditRequest')->value('id').'/decision', ['decision' => 'APPROVED'])
            ->assertForbidden();
    }

    public function test_accepted_quote_edit_requires_a_different_superiors_approval_and_new_customer_acceptance(): void
    {
        $this->seedData();
        DB::table('User')->insert(['id' => 'admin', 'name' => 'Admin', 'email' => 'admin@example.test',
            'passwordHash' => 'hash', 'role' => 'ADMIN', 'accountBookId' => 'company', 'active' => true]);
        $owner = User::query()->findOrFail('owner');
        $this->actingAs($owner)->post('/travel/bookings', ['customerName' => 'Amina', 'customerPhone' => '+60123456789',
            'packageId' => self::PACKAGE_ID, 'departureDate' => '2026-12-15', 'travelers' => 2])
            ->assertRedirect('/modules/travel/bookings')->assertSessionHas('quoteUrl');
        $bookingId = DB::table('TravelBooking')->value('id');
        DB::table('TravelQuoteRevision')->where('bookingId', $bookingId)->update([
            'status' => 'ACCEPTED', 'respondedAt' => now(), 'respondent' => 'Amina',
        ]);
        $this->get("/travel/bookings/{$bookingId}/edit")->assertForbidden();
        $change = ['customerName' => 'Amina', 'customerPhone' => '+60123456789', 'packageId' => self::PACKAGE_ID,
            'departureDate' => '2026-12-15', 'travelers' => 2];
        $this->put("/travel/bookings/{$bookingId}", $change)->assertSessionHasErrors('booking');
        $this->post("/travel/bookings/{$bookingId}/edit-requests", ['reason' => 'Customer asked to revise the quotation price.'])
            ->assertSessionHasNoErrors();
        $requestId = DB::table('AtlasBookingEditRequest')->value('id');
        $this->post("/travel/booking-edit-requests/{$requestId}/decision", ['decision' => 'APPROVED'])
            ->assertSessionHasErrors('decision');
        $this->actingAs(User::query()->findOrFail('admin'))
            ->post("/travel/booking-edit-requests/{$requestId}/decision", ['decision' => 'APPROVED'])->assertSessionHasNoErrors();
        Schema::create('AtlasEmployee', function (Blueprint $table): void {
            $table->string('id');
            $table->string('fullName');
            $table->string('accountBookId');
            $table->string('userId');
            $table->string('employmentStatus');
        });
        $this->actingAs($owner)->get("/travel/bookings/{$bookingId}/edit")->assertOk();
        $this->actingAs($owner)->put("/travel/bookings/{$bookingId}", $change)->assertSessionHasNoErrors()->assertSessionHas('quoteUrl');
        $this->assertSame('CONSUMED', DB::table('AtlasBookingEditRequest')->value('status'));
        $this->assertSame('SUPERSEDED', DB::table('TravelQuoteRevision')->value('status'));
        $this->assertSame('LINK_READY', DB::table('TravelQuoteRevision')->where('bookingId', $bookingId)->orderByDesc('version')->value('status'));
        $this->post("/travel/bookings/{$bookingId}/confirm")->assertSessionHasErrors('booking');
        $this->assertDatabaseCount('CustomerInvoice', 0);
        DB::table('TravelQuoteRevision')->insert(['id' => 'revision-2', 'bookingId' => $bookingId, 'version' => 3,
            'tokenHash' => 'hash-2', 'snapshot' => '{}', 'status' => 'ACCEPTED', 'expiresAt' => now()->addDay(),
            'respondedAt' => now(), 'respondent' => 'Amina', 'createdById' => 'owner', 'createdAt' => now()]);
        $this->post("/travel/bookings/{$bookingId}/confirm")
            ->assertRedirect('/modules/travel/bookings')->assertSessionHas('openInvoiceBookingId', $bookingId);
        $this->assertDatabaseCount('CustomerInvoice', 1);
    }

    public function test_booking_refund_requires_approval_before_creating_a_credit_note(): void
    {
        $this->seedData();
        (require database_path('migrations/2026_11_01_171925_create_atlas_booking_refund_debit_notes_table.php'))->up();
        (require database_path('migrations/2026_11_01_173529_create_atlas_booking_refunds_table.php'))->up();
        Schema::create('CreditNote', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('customerId');
            $table->string('invoiceId')->nullable();
            $table->string('number');
            $table->date('date');
            $table->string('reason')->nullable();
            $table->string('currency');
            $table->decimal('subtotal', 18, 2);
            $table->decimal('taxTotal', 18, 2);
            $table->decimal('total', 18, 2);
            $table->string('status');
            $table->string('einvoiceStatus')->nullable();
            $table->string('notes')->nullable();
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('CreditNoteLine', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('creditNoteId');
            $table->string('itemId')->nullable();
            $table->string('description');
            $table->decimal('quantity', 18, 4);
            $table->decimal('unitPrice', 18, 4);
            $table->decimal('discount', 18, 2);
            $table->string('taxCodeId')->nullable();
            $table->decimal('taxAmount', 18, 2);
            $table->decimal('subtotal', 18, 2);
            $table->decimal('total', 18, 2);
            $table->integer('lineNo');
        });
        (require database_path('migrations/2026_11_03_000001_link_booking_refunds_to_credit_notes.php'))->up();
        $owner = User::query()->findOrFail('owner');
        $this->actingAs($owner)->post('/travel/bookings', [
            'customerName' => 'Amina', 'customerPhone' => '+60123456789', 'packageId' => self::PACKAGE_ID,
            'departureDate' => '2026-12-15', 'travelers' => 2,
        ])->assertRedirect();
        $bookingId = DB::table('TravelBooking')->value('id');
        $this->acceptQuoteForTest($bookingId);
        $this->post('/travel/bookings/'.$bookingId.'/confirm')->assertRedirect();
        $invoice = DB::table('CustomerInvoice')->first();
        DB::table('CustomerInvoice')->where('id', $invoice->id)->update(['paid' => '100.00', 'balance' => '1700.00']);

        $firstRequestId = '22222222-2222-4222-8222-222222222222';
        $this->post("/travel/bookings/{$bookingId}/refunds", [
            'requestId' => $firstRequestId, 'amount' => '60.00', 'reason' => 'Customer refund',
        ])->assertRedirect('/finance/refunds');
        $refund = DB::table('AtlasBookingRefund')->first();
        $this->assertSame('PENDING', $refund->status);
        $this->assertSame($bookingId, $refund->bookingId);
        $this->assertSame($invoice->id, $refund->invoiceId);
        $this->assertSame($invoice->customerId, $refund->customerId);
        $this->assertSame(0, DB::table('AtlasBookingRefundDebitNote')->count());
        $this->assertDatabaseCount('CreditNote', 0);

        $this->post("/travel/bookings/{$bookingId}/refunds", [
            'requestId' => $firstRequestId, 'amount' => '60.00',
        ])->assertRedirect('/finance/refunds');
        $this->assertSame(1, DB::table('AtlasBookingRefund')->count());

        $this->post("/travel/bookings/{$bookingId}/refunds", [
            'requestId' => '33333333-3333-4333-8333-333333333333', 'amount' => '40.01',
        ])->assertSessionHasErrors('amount');
        $this->post("/finance/refunds/{$refund->id}/approve")->assertRedirect('/finance/adjustments?type=credit');
        $note = DB::table('CreditNote')->first();
        $this->assertSame('CN-00001', $note->number);
        $this->assertDatabaseHas('AtlasBookingRefund', ['id' => $refund->id, 'creditNoteId' => $note->id]);
        $this->assertDatabaseHas('CreditNote', ['id' => $note->id, 'invoiceId' => $invoice->id, 'total' => 60, 'status' => 'ISSUED']);
        $this->assertDatabaseCount('CreditNoteLine', 1);
        $this->assertDatabaseCount('AtlasBookingRefundDebitNote', 0);
        $this->assertSame($refund->id, DB::table('AtlasBookingRefund')->value('id'));
        $this->assertSame('APPROVED', DB::table('AtlasBookingRefund')->value('status'));
        $this->post("/finance/refunds/{$refund->id}/approve")->assertSessionHasErrors('refund');
        $this->assertDatabaseCount('CreditNote', 1);
        $this->post("/travel/bookings/{$bookingId}/refunds", [
            'requestId' => '44444444-4444-4444-8444-444444444444', 'amount' => '40.00',
        ])->assertRedirect('/finance/refunds');
        $secondRefundId = DB::table('AtlasBookingRefund')->where('status', 'PENDING')->value('id');
        $this->post("/finance/refunds/{$secondRefundId}/reject", ['rejectionReason' => 'Customer changed mind'])
            ->assertRedirect('/finance/refunds');
        $this->assertSame('REJECTED', DB::table('AtlasBookingRefund')->where('id', $secondRefundId)->value('status'));
        $this->assertDatabaseCount('CreditNote', 1);
    }

    public function test_quote_is_saved_with_itemised_extras_and_correct_total(): void
    {
        $this->seedData();
        $this->actingAs(User::query()->findOrFail('owner'))->post('/travel/bookings', [
            'customerName' => 'Amina', 'customerPhone' => '+60123456789', 'customerEmail' => 'AMINA@EXAMPLE.TEST', 'packageId' => self::PACKAGE_ID,
            'departureDate' => '2026-12-15', 'travelers' => 2, 'sellUnitPrice' => 900,
            'extraItems' => [['name' => 'Tipping', 'quantity' => 1, 'unitPrice' => 40, 'perTraveler' => true]],
        ])->assertRedirect('/modules/travel/bookings')->assertSessionHas('quoteUrl');

        $booking = DB::table('TravelBooking')->first();
        $initialQuote = DB::table('TravelQuoteRevision')->where('bookingId', $booking->id)->orderByDesc('version')->first();
        $initialToken = basename(parse_url((string) session('quoteUrl'), PHP_URL_PATH));
        $this->assertSame('LINK_READY', $initialQuote->status);
        $this->assertSame(hash('sha256', $initialToken), $initialQuote->tokenHash);
        $this->assertSame('QUOTED', $booking->status);
        $this->assertEquals(1880, $booking->total);
        $this->assertEquals(100, $booking->discountPerTraveler);
        $this->assertSame('2026-12-15', $booking->requestedDepartureDate);
        $this->assertSame('amina@example.test', DB::table('TravelCustomer')->value('email'));
        $this->assertSame('owner', $booking->created_by_id);
        $this->assertSame(now()->toDateString(), $booking->created_at);
        Schema::create('AtlasEmployee', function (Blueprint $table): void {
            $table->string('id');
            $table->string('fullName');
            $table->string('accountBookId');
            $table->string('userId');
            $table->string('employmentStatus');
        });
        (require database_path('migrations/2026_11_01_171925_create_atlas_booking_refund_debit_notes_table.php'))->up();
        (require database_path('migrations/2026_11_01_173529_create_atlas_booking_refunds_table.php'))->up();
        $this->actingAs(User::query()->findOrFail('owner'))->get('/modules/travel/bookings')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('bookings.data.0.createdBy', 'Owner')->where('bookings.data.0.created_at', $booking->created_at));
        $this->actingAs(User::query()->findOrFail('owner'))->get('/travel/bookings/'.$booking->id.'/edit')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('booking.createdBy', 'Owner')->where('booking.created_at', $booking->created_at));
        $this->actingAs(User::query()->findOrFail('owner'))->put('/travel/bookings/'.$booking->id, [
            'customerName' => 'Amina', 'customerPhone' => '+60123456789', 'packageId' => self::PACKAGE_ID, 'departureDate' => '2026-12-15', 'travelers' => 2,
            'created_by_id' => 'someone-else', 'created_at' => '2000-01-01',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('TravelBooking', ['id' => $booking->id, 'created_by_id' => 'owner', 'created_at' => $booking->created_at]);
    }

    public function test_new_booking_uses_the_package_list_price_for_each_passenger_category(): void
    {
        $this->seedData();
        $this->actingAs(User::query()->findOrFail('owner'))->post('/travel/bookings', [
            'customerName' => 'Amina', 'customerPhone' => '+60123456789', 'packageId' => self::PACKAGE_ID, 'departureDate' => '2026-12-15',
            'adults' => 1, 'childrenWithBed' => 1, 'childrenWithoutBed' => 1, 'infants' => 1, 'single' => 1,
        ])->assertRedirect('/modules/travel/bookings');

        $booking = DB::table('TravelBooking')->first();
        $this->assertSame(5, $booking->travelers);
        $this->assertEquals(900, $booking->adultUnitPrice);
        $this->assertEquals(700, $booking->childWithBedUnitPrice);
        $this->assertEquals(500, $booking->childWithoutBedUnitPrice);
        $this->assertEquals(100, $booking->infantUnitPrice);
        $this->assertEquals(1500, $booking->singleUnitPrice);
        $this->assertEquals(3700, $booking->total);
    }

    public function test_quotation_saves_adult_child_and_infant_breakdown_and_prices_all_travellers(): void
    {
        $this->seedData();
        $this->actingAs(User::query()->findOrFail('owner'))->post('/travel/bookings', [
            'customerName' => 'Amina', 'customerPhone' => '+60123456789', 'packageId' => self::PACKAGE_ID,
            'departureDate' => '2026-12-15', 'adults' => 2, 'children' => 1, 'infants' => 1,
            'sellUnitPrice' => 900,
        ])->assertRedirect('/modules/travel/bookings');

        $booking = DB::table('TravelBooking')->first();
        $this->assertSame(2, $booking->adults);
        $this->assertSame(1, $booking->children);
        $this->assertSame(1, $booking->infants);
        $this->assertSame(4, $booking->travelers);
        $this->assertEquals(3600, $booking->total);
    }

    public function test_quotation_saves_five_passenger_prices_and_customs_extra_details(): void
    {
        $this->seedData();
        $this->actingAs(User::query()->findOrFail('owner'))->post('/travel/bookings', [
            'customerName' => 'Amina', 'customerPhone' => '+60123456789', 'packageId' => self::PACKAGE_ID, 'departureDate' => '2026-12-15',
            'adults' => 1, 'childrenWithBed' => 1, 'childrenWithoutBed' => 1, 'infants' => 1, 'single' => 1,
            'adultUnitPrice' => 1000, 'childWithBedUnitPrice' => 700, 'childWithoutBedUnitPrice' => 500,
            'infantUnitPrice' => 100, 'singleUnitPrice' => 1200,
            'extraItems' => [['type' => 'CUSTOMS', 'details' => 'Airport departure tax', 'quantity' => 1, 'unitPrice' => 50, 'perTraveler' => false]],
        ])->assertRedirect('/modules/travel/bookings');

        $booking = DB::table('TravelBooking')->first();
        $this->assertSame(5, $booking->travelers);
        $this->assertSame(2, $booking->children);
        $this->assertSame(1, $booking->childrenWithBed);
        $this->assertSame(1, $booking->childrenWithoutBed);
        $this->assertEquals(3550, $booking->total);
        $this->assertSame('Customs: Airport departure tax', json_decode($booking->extraItems, true)[0]['name']);
        $this->assertSame('Airport departure tax', json_decode($booking->extraItems, true)[0]['details']);
        $this->actingAs(User::query()->findOrFail('owner'))->post("/travel/bookings/{$booking->id}/quote-link")->assertRedirect();
        $snapshot = json_decode(DB::table('TravelQuoteRevision')->value('snapshot'), true);
        $this->assertSame(5, array_sum(array_column($snapshot['passengerTypes'], 'count')));
        $this->assertSame(1200, $snapshot['passengerTypes'][4]['unitPrice']);
        $this->assertSame('Airport departure tax', $snapshot['extras'][0]['details']);
        $token = basename(parse_url((string) session('quoteUrl'), PHP_URL_PATH));
        $signature = 'data:image/png;base64,'.base64_encode($this->signaturePng());
        $this->post("/quote/{$token}/respond", ['decision' => 'ACCEPTED', 'respondent' => 'Amina', 'signature' => $signature])->assertRedirect();
        $this->actingAs(User::query()->findOrFail('owner'))->post("/travel/bookings/{$booking->id}/confirm")->assertRedirect();
        $this->assertEquals(3550, DB::table('CustomerInvoice')->value('total'), (string) DB::table('TravelBooking')->value('financeSyncError'));
        $this->assertEquals(3550, DB::table('CustomerInvoiceLine')->sum('total'));
    }

    public function test_cross_company_booking_cannot_be_edited(): void
    {
        $this->seedData();
        DB::table('TravelBooking')->insert(['id' => 'foreign', 'accountBookId' => 'other', 'reference' => 'FOREIGN', 'status' => 'QUOTED']);
        $this->actingAs(User::query()->findOrFail('owner'))->get('/travel/bookings/foreign/edit')->assertNotFound();
    }

    public function test_quote_link_acceptance_keeps_booking_unconfirmed(): void
    {
        $this->seedData();
        $this->actingAs(User::query()->findOrFail('owner'))->post('/travel/bookings', [
            'customerName' => 'Amina', 'customerPhone' => '+60123456789', 'packageId' => self::PACKAGE_ID,
            'departureDate' => '2026-12-15', 'travelers' => 2,
        ])->assertRedirect();
        $booking = DB::table('TravelBooking')->first();
        $this->actingAs(User::query()->findOrFail('owner'))
            ->post("/travel/bookings/{$booking->id}/quote-link")->assertRedirect();
        $url = session('quoteUrl');
        $this->assertIsString($url);
        $token = basename(parse_url($url, PHP_URL_PATH));
        $quote = DB::table('TravelQuoteRevision')->where('bookingId', $booking->id)->orderByDesc('version')->first();
        $this->assertSame(hash('sha256', $token), $quote->tokenHash);
        $snapshot = json_decode($quote->snapshot, true);
        $snapshot['company']['logo'] = 'data:image/png;base64,'.base64_encode($this->signaturePng());
        DB::table('TravelQuoteRevision')->where('id', $quote->id)->update(['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
        $this->get("/quote/{$token}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Travel/PublicQuote')->has('quote.snapshot.passengerTypes', 1)
            ->where('quote.snapshot.passengerTypes.0.type', 'Adult'));
        $signature = 'data:image/png;base64,'.base64_encode($this->signaturePng());
        $this->post("/quote/{$token}/respond", ['decision' => 'ACCEPTED', 'respondent' => 'Amina', 'signature' => $signature])
            ->assertRedirect("/quote/{$token}");
        $this->assertSame('ACCEPTED', DB::table('TravelQuoteRevision')->where('bookingId', $booking->id)->orderByDesc('version')->value('status'));
        $this->assertSame('QUOTED', DB::table('TravelBooking')->value('status'));
        $reminder = DB::table('TravelReminder')->where('kind', 'QUOTE_RESPONSE')->first();
        $this->assertNotNull($reminder);
        $this->assertSame($booking->id, $reminder->targetId);
        $this->assertSame('owner', $reminder->assigneeId);
        $this->assertStringContainsString('accepted', strtolower($reminder->title));
        $pdfResponse = $this->actingAs(User::query()->findOrFail('owner'))->get("/travel/bookings/{$booking->id}/accepted-quote/pdf")
            ->assertOk()->assertHeader('content-type', 'application/pdf')
            ->assertHeader('pragma', 'no-cache')->assertSee('%PDF-', false);
        $this->assertStringContainsString('no-store', $pdfResponse->headers->get('cache-control'));
        $this->assertGreaterThanOrEqual(2, substr_count($pdfResponse->getContent(), '/Subtype /Image'), 'The accepted quotation PDF must embed both the company logo and customer signature.');
        $this->post("/quote/{$token}/respond", ['decision' => 'ACCEPTED', 'respondent' => 'Amina', 'signature' => $signature])
            ->assertSessionHasErrors('decision');
        $this->assertSame(1, DB::table('TravelReminder')->where('kind', 'QUOTE_RESPONSE')->count());
    }

    public function test_confirmed_custom_date_creates_departure_and_posted_invoice_once(): void
    {
        $this->seedData();
        $this->actingAs(User::query()->findOrFail('owner'))->post('/travel/bookings', [
            'customerName' => 'Amina', 'customerPhone' => '+60123456789', 'packageId' => self::PACKAGE_ID,
            'departureDate' => '2026-12-15', 'travelers' => 2,
        ])->assertRedirect();
        $bookingId = DB::table('TravelBooking')->value('id');
        $this->acceptQuoteForTest($bookingId);
        $this->actingAs(User::query()->findOrFail('owner'))
            ->post("/travel/bookings/{$bookingId}/confirm")->assertRedirect();
        $booking = DB::table('TravelBooking')->where('id', $bookingId)->first();
        $this->assertSame('CONFIRMED', $booking->status);
        $this->assertNotNull($booking->departureId);
        $this->assertSame('2026-12-15', DB::table('TravelDeparture')->value('departureDate'));
        $this->assertSame('INV-'.now('Asia/Kuala_Lumpur')->format('Ymd').'-01', $booking->financeInvoiceNumber);
        $this->assertEquals(1800, DB::table('CustomerInvoice')->value('total'));
        $this->assertSame(1, DB::table('CustomerInvoice')->count());
        $this->assertSame(1, DB::table('JournalEntry')->count());
        $this->actingAs(User::query()->findOrFail('owner'))
            ->post("/travel/bookings/{$bookingId}/confirm")->assertRedirect('/modules/travel/bookings');
        $this->assertSame(1, DB::table('CustomerInvoice')->count());
    }

    public function test_invoice_receipt_updates_finance_and_is_idempotent(): void
    {
        $this->seedData();
        Storage::fake('local');
        $owner = User::query()->findOrFail('owner');
        $this->actingAs($owner)->post('/travel/bookings', [
            'customerName' => 'Amina', 'customerPhone' => '+60123456789', 'packageId' => self::PACKAGE_ID,
            'departureDate' => '2026-12-15', 'travelers' => 2,
        ])->assertRedirect();
        $bookingId = DB::table('TravelBooking')->value('id');
        $this->acceptQuoteForTest($bookingId);
        $this->actingAs($owner)->post("/travel/bookings/{$bookingId}/confirm")->assertRedirect();
        $payload = ['requestId' => '22222222-2222-4222-8222-222222222222', 'date' => '2026-10-16',
            'amount' => 500, 'method' => 'BANK', 'proof' => UploadedFile::fake()->createWithContent('slip.pdf', "%PDF-1.4\n1 0 obj\n")];
        $this->actingAs($owner)->post("/travel/payments/bookings/{$bookingId}", $payload)->assertRedirect();
        $invoice = DB::table('CustomerInvoice')->first();
        $this->assertEquals(500, $invoice->paid);
        $this->assertEquals(1300, $invoice->balance);
        $this->assertSame(1, DB::table('TravelBookingPayment')->count());
        $this->assertSame(1, DB::table('CustomerPayment')->count());
        $this->assertDatabaseHas('TravelBookingPayment', ['created_by_id' => $owner->id, 'created_at' => now()->toDateString()]);
        $this->assertSame(2, DB::table('JournalEntry')->count());
        $this->actingAs($owner)->get('/travel/payments/'.DB::table('CustomerPayment')->value('id').'/proof')->assertOk();
        $this->actingAs($owner)->post("/travel/payments/bookings/{$bookingId}", [
            ...$payload, 'proof' => UploadedFile::fake()->createWithContent('slip.pdf', "%PDF-1.4\n1 0 obj\n"),
        ])->assertRedirect();
        $this->assertSame(1, DB::table('CustomerPayment')->count());
        Schema::create('AtlasEmployee', function (Blueprint $table): void {
            $table->string('id');
            $table->string('fullName');
            $table->string('accountBookId');
            $table->string('userId');
            $table->string('employmentStatus');
        });
        $this->get('/travel/payments')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('receipts.0.createdBy', 'Owner')->where('receipts.0.created_at', now()->toDateString()));
    }

    public function test_unallocated_deposit_posts_to_customer_deposit_account(): void
    {
        $this->seedData();
        Storage::fake('local');
        $this->actingAs(User::query()->findOrFail('owner'))->post('/travel/payments/deposits', [
            'requestId' => '33333333-3333-4333-8333-333333333333', 'customerName' => 'Nadia',
            'customerEmail' => 'nadia@example.test', 'date' => '2026-10-16', 'amount' => 300,
            'method' => 'BANK', 'proof' => UploadedFile::fake()->createWithContent('slip.pdf', "%PDF-1.4\n1 0 obj\n"),
        ])->assertRedirect();
        $this->assertSame(1, DB::table('TravelUnallocatedDeposit')->count());
        $this->assertSame(0, DB::table('CustomerPaymentApplication')->count());
        $this->assertEquals(300, DB::table('CustomerPayment')->value('amount'));
        $this->assertSame('deposit', DB::table('JournalLine')->where('credit', 300)->value('accountId'));
        $this->assertDatabaseHas('TravelUnallocatedDeposit', ['created_by_id' => 'owner', 'created_at' => now()->toDateString()]);
        Schema::create('AtlasEmployee', function (Blueprint $table): void {
            $table->string('id');
            $table->string('fullName');
            $table->string('accountBookId');
            $table->string('userId');
            $table->string('employmentStatus');
        });
        $this->get('/travel/payments')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('deposits.0.createdBy', 'Owner')->where('deposits.0.created_at', now()->toDateString()));
    }

    public function test_deposit_allocation_reduces_invoice_balance_and_posts_transfer(): void
    {
        $this->seedData();
        Storage::fake('local');
        $owner = User::query()->findOrFail('owner');
        $this->actingAs($owner)->post('/travel/payments/deposits', [
            'requestId' => '33333333-3333-4333-8333-333333333333', 'customerName' => 'Amina',
            'customerEmail' => 'amina@example.test', 'date' => '2026-10-16', 'amount' => 300,
            'method' => 'BANK', 'proof' => UploadedFile::fake()->createWithContent('slip.pdf', "%PDF-1.4\n1 0 obj\n"),
        ])->assertRedirect();
        $this->actingAs($owner)->post('/travel/bookings', [
            'customerName' => 'Amina', 'customerPhone' => '+60123456789', 'customerEmail' => 'amina@example.test', 'packageId' => self::PACKAGE_ID,
            'departureDate' => '2026-12-15', 'travelers' => 2,
        ])->assertRedirect();
        $bookingId = DB::table('TravelBooking')->value('id');
        $this->acceptQuoteForTest($bookingId);
        $this->actingAs($owner)->post("/travel/bookings/{$bookingId}/confirm")->assertRedirect();
        $depositId = DB::table('TravelUnallocatedDeposit')->value('id');
        $this->actingAs($owner)->post("/travel/payments/deposits/{$depositId}/allocate", [
            'bookingId' => $bookingId, 'amount' => 200,
        ])->assertRedirect();
        $this->assertEquals(200, DB::table('CustomerInvoice')->value('paid'));
        $this->assertEquals(1600, DB::table('CustomerInvoice')->value('balance'));
        $this->assertSame(1, DB::table('TravelDepositAllocation')->count());
        $this->assertSame(3, DB::table('JournalEntry')->count());
        $this->actingAs($owner)->post("/travel/payments/deposits/{$depositId}/allocate", [
            'bookingId' => $bookingId, 'amount' => 200,
        ])->assertSessionHasErrors('bookingId');
    }

    public function test_confirmation_opens_invoice_with_booking_details_and_pdf_download(): void
    {
        $this->seedData();
        $this->actingAs(User::query()->findOrFail('owner'))->post('/travel/bookings', [
            'customerName' => 'Amina', 'customerPhone' => '+60123456789', 'packageId' => self::PACKAGE_ID,
            'departureDate' => '2026-12-15', 'travelers' => 2,
        ])->assertRedirect();
        $bookingId = DB::table('TravelBooking')->value('id');
        $this->acceptQuoteForTest($bookingId);
        $response = $this->post('/travel/bookings/'.$bookingId.'/confirm');
        $invoiceId = DB::table('TravelBooking')->value('financeInvoiceId');
        $response->assertRedirect('/modules/travel/bookings');
        DB::table('CustomerInvoiceLine')->insert([
            'id' => 'zero-pax-invoice-line', 'invoiceId' => $invoiceId, 'description' => 'Child without bed',
            'quantity' => 0, 'unitPrice' => 1000, 'discount' => 0, 'taxAmount' => 0, 'subtotal' => 0,
            'total' => 0, 'lineNo' => 2,
        ]);

        $this->get('/travel/invoices/'.$invoiceId)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Travel/Invoice')->where('invoice.number', 'INV-'.now('Asia/Kuala_Lumpur')->format('Ymd').'-01')
                ->where('bookingInfo.packageCode', 'PKG')->where('bookingInfo.travelers', 2)
                ->where('customer.name', 'Amina')->has('lines', 1)
                ->where('lines.0.description', fn ($description) => ! str_contains($description, 'Child without bed')));
        $this->get('/travel/invoices')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Travel/Invoices')->where('invoices.total', 1)->where('invoices.data.0.id', $invoiceId));
        $this->get('/travel/invoices?search=NO-MATCH')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('invoices.total', 0));
        $pdf = $this->get('/travel/invoices/'.$invoiceId.'/pdf?download=1')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertStringContainsString('attachment;', $pdf->headers->get('content-disposition'));
        $this->assertDatabaseCount('CustomerInvoice', 1);
    }

    public function test_travel_invoice_access_respects_company_and_sales_assignment(): void
    {
        $this->seedData();
        $owner = User::query()->findOrFail('owner');
        $this->actingAs($owner)->post('/travel/bookings', [
            'customerName' => 'Amina', 'customerPhone' => '+60123456789', 'packageId' => self::PACKAGE_ID,
            'departureDate' => '2026-12-15', 'travelers' => 2,
        ])->assertRedirect();
        $bookingId = DB::table('TravelBooking')->value('id');
        $this->acceptQuoteForTest($bookingId);
        $this->post('/travel/bookings/'.$bookingId.'/confirm')->assertRedirect();
        $invoiceId = DB::table('TravelBooking')->value('financeInvoiceId');

        DB::table('TravelBooking')->where('id', $bookingId)->update(['accountBookId' => 'other']);
        $this->get('/travel/invoices/'.$invoiceId)->assertNotFound();
        $this->get('/travel/invoices/'.$invoiceId.'/pdf')->assertNotFound();
        DB::table('TravelBooking')->where('id', $bookingId)->update(['accountBookId' => 'company', 'salesUserId' => 'another-user']);
        DB::table('User')->where('id', 'owner')->update(['role' => 'CLERK']);
        $owner->refresh();
        $this->actingAs($owner)->get('/travel/invoices/'.$invoiceId)->assertNotFound();
        $this->get('/travel/invoices/'.$invoiceId.'/pdf')->assertNotFound();
        $this->get('/travel/invoices')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('invoices.total', 0));
        DB::table('TravelBooking')->where('id', $bookingId)->update(['salesUserId' => 'owner']);
        $this->get('/travel/invoices/'.$invoiceId)->assertOk();
        DB::table('User')->where('id', 'owner')->update(['role' => 'VIEWER']);
        $this->actingAs($owner->refresh())->get('/travel/invoices')->assertForbidden();
    }

    private function acceptQuoteForTest(string $bookingId): void
    {
        $revisionId = DB::table('TravelQuoteRevision')->where('bookingId', $bookingId)->orderByDesc('version')->value('id');
        $this->assertNotNull($revisionId);
        DB::table('TravelQuoteRevision')->where('id', $revisionId)->update([
            'status' => 'ACCEPTED', 'respondedAt' => now(), 'respondent' => 'Amina',
        ]);
    }

    private function assignCustomTravelRole(): User
    {
        (require database_path('migrations/2026_10_22_181137_create_roles_and_permissions_tables.php'))->up();
        (require database_path('migrations/2026_10_22_181139_add_role_id_to_user_table.php'))->up();
        $role = Role::factory()->create(['name' => 'TRAVEL_SALES']);
        foreach (['travel.bookings.manage', 'travel.payments.manage', 'travel.payments.view'] as $permission) {
            $role->permissions()->attach(Permission::factory()->create(['name' => $permission]));
        }
        DB::table('User')->where('id', 'owner')->update(['role' => 'CLERK', 'role_id' => $role->id]);

        return User::query()->findOrFail('owner');
    }

    private function signaturePng(): string
    {
        $width = 720;
        $height = 180;
        $rows = '';
        for ($y = 0; $y < $height; $y++) {
            $row = "\0";
            for ($x = 0; $x < $width; $x++) {
                $signatureStroke = $x > 35 && $x < 680 && abs($y - (115 - (int) (($x % 210) / 6))) < 3;
                $row .= $signatureStroke ? "\x16\x3a\x4a\xff" : "\xff\xff\xff\x00";
            }
            $rows .= $row;
        }
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0))
            .$chunk('IDAT', gzcompress($rows))
            .$chunk('IEND', '');
    }

    private function seedData(): void
    {
        Schema::create('AccountBook', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('code');
            $table->string('baseCurrency');
            $table->boolean('active');
        });
        Schema::create('User', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('email');
            $table->string('passwordHash');
            $table->string('role');
            $table->string('accountBookId');
            $table->boolean('active');
        });
        Schema::create('AtlasCompanyMembership', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('userId');
            $table->string('role');
            $table->boolean('active');
        });
        Schema::create('AtlasFinanceDocumentNumber', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('documentType');
            $table->string('branchKey');
        });
        Schema::create('TravelCompanyProfile', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('name')->nullable();
            $table->text('logoData')->nullable();
            $table->string('logoMimeType')->nullable();
        });
        Schema::create('TravelPackage', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->text('created_by_id')->nullable();
            $table->string('accountBookId');
            $table->string('code');
            $table->string('name');
            $table->string('destination')->nullable();
            $table->text('specialRequirements')->nullable();
            $table->string('currency')->default('MYR');
            $table->integer('durationDays')->default(7);
            $table->integer('durationNights')->default(6);
            $table->string('region')->nullable();
            $table->integer('defaultMinPax')->nullable();
            $table->integer('defaultMaxPax')->nullable();
            $table->decimal('listPrice');
            $table->decimal('childWithBedListPrice')->nullable();
            $table->decimal('childWithoutBedListPrice')->nullable();
            $table->decimal('infantListPrice')->nullable();
            $table->decimal('singleListPrice')->nullable();
            $table->decimal('promoPrice')->nullable();
            $table->string('commissionType');
            $table->decimal('commissionValue');
            $table->string('commissionUnit');
            $table->boolean('active');
        });
        Schema::create('TravelCustomer', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('TravelBooking', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->text('created_by_id')->nullable();
            $table->date('created_at')->nullable();
            $table->string('reference');
            $table->string('customerId')->nullable();
            $table->string('packageId')->nullable();
            $table->string('departureId')->nullable();
            $table->date('requestedDepartureDate')->nullable();
            $table->string('enquiryId')->nullable();
            $table->string('salesUserId')->nullable();
            $table->string('status');
            $table->integer('travelers')->nullable();
            $table->integer('adults')->default(1);
            $table->integer('children')->default(0);
            $table->integer('childrenWithBed')->default(0);
            $table->integer('childrenWithoutBed')->default(0);
            $table->integer('infants')->default(0);
            $table->integer('single')->default(0);
            $table->decimal('adultUnitPrice')->nullable();
            $table->decimal('childWithBedUnitPrice')->nullable();
            $table->decimal('childWithoutBedUnitPrice')->nullable();
            $table->decimal('infantUnitPrice')->nullable();
            $table->decimal('singleUnitPrice')->nullable();
            $table->decimal('listUnitPrice')->nullable();
            $table->decimal('discountPerTraveler')->nullable();
            $table->text('extraItems')->nullable();
            $table->decimal('total')->nullable();
            $table->string('commissionType')->nullable();
            $table->decimal('commissionValue')->nullable();
            $table->string('commissionUnit')->nullable();
            $table->decimal('commissionAmount')->nullable();
            $table->string('commissionStatus')->nullable();
            $table->string('financeInvoiceId')->nullable();
            $table->string('financeInvoiceNumber')->nullable();
            $table->text('financeSyncError')->nullable();
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('TravelDeparture', function (Blueprint $table): void {
            $table->text('created_by_id')->nullable();
            $table->date('created_at')->nullable();
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('packageId');
            $table->date('departureDate');
            $table->date('returnDate')->nullable();
            $table->integer('minimumPax')->nullable();
            $table->integer('maximumPax')->nullable();
            $table->string('status');
            $table->text('instructions')->nullable();
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('TravelEnquiry', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('reference')->nullable();
            $table->string('customerName')->nullable();
            $table->dateTime('createdAt')->nullable();
            $table->string('assignedToUserId');
            $table->string('status');
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('TravelBookingPayment', function (Blueprint $table): void {
            $table->text('created_by_id')->nullable();
            $table->date('created_at')->nullable();
            $table->string('id');
            $table->string('bookingId');
            $table->string('financePaymentId');
            $table->string('paymentNumber');
            $table->decimal('amount');
            $table->date('date');
            $table->string('method');
            $table->string('reference')->nullable();
            $table->string('proofStorageKey');
            $table->string('proofFileName');
            $table->string('proofMimeType');
            $table->integer('proofSizeBytes');
            $table->dateTime('createdAt');
        });
        Schema::create('TravelPassenger', function (Blueprint $table): void {
            $table->string('id');
            $table->string('bookingId');
        });
        Schema::create('TravelQuoteRevision', function (Blueprint $table): void {
            $table->string('id');
            $table->string('bookingId');
            $table->integer('version');
            $table->string('tokenHash');
            $table->text('snapshot');
            $table->string('status');
            $table->dateTime('expiresAt');
            $table->dateTime('respondedAt')->nullable();
            $table->string('respondent')->nullable();
            $table->string('createdById');
            $table->dateTime('createdAt');
        });
        (require database_path('migrations/2026_11_05_000001_create_atlas_booking_edit_requests_table.php'))->up();
        Schema::create('TravelReminder', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('key')->unique();
            $table->string('kind');
            $table->string('title');
            $table->text('detail')->nullable();
            $table->string('targetType');
            $table->string('targetId');
            $table->string('assigneeId')->nullable();
            $table->dateTime('dueAt');
            $table->string('status')->default('OPEN');
            $table->dateTime('closedAt')->nullable();
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('TravelPackageInvoiceComponent', function (Blueprint $table): void {
            $table->string('id');
            $table->string('accountBookId');
            $table->string('packageId');
            $table->string('type');
            $table->string('description');
            $table->decimal('unitListPrice');
            $table->integer('sortOrder');
        });
        Schema::create('Customer', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('code');
            $table->string('externalReference')->nullable();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('country');
            $table->string('currency');
            $table->decimal('creditLimit');
            $table->decimal('outstanding');
            $table->boolean('active');
            $table->dateTime('createdAt');
            $table->dateTime('updatedAt');
        });
        Schema::create('CustomerInvoice', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('customerId');
            $table->string('number');
            $table->string('externalReference');
            $table->date('date');
            $table->date('dueDate');
            $table->string('currency');
            $table->decimal('exchangeRate');
            $table->decimal('subtotal');
            $table->decimal('taxTotal');
            $table->decimal('total');
            $table->decimal('paid');
            $table->decimal('balance');
            $table->string('status');
            $table->text('notes');
            $table->string('einvoiceStatus');
            $table->dateTime('createdAt');
            $table->dateTime('updatedAt');
        });
        Schema::create('CustomerInvoiceLine', function (Blueprint $table): void {
            $table->string('id');
            $table->string('invoiceId');
            $table->string('description');
            $table->decimal('quantity');
            $table->decimal('unitPrice');
            $table->decimal('discount');
            $table->decimal('taxAmount');
            $table->decimal('subtotal');
            $table->decimal('total');
            $table->integer('lineNo');
        });
        Schema::create('CustomerPayment', function (Blueprint $table): void {
            $table->string('id');
            $table->string('accountBookId');
            $table->string('number');
            $table->string('externalReference');
            $table->string('customerId');
            $table->date('date');
            $table->decimal('amount');
            $table->string('method');
            $table->string('reference')->nullable();
            $table->text('notes')->nullable();
            $table->string('proofStorageKey');
            $table->string('proofFileName');
            $table->string('proofMimeType');
            $table->integer('proofSizeBytes');
            $table->string('status');
            $table->string('journalId')->nullable();
            $table->dateTime('createdAt');
            $table->dateTime('updatedAt');
        });
        Schema::create('CustomerPaymentApplication', function (Blueprint $table): void {
            $table->string('id');
            $table->string('paymentId');
            $table->string('invoiceId');
            $table->decimal('amount');
            $table->dateTime('createdAt');
        });
        Schema::create('TravelUnallocatedDeposit', function (Blueprint $table): void {
            $table->text('created_by_id')->nullable();
            $table->date('created_at')->nullable();
            $table->string('id');
            $table->string('accountBookId');
            $table->string('customerId');
            $table->string('bookingId')->nullable();
            $table->string('financePaymentId');
            $table->string('paymentNumber');
            $table->decimal('amount');
            $table->date('date');
            $table->string('method');
            $table->string('reference')->nullable();
            $table->text('notes')->nullable();
            $table->string('proofStorageKey');
            $table->string('proofFileName');
            $table->string('proofMimeType');
            $table->integer('proofSizeBytes');
            $table->dateTime('createdAt');
        });
        Schema::create('TravelDepositAllocation', function (Blueprint $table): void {
            $table->string('id');
            $table->string('depositId');
            $table->string('bookingId');
            $table->string('financePaymentApplicationId');
            $table->decimal('amount');
            $table->string('journalId');
            $table->string('createdById');
            $table->dateTime('createdAt');
        });
        Schema::create('FiscalYear', function (Blueprint $table): void {
            $table->string('id');
            $table->string('accountBookId');
            $table->date('startDate');
            $table->date('endDate');
            $table->boolean('closed');
        });
        Schema::create('Account', function (Blueprint $table): void {
            $table->string('id');
            $table->string('accountBookId');
            $table->string('code');
            $table->boolean('active')->default(true);
        });
        Schema::create('document_sequence', function (Blueprint $table): void {
            $table->string('id');
            $table->string('accountBookId');
            $table->string('prefix');
            $table->integer('nextValue');
            $table->dateTime('updatedAt');
        });
        Schema::create('JournalEntry', function (Blueprint $table): void {
            $table->string('id');
            $table->string('accountBookId');
            $table->string('number');
            $table->string('fiscalYearId');
            $table->date('date');
            $table->string('description');
            $table->string('reference');
            $table->string('status');
            $table->decimal('totalDebit');
            $table->decimal('totalCredit');
            $table->dateTime('createdAt');
            $table->dateTime('updatedAt');
        });
        Schema::create('JournalLine', function (Blueprint $table): void {
            $table->string('id');
            $table->string('journalId');
            $table->string('accountId');
            $table->decimal('debit');
            $table->decimal('credit');
            $table->string('description');
        });
        DB::table('AccountBook')->insert(['id' => 'company', 'name' => 'Atlas', 'code' => 'AT', 'baseCurrency' => 'MYR', 'active' => true]);
        DB::table('User')->insert(['id' => 'owner', 'name' => 'Owner', 'email' => 'owner@example.test', 'passwordHash' => 'hash', 'role' => 'OWNER', 'accountBookId' => 'company', 'active' => true]);
        DB::table('TravelPackage')->insert(['id' => self::PACKAGE_ID, 'created_by_id' => 'owner', 'accountBookId' => 'company', 'code' => 'PKG', 'name' => 'Korea', 'destination' => 'Seoul',
            'listPrice' => 1000, 'childWithBedListPrice' => 700, 'childWithoutBedListPrice' => 500,
            'infantListPrice' => 100, 'singleListPrice' => 1500, 'promoPrice' => 900, 'commissionType' => 'PERCENT', 'commissionValue' => 5,
            'commissionUnit' => 'PER_TRAVELER', 'active' => true]);
        DB::table('FiscalYear')->insert(['id' => 'fy', 'accountBookId' => 'company', 'startDate' => '2020-01-01', 'endDate' => '2040-12-31', 'closed' => false]);
        DB::table('Account')->insert([['id' => 'ar', 'accountBookId' => 'company', 'code' => '1200'],
            ['id' => 'sales', 'accountBookId' => 'company', 'code' => '4000'],
            ['id' => 'bank', 'accountBookId' => 'company', 'code' => '1100'],
            ['id' => 'deposit', 'accountBookId' => 'company', 'code' => '2200']]);
        DB::table('document_sequence')->insert([['id' => 'sequence-inv', 'accountBookId' => 'company', 'prefix' => 'INV', 'nextValue' => 0, 'updatedAt' => now()],
            ['id' => 'sequence-jv', 'accountBookId' => 'company', 'prefix' => 'JV', 'nextValue' => 0, 'updatedAt' => now()],
            ['id' => 'sequence-rcp', 'accountBookId' => 'company', 'prefix' => 'RCP', 'nextValue' => 0, 'updatedAt' => now()]]);
    }
}
