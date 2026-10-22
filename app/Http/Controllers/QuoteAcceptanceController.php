<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Barryvdh\DomPDF\Facade\Pdf;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class QuoteAcceptanceController extends Controller
{
    public function acceptedPdf(Request $request, string $id): Response
    {
        $role = $request->attributes->get('atlas.role');
        abort_unless(in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true), 403);
        $companyId = $request->attributes->get('atlas.company')->id;
        $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $id)
            ->when($role === 'CLERK', fn ($query) => $query->where('salesUserId', $request->user()->id))
            ->first(['id', 'reference']);
        abort_unless($booking, 404);

        $quote = DB::table('TravelQuoteRevision')->where('bookingId', $booking->id)
            ->where('status', 'ACCEPTED')->orderByDesc('version')->first();
        abort_unless($quote, 404);
        $snapshot = json_decode($quote->snapshot, true, flags: JSON_THROW_ON_ERROR);
        $snapshot['acknowledgement']['confirmedAt'] ??= $quote->respondedAt;

        $pdf = Pdf::loadView('travel.quote-pdf', [
            'quote' => $quote,
            'snapshot' => $snapshot,
            'extras' => is_array($snapshot['extras'] ?? null) ? $snapshot['extras'] : [],
        ])->setPaper('a4');
        $filename = 'Accepted-Quotation-'.preg_replace('/[^A-Za-z0-9_-]/', '-', $booking->reference).'.pdf';

        return $request->boolean('download') ? $pdf->download($filename) : $pdf->stream($filename);
    }

    public function createLink(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate([
            'customerEmail' => ['nullable', 'email', 'max:255'],
            'customerPhone' => ['nullable', 'string', 'max:40'],
            'channels' => ['sometimes', 'array', 'max:2'],
            'channels.*' => ['string', Rule::in(['email', 'whatsapp'])],
        ]);
        $contact = [];
        if (array_key_exists('customerEmail', $data)) {
            $data['customerEmail'] = trim((string) ($data['customerEmail'] ?? '')) ?: null;
            $contact['customerEmail'] = $data['customerEmail'];
        }
        if (array_key_exists('customerPhone', $data)) {
            $data['customerPhone'] = trim((string) ($data['customerPhone'] ?? '')) ?: null;
            $contact['customerPhone'] = $data['customerPhone'];
        }
        $channels = array_values(array_unique($data['channels'] ?? []));
        if (in_array('email', $channels, true) && empty($data['customerEmail'])) {
            throw ValidationException::withMessages(['customerEmail' => 'Add an email address to send this quotation by email.']);
        }
        if (in_array('whatsapp', $channels, true) && empty($data['customerPhone'])) {
            throw ValidationException::withMessages(['customerPhone' => 'Add a WhatsApp number to send this quotation by WhatsApp.']);
        }

        $url = $this->issue($request, $id, $contact !== [] ? $contact : null);
        $quote = $this->quoteForUrl($url);
        $snapshot = json_decode($quote->snapshot, true);
        $customerName = (string) ($snapshot['customerName'] ?? 'Customer');
        $reference = (string) ($snapshot['reference'] ?? '');
        $companyName = (string) ($snapshot['company']['name'] ?? 'Travel company');
        $sent = [];
        $failed = [];
        $prepared = [];

        foreach ($channels as $channel) {
            if ($channel === 'whatsapp') {
                // WhatsApp click-to-chat requires a staff member to press Send in WhatsApp.
                $prepared[] = $channel;
                continue;
            }

            try {
                $this->sendEmailQuote($data['customerEmail'], $customerName, $reference, $companyName, $url);
                $sent[] = $channel;
            } catch (Throwable $exception) {
                report($exception);
                $failed[] = 'Email could not be sent. Check the company mail settings and recipient address.';
            }
        }

        if ($sent !== []) {
            $this->markSent($url, $sent);
        }

        $message = $sent !== []
            ? 'Quotation sent to the customer.'
            : ($prepared !== [] ? 'Quotation link is ready to send through WhatsApp.' : 'Quotation link is ready to copy.');

        return back()->with('quoteUrl', $url)->with('quoteDelivery', ['sent' => $sent, 'failed' => $failed, 'prepared' => $prepared])
            ->with('success', $message);
    }

    /** @param array{customerEmail?: ?string, customerPhone?: ?string}|null $contact */
    public function issue(Request $request, string $id, ?array $contact = null): string
    {
        abort_if($request->attributes->get('atlas.role') === 'VIEWER', 403);
        $companyId = $request->attributes->get('atlas.company')->id;
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        DB::transaction(function () use ($request, $companyId, $id, $token, $contact): void {
            $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $id)
                ->when($request->attributes->get('atlas.role') === 'CLERK', fn ($query) => $query->where('salesUserId', $request->user()->id))
                ->lockForUpdate()->first();
            abort_unless($booking, 404);
            if ($booking->status !== 'QUOTED') {
                throw ValidationException::withMessages(['booking' => 'Only an open quotation can be sent for acceptance.']);
            }
            $latestQuote = DB::table('TravelQuoteRevision')->where('bookingId', $id)->orderByDesc('version')->first(['status']);
            if ($latestQuote?->status === 'ACCEPTED') {
                throw ValidationException::withMessages(['booking' => 'The customer has already accepted this quotation. Confirm the booking instead.']);
            }
            $customer = DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('id', $booking->customerId)->first();
            $package = DB::table('TravelPackage')->where('accountBookId', $companyId)->where('id', $booking->packageId)->first();
            $departure = $booking->departureId ? DB::table('TravelDeparture')->where('accountBookId', $companyId)->where('id', $booking->departureId)->first() : null;
            $company = $this->companyDetails($companyId, $request->attributes->get('atlas.company')->name);
            abort_unless($customer && $package, 404);
            if ($contact !== null) {
                $contactUpdate = ['updatedAt' => now()];
                if (array_key_exists('customerEmail', $contact)) {
                    $customer->email = $contact['customerEmail'];
                    $contactUpdate['email'] = $customer->email;
                }
                if (array_key_exists('customerPhone', $contact)) {
                    $customer->phone = $contact['customerPhone'];
                    $contactUpdate['phone'] = $customer->phone;
                }
                DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('id', $customer->id)->update($contactUpdate);
            }
            $latest = DB::table('TravelQuoteRevision')->where('bookingId', $id)->max('version') ?? 0;
            DB::table('TravelQuoteRevision')->where('bookingId', $id)->whereIn('status', ['SENT', 'LINK_READY'])->update(['status' => 'SUPERSEDED']);
            DB::table('TravelQuoteRevision')->insert([
                'id' => (string) Str::uuid(), 'bookingId' => $id, 'version' => $latest + 1,
                'tokenHash' => hash('sha256', $token), 'status' => 'LINK_READY',
                'snapshot' => json_encode([
                    'reference' => $booking->reference, 'customerName' => $customer->name,
                    'customerEmail' => $customer->email, 'customerPhone' => $customer->phone,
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

        return rtrim((string) config('atlas.public_url'), '/').route('quotes.public', ['token' => $token], false);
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
                'active' => in_array($quote->status, ['SENT', 'LINK_READY'], true)
                    && now()->lessThan($quote->expiresAt) && $booking?->status === 'QUOTED',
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
        $updated = DB::table('TravelQuoteRevision')->where('id', $quote->id)->whereIn('status', ['SENT', 'LINK_READY'])
            ->where('expiresAt', '>', now())
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('TravelBooking')
                ->whereColumn('TravelBooking.id', 'TravelQuoteRevision.bookingId')->where('TravelBooking.status', 'QUOTED'))
            ->update($updates);
        if ($updated !== 1) {
            throw ValidationException::withMessages(['decision' => 'This quotation has expired or has already been answered.']);
        }

        return redirect()->route('quotes.public', ['token' => $token]);
    }

    /** @param list<string> $channels */
    public function markSent(string $url, array $channels): void
    {
        $quote = $this->quoteForUrl($url);
        $snapshot = json_decode($quote->snapshot, true);
        $snapshot['delivery'] = ['channels' => array_values(array_unique($channels)), 'sentAt' => now()->toIso8601String()];
        DB::table('TravelQuoteRevision')->where('id', $quote->id)->where('status', 'LINK_READY')->update([
            'status' => 'SENT', 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        ]);
    }

    public function markWhatsAppClickToChatSent(Request $request, string $id): RedirectResponse
    {
        abort_if($request->attributes->get('atlas.role') === 'VIEWER', 403);
        $data = $request->validate([
            'quoteToken' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{40,100}$/D'],
        ]);
        $companyId = $request->attributes->get('atlas.company')->id;

        DB::transaction(function () use ($request, $companyId, $id, $data): void {
            $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $id)
                ->when($request->attributes->get('atlas.role') === 'CLERK', fn ($query) => $query->where('salesUserId', $request->user()->id))
                ->lockForUpdate()->first(['id', 'status']);
            abort_unless($booking, 404);
            if ($booking->status !== 'QUOTED') {
                throw ValidationException::withMessages(['booking' => 'Only an open quotation can be marked as sent.']);
            }

            $quote = DB::table('TravelQuoteRevision')->where('bookingId', $id)
                ->where('tokenHash', hash('sha256', $data['quoteToken']))->lockForUpdate()->first();
            if (! $quote || ! in_array($quote->status, ['LINK_READY', 'SENT'], true)) {
                throw ValidationException::withMessages(['booking' => 'Create or open the current quotation link before marking it as sent.']);
            }

            $snapshot = json_decode($quote->snapshot, true);
            $channels = $snapshot['delivery']['channels'] ?? [];
            $channels[] = 'whatsapp-click-to-chat';
            $snapshot['delivery'] = [
                'channels' => array_values(array_unique($channels)),
                'sentAt' => now()->toIso8601String(),
                'confirmedByUserId' => $request->user()->id,
            ];
            DB::table('TravelQuoteRevision')->where('id', $quote->id)->whereIn('status', ['LINK_READY', 'SENT'])->update([
                'status' => 'SENT', 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            ]);
        });

        return back()->with('success', 'Quotation marked as sent through WhatsApp.');
    }

    private function sendEmailQuote(string $email, string $customerName, string $reference, string $companyName, string $url): void
    {
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            throw new \RuntimeException('The company mail transport is not configured for delivery.');
        }

        Mail::raw("Dear {$customerName},\n\nYour quotation {$reference} from {$companyName} is ready. Review the quotation and respond securely here:\n{$url}\n\nRegards,\n{$companyName}", function ($message) use ($email, $companyName, $reference): void {
            $message->to($email)->subject("Travel quotation {$reference} from {$companyName}");
        });
    }

    private function quoteForUrl(string $url): object
    {
        $token = basename((string) parse_url($url, PHP_URL_PATH));
        abort_unless(preg_match('/^[A-Za-z0-9_-]{40,100}$/D', $token) === 1, 404);

        return DB::table('TravelQuoteRevision')->where('tokenHash', hash('sha256', $token))->firstOrFail();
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
