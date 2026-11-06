<?php

namespace App\Http\Controllers;

use App\Services\Travel\QuoteLinkIssuer;
use App\Support\RecordAccess;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class QuoteAcceptanceController extends Controller
{
    public function __construct(private QuoteLinkIssuer $quoteLinks) {}

    public function acceptedPdf(Request $request, string $id): Response
    {
        $role = $request->attributes->get('atlas.role');
        abort_unless(in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true), 403);
        $companyId = $request->attributes->get('atlas.company')->id;
        $booking = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('id', $id)
            ->when(RecordAccess::restricted($request), fn ($query) => $query->where('salesUserId', $request->user()->id))
            ->first(['id', 'reference']);
        abort_unless($booking, 404);

        $quote = DB::table('TravelQuoteRevision')->where('bookingId', $booking->id)
            ->where('status', 'ACCEPTED')->orderByDesc('version')->first();
        abort_unless($quote, 404);
        $snapshot = json_decode($quote->snapshot, true, flags: JSON_THROW_ON_ERROR);
        $snapshot['acknowledgement']['confirmedAt'] ??= $quote->respondedAt;

        $companyDirectory = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $companyId) ?: 'company';
        $referenceDirectory = preg_replace('/[^A-Za-z0-9_-]/', '-', (string) $booking->reference) ?: 'quotation';
        $archiveDirectory = storage_path('app/accepted-quotations/'.$companyDirectory.'/'.$referenceDirectory.'/version-'.(int) $quote->version);
        $tempDirectory = storage_path('app/dompdf-temp');
        File::ensureDirectoryExists($archiveDirectory, 0700, true);
        File::ensureDirectoryExists($tempDirectory, 0700, true);
        $snapshot['company']['logo'] = $this->storePdfImage(
            $snapshot['company']['logo'] ?? null,
            $archiveDirectory,
            'company-logo',
            ['image/png', 'image/jpeg', 'image/webp'],
        );
        $snapshot['acknowledgement']['signature'] = $this->storePdfImage(
            $snapshot['acknowledgement']['signature'] ?? null,
            $archiveDirectory,
            'customer-signature',
            ['image/png'],
        );
        // Dompdf's PDF canvas captures the temp directory when it is created.
        // setOptions recreates that canvas with a writable directory before
        // transparent PNGs are processed.
        $pdf = Pdf::setOptions(['temp_dir' => $tempDirectory], true)->loadView('travel.quote-pdf', [
            'quote' => $quote,
            'snapshot' => $snapshot,
            'extras' => is_array($snapshot['extras'] ?? null) ? $snapshot['extras'] : [],
        ])->setPaper('a4');
        $filename = 'Accepted-Quotation-'.preg_replace('/[^A-Za-z0-9_-]/', '-', $booking->reference).'.pdf';

        $content = $pdf->output();
        $pdfPath = $archiveDirectory.'/'.$filename;
        File::put($pdfPath, $content);
        @chmod($pdfPath, 0600);

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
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
        $companyId = $request->attributes->get('atlas.company')->id;
        $result = $this->quoteLinks->issue($companyId, RecordAccess::workflowRole($request), $request->user()->id, $id, $contact);

        return $result['url'];
    }

    public function show(string $token): InertiaResponse
    {
        $quote = $this->find($token);
        $booking = DB::table('TravelBooking')->where('id', $quote->bookingId)->first(['status', 'accountBookId']);
        $snapshot = json_decode($quote->snapshot, true);
        if (is_array($snapshot['passengerTypes'] ?? null)) {
            $snapshot['passengerTypes'] = array_values(array_filter(
                $snapshot['passengerTypes'],
                fn (array $passenger): bool => (int) ($passenger['count'] ?? 0) > 0,
            ));
        }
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
        DB::transaction(function () use ($quote, $updates, $data): void {
            $updated = DB::table('TravelQuoteRevision')->where('id', $quote->id)->whereIn('status', ['SENT', 'LINK_READY'])
                ->where('expiresAt', '>', now())
                ->whereExists(fn ($query) => $query->selectRaw('1')->from('TravelBooking')
                    ->whereColumn('TravelBooking.id', 'TravelQuoteRevision.bookingId')->where('TravelBooking.status', 'QUOTED'))
                ->update($updates);
            if ($updated !== 1) {
                throw ValidationException::withMessages(['decision' => 'This quotation has expired or has already been answered.']);
            }

            $booking = DB::table('TravelBooking')->where('id', $quote->bookingId)
                ->first(['id', 'accountBookId', 'reference', 'salesUserId']);
            if (! $booking) {
                return;
            }
            $now = now();
            $decision = $data['decision'] === 'ACCEPTED' ? 'accepted' : 'declined';
            DB::table('TravelReminder')->upsert([[
                'id' => (string) Str::uuid(), 'accountBookId' => $booking->accountBookId,
                'key' => 'QUOTE_RESPONSE:'.$quote->id, 'kind' => 'QUOTE_RESPONSE',
                'title' => "Customer {$decision} quote {$booking->reference}",
                'detail' => 'Quotation version '.$quote->version.' · '.$decision.' by '.trim($data['respondent']),
                'targetType' => 'BOOKING', 'targetId' => $booking->id, 'assigneeId' => $booking->salesUserId,
                'dueAt' => $now, 'status' => 'OPEN', 'closedAt' => null,
                'createdAt' => $now, 'updatedAt' => $now,
            ]], ['key'], ['kind', 'title', 'detail', 'targetType', 'targetId', 'assigneeId', 'dueAt', 'status', 'closedAt', 'updatedAt']);
        });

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
                ->when(RecordAccess::restricted($request), fn ($query) => $query->where('salesUserId', $request->user()->id))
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

    /**
     * Persist validated inline images beside the accepted quotation PDF and
     * return local paths so Dompdf can embed the exact archived assets.
     *
     * @param  list<string>  $allowedMimeTypes
     */
    private function storePdfImage(?string $dataUri, string $directory, string $prefix, array $allowedMimeTypes): ?string
    {
        if (! is_string($dataUri)
            || preg_match('/^data:(image\/(?:png|jpeg|webp));base64,([A-Za-z0-9+\/=]+)$/D', $dataUri, $matches) !== 1
            || ! in_array($matches[1], $allowedMimeTypes, true)) {
            return null;
        }

        $bytes = base64_decode($matches[2], true);
        $image = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
        if (! is_array($image) || ! in_array($image['mime'] ?? null, $allowedMimeTypes, true)) {
            return null;
        }

        $extension = match ($image['mime']) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => null,
        };
        if ($extension === null) {
            return null;
        }

        $path = $directory.'/'.$prefix.'-'.substr(hash('sha256', $bytes), 0, 16).'.'.$extension;
        if (! is_file($path) && file_put_contents($path, $bytes, LOCK_EX) === false) {
            return null;
        }
        @chmod($path, 0600);

        // The validated file sits inside the project's private storage tree.
        return $path;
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
