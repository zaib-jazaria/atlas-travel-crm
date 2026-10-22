<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class QuoteAcceptanceController extends Controller
{
    public function createLink(Request $request, string $id): RedirectResponse
    {
        return back()->with('quoteUrl', $this->issue($request, $id));
    }

    public function issue(Request $request, string $id): string
    {
        abort_if($request->attributes->get('atlas.role') === 'VIEWER', 403);
        $companyId = $request->attributes->get('atlas.company')->id;
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        DB::transaction(function () use ($request, $companyId, $id, $token): void {
            $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $id)
                ->when($request->attributes->get('atlas.role') === 'CLERK', fn ($query) => $query->where('salesUserId', $request->user()->id))
                ->lockForUpdate()->first();
            abort_unless($booking, 404);
            if ($booking->status !== 'QUOTED') {
                throw ValidationException::withMessages(['booking' => 'Only an open quotation can be sent for acceptance.']);
            }
            $customer = DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('id', $booking->customerId)->first();
            $package = DB::table('TravelPackage')->where('accountBookId', $companyId)->where('id', $booking->packageId)->first();
            $departure = $booking->departureId ? DB::table('TravelDeparture')->where('accountBookId', $companyId)->where('id', $booking->departureId)->first() : null;
            $company = $this->companyDetails($companyId, $request->attributes->get('atlas.company')->name);
            abort_unless($customer && $package, 404);
            $latest = DB::table('TravelQuoteRevision')->where('bookingId', $id)->max('version') ?? 0;
            DB::table('TravelQuoteRevision')->where('bookingId', $id)->where('status', 'SENT')->update(['status' => 'SUPERSEDED']);
            DB::table('TravelQuoteRevision')->insert([
                'id' => (string) Str::uuid(), 'bookingId' => $id, 'version' => $latest + 1,
                'tokenHash' => hash('sha256', $token), 'status' => 'SENT',
                'snapshot' => json_encode([
                    'reference' => $booking->reference, 'customerName' => $customer->name,
                    'packageName' => $package->name, 'destination' => $package->destination,
                    'departureDate' => $departure?->departureDate ?? $booking->requestedDepartureDate,
                    'travelers' => $booking->travelers,
                    'unitPrice' => round((float) $booking->listUnitPrice - (float) $booking->discountPerTraveler, 2),
                    'extras' => is_string($booking->extraItems) ? json_decode($booking->extraItems, true) : $booking->extraItems,
                    'total' => (float) $booking->total, 'currency' => 'MYR',
                    'specialRequirements' => $package->specialRequirements,
                    'issuedAt' => now()->toIso8601String(),
                    'company' => $company,
                ], JSON_THROW_ON_ERROR),
                'expiresAt' => now()->addDays(7), 'createdById' => $request->user()->id, 'createdAt' => now(),
            ]);
        });

        return route('quotes.public', ['token' => $token]);
    }

    public function show(string $token): InertiaResponse
    {
        $quote = $this->find($token);
        $booking = DB::table('TravelBooking')->where('id', $quote->bookingId)->first(['status', 'accountBookId']);
        $snapshot = json_decode($quote->snapshot, true);
        $snapshot['issuedAt'] ??= $quote->createdAt;
        if (empty($snapshot['company']) && $booking) {
            $snapshot['company'] = $this->companyDetails($booking->accountBookId);
        }

        return Inertia::render('Travel/PublicQuote', [
            'quote' => [
                'version' => $quote->version, 'snapshot' => $snapshot,
                'status' => $quote->status, 'expiresAt' => $quote->expiresAt,
                'respondedAt' => $quote->respondedAt,
                'respondent' => $quote->respondent,
                'active' => $quote->status === 'SENT' && now()->lessThan($quote->expiresAt) && $booking?->status === 'QUOTED',
            ],
            'token' => $token,
        ]);
    }

    public function respond(Request $request, string $token): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['ACCEPTED', 'DECLINED'])],
            'respondent' => ['required', 'string', 'min:2', 'max:160'],
            'signature' => ['required_if:decision,ACCEPTED', 'nullable', 'string', 'max:500000', 'regex:/^data:image\/png;base64,[A-Za-z0-9+\/=]+$/']]);
        $signature = $data['signature'] ?? null;
        if ($data['decision'] === 'ACCEPTED') {
            $signatureBytes = base64_decode(substr((string) $signature, strlen('data:image/png;base64,')), true);
            $signatureImage = is_string($signatureBytes) ? @getimagesizefromstring($signatureBytes) : false;
            if (! is_array($signatureImage) || $signatureImage[2] !== IMAGETYPE_PNG
                || $signatureImage[0] !== 720 || $signatureImage[1] !== 180) {
                throw ValidationException::withMessages(['signature' => 'Please provide a valid signature.']);
            }
        }
        $quote = $this->find($token);
        $respondedAt = now();
        $updates = ['status' => $data['decision'], 'respondedAt' => $respondedAt, 'respondent' => trim($data['respondent'])];
        if ($data['decision'] === 'ACCEPTED') {
            $snapshot = json_decode($quote->snapshot, true);
            $snapshot['acknowledgement'] = [
                'name' => trim($data['respondent']),
                'signature' => $signature,
                'confirmedAt' => $respondedAt->toIso8601String(),
            ];
            $updates['snapshot'] = json_encode($snapshot, JSON_THROW_ON_ERROR);
        }
        $updated = DB::table('TravelQuoteRevision')->where('id', $quote->id)->where('status', 'SENT')
            ->where('expiresAt', '>', now())
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('TravelBooking')
                ->whereColumn('TravelBooking.id', 'TravelQuoteRevision.bookingId')->where('TravelBooking.status', 'QUOTED'))
            ->update($updates);
        if ($updated !== 1) {
            throw ValidationException::withMessages(['decision' => 'This quotation has expired or has already been answered.']);
        }

        return redirect()->route('quotes.public', ['token' => $token]);
    }

    private function find(string $token): object
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{40,100}$/D', $token) === 1, 404);

        return DB::table('TravelQuoteRevision')->where('tokenHash', hash('sha256', $token))->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function companyDetails(string $companyId, ?string $fallbackName = null): array
    {
        $company = DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first();
        $logo = $company?->logoData && in_array($company->logoMimeType, ['image/png', 'image/jpeg', 'image/webp'], true)
            ? 'data:'.$company->logoMimeType.';base64,'.$company->logoData
            : null;
        $address = array_values(array_unique(array_filter(array_map(
            fn (?string $line): string => trim((string) $line, " \t\n\r\0\x0B,"),
            [
                $company?->legalAddress1 ?: $company?->mailingAddress1,
                $company?->legalAddress2 ?: $company?->mailingAddress2,
                $company?->legalPostCode ?: $company?->mailingPostCode,
                $company?->legalCity ?: $company?->mailingCity,
                $company?->legalState ?: $company?->mailingState,
                $company?->legalCountry ?: $company?->mailingCountry,
            ],
        )), SORT_FLAG_CASE | SORT_STRING));

        return [
            'name' => $company?->name ?? $fallbackName ?? DB::table('AccountBook')->where('id', $companyId)->value('name') ?? 'Travel company',
            'registrationNumber' => $company?->registrationNumber,
            'tourismRegistrationNo' => $company?->tourismRegistrationNo,
            'tin' => $company?->tin,
            'sstRegistrationNo' => $company?->sstRegistrationNo,
            'phone' => $company?->phonePrimary,
            'email' => $company?->email,
            'website' => $company?->website,
            'address' => $address,
            'logo' => $logo,
        ];
    }
}
