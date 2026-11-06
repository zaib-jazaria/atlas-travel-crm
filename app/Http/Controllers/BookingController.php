<?php

namespace App\Http\Controllers;

use App\Services\Travel\BookingQuotationService;
use App\Services\Travel\QuoteLinkIssuer;
use App\Support\RecordAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class BookingController extends Controller
{
    public function __construct(private BookingQuotationService $quotations, private QuoteLinkIssuer $quoteLinks) {}

    public function create(Request $request): InertiaResponse
    {
        $this->authorizeWrite($request);

        return $this->form($request);
    }

    public function edit(Request $request, string $id): InertiaResponse
    {
        $this->authorizeWrite($request);
        $booking = $this->booking($request, $id);
        $companyId = $request->attributes->get('atlas.company')->id;
        $latestQuoteStatus = DB::table('TravelQuoteRevision')->where('bookingId', $id)->orderByDesc('version')->value('status');
        if ($latestQuoteStatus === 'ACCEPTED') {
            abort_unless(DB::table('AtlasBookingEditRequest')->where('accountBookId', $companyId)
                ->where('bookingId', $id)->where('requestedById', $request->user()->id)
                ->where('status', 'APPROVED')->exists(), 403);
        }

        return $this->form($request, $booking);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeWrite($request);
        $data = $this->validated($request, requireCustomerPhone: true);
        $companyId = $request->attributes->get('atlas.company')->id;
        $userId = $request->user()->id;
        $role = RecordAccess::workflowRole($request);
        $bookingId = $this->quotations->create($companyId, $userId, $role, $data);
        $quoteLink = $this->quoteLinks->issue($companyId, $role, $userId, $bookingId);

        return $this->backToList()->with('success', 'Quotation saved. Acceptance link is ready to share.')
            ->with('openBookingId', $bookingId)->with('quoteUrl', $quoteLink['url']);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->authorizeWrite($request);
        $data = $this->validated($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $userId = $request->user()->id;
        $role = RecordAccess::workflowRole($request);
        $this->quotations->update($companyId, $userId, $role, $id, $data);
        $quoteLink = $this->quoteLinks->issue($companyId, $role, $userId, $id);

        return $this->backToList()->with('success', 'Quotation updated. A new acceptance link is ready to share.')
            ->with('openBookingId', $id)->with('quoteUrl', $quoteLink['url']);
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $this->authorizeWrite($request);
        $this->quotations->delete($request->attributes->get('atlas.company')->id, $request->user()->id,
            RecordAccess::workflowRole($request), $id);

        return $this->backToList()->with('success', 'Quotation removed.');
    }

    private function form(Request $request, ?object $booking = null): InertiaResponse
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $customer = $booking ? DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('id', $booking->customerId)
            ->first(['name', 'email', 'phone']) : null;
        $enquiry = ! $booking && $request->query('enquiryId') ? DB::table('TravelEnquiry')
            ->where('accountBookId', $companyId)->where('id', $request->query('enquiryId'))
            ->when(RecordAccess::restricted($request), fn ($query) => $query->where('assignedToUserId', $request->user()->id))
            ->first(['id', 'customerName', 'email', 'phone', 'requestedDestination']) : null;

        return Inertia::render('Travel/BookingForm', [
            'canRetryInvoice' => in_array(RecordAccess::workflowRole($request), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true),
            'booking' => $booking ? [...(array) $booking, 'extraItems' => is_string($booking->extraItems) ? json_decode($booking->extraItems, true) : $booking->extraItems] : null,
            'customer' => $customer ?? ($enquiry ? (object) ['name' => $enquiry->customerName, 'email' => $enquiry->email, 'phone' => $enquiry->phone] : null),
            'initialEnquiryId' => $enquiry?->id,
            'initialPackageSearch' => $enquiry?->requestedDestination ?? '',
            'packages' => RecordAccess::table($request, 'TravelPackage')->where('accountBookId', $companyId)->where('active', true)
                ->orderBy('name')->get(['id', 'code', 'name', 'destination', 'region', 'durationDays', 'durationNights', 'listPrice',
                    'childWithBedListPrice', 'childWithoutBedListPrice', 'infantListPrice', 'singleListPrice', 'promoPrice', 'defaultMinPax', 'specialRequirements']),
            'departures' => RecordAccess::table($request, 'TravelDeparture')->where('accountBookId', $companyId)
                ->whereNotIn('status', ['CANCELLED', 'COMPLETED', 'FULL'])->orderBy('departureDate')
                ->get(['id', 'packageId', 'departureDate', 'maximumPax']),
            'enquiries' => DB::table('TravelEnquiry')->where('accountBookId', $companyId)
                ->when(RecordAccess::restricted($request), fn ($query) => $query->where('assignedToUserId', $request->user()->id))
                ->whereNotIn('status', ['LOST', 'WON'])->orderByDesc('createdAt')->limit(100)
                ->get(['id', 'reference', 'customerName']),
        ]);
    }

    private function booking(Request $request, string $id, bool $lock = false): object
    {
        $query = DB::table('TravelBooking')->where('accountBookId', $request->attributes->get('atlas.company')->id)->where('id', $id);
        if (RecordAccess::restricted($request)) {
            $query->where('salesUserId', $request->user()->id);
        }
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->select('TravelBooking.*')->selectSub(
            DB::table('User')->select('name')->whereColumn('User.id', 'TravelBooking.created_by_id'),
            'createdBy',
        )->firstOrFail();
    }

    private function validated(Request $request, bool $requireCustomerPhone = false): array
    {
        return $this->quotations->validate($request->all(), $requireCustomerPhone);
    }

    private function authorizeWrite(Request $request): void
    {
        abort_if($request->attributes->get('atlas.role') === 'VIEWER', 403);
    }

    private function backToList(): RedirectResponse
    {
        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'bookings']);
    }
}
