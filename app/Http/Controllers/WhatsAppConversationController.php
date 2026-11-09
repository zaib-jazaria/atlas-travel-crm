<?php

namespace App\Http\Controllers;

use App\Services\Auth\AgencyAccess;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Throwable;

class WhatsAppConversationController extends Controller
{
    public function index(Request $request, ?string $id = null): InertiaResponse
    {
        $this->authorizeRead($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        [$accessToken] = $this->apiCredentials($companyId);
        $canManage = in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true);
        $conversations = DB::table('TravelConversation as conversation')
            ->join('WhatsAppNumberMapping as mapping', function ($join): void {
                $join->on('mapping.id', '=', 'conversation.mappingId')->on('mapping.accountBookId', '=', 'conversation.accountBookId');
            })
            ->leftJoin('User as staff', 'staff.id', '=', 'conversation.assignedToUserId')
            ->where('conversation.accountBookId', $companyId)->where('mapping.accountBookId', $companyId)
            ->when(! $canManage, fn ($query) => $query->where(fn ($scope) => $scope->where('conversation.assignedToUserId', $request->user()->id)
                ->orWhereNull('conversation.assignedToUserId')))
            ->orderBy('conversation.status')->orderByDesc('conversation.lastInboundAt')->limit(200)
            ->get(['conversation.id', 'conversation.customerPhone', 'conversation.customerName', 'conversation.status',
                'conversation.assignedToUserId', 'conversation.enquiryId', 'conversation.lastInboundAt',
                'conversation.lastOutboundAt', 'conversation.firstStaffResponseAt', 'conversation.optedOutAt',
                'mapping.displayPhoneNumber', 'mapping.targetPackageName', 'staff.name as assignedStaffName']);
        $selected = $id ? $this->conversation($request, $id) : null;
        if ($selected) {
            $selected->senderLineActive = DB::table('WhatsAppNumberMapping')->where('accountBookId', $companyId)
                ->where('id', $selected->mappingId)->where('isActive', true)->whereNull('removedAt')->exists();
        }
        $messages = $selected ? DB::table('TravelCommunicationLog')->where('accountBookId', $companyId)
            ->where('conversationId', $id)->orderBy('createdAt')->limit(500)
            ->get(['id', 'senderType', 'body', 'status', 'createdAt']) : [];
        $team = $canManage ? app(AgencyAccess::class)->staff($companyId)->where('active', true)
            ->orderBy('name')->get(['id', 'name']) : [];
        $quotes = $selected?->enquiryId ? DB::table('TravelBooking')->where('accountBookId', $companyId)
            ->where('enquiryId', $selected->enquiryId)->where('status', 'QUOTED')
            ->orderByDesc('createdAt')->get(['id', 'reference', 'total']) : [];

        return Inertia::render('Travel/WhatsAppInbox', [
            'conversations' => $conversations, 'selected' => $selected, 'messages' => $messages,
            'team' => $team, 'quotes' => $quotes, 'canManage' => $canManage,
            'configured' => $accessToken !== '',
        ]);
    }

    public function send(Request $request, string $id): RedirectResponse
    {
        $this->authorizeRead($request);
        $data = $request->validate(['body' => ['required', 'string', 'min:1', 'max:4000']]);
        $conversation = $this->conversation($request, $id);
        if ($request->attributes->get('atlas.role') === 'CLERK' && $conversation->assignedToUserId !== $request->user()->id) {
            abort(403);
        }
        if ($conversation->status !== 'OPEN' || $conversation->optedOutAt) {
            throw ValidationException::withMessages(['body' => 'This conversation is closed or the customer opted out.']);
        }
        if (! $conversation->lastInboundAt || Carbon::parse($conversation->lastInboundAt)->lessThan(now()->subHours(24))) {
            throw ValidationException::withMessages(['body' => 'The 24-hour customer service window is closed. Use an approved WhatsApp template.']);
        }
        $mapping = DB::table('WhatsAppNumberMapping')->where('accountBookId', $conversation->accountBookId)
            ->where('id', $conversation->mappingId)->where('isActive', true)->whereNull('removedAt')->first();
        [$token, $version] = $this->apiCredentials($conversation->accountBookId);
        if (! $mapping || $token === '' || preg_match('/^v\d+\.\d+$/D', $version) !== 1) {
            throw ValidationException::withMessages(['body' => 'WhatsApp Cloud API is not configured for this sender line.']);
        }
        $logId = (string) Str::uuid();
        $now = now();
        DB::table('TravelCommunicationLog')->insert(['id' => $logId, 'accountBookId' => $conversation->accountBookId,
            'conversationId' => $id, 'enquiryId' => $conversation->enquiryId, 'senderType' => 'STAFF',
            'messageType' => 'text', 'body' => trim($data['body']), 'status' => 'QUEUED',
            'createdByUserId' => $request->user()->id, 'createdAt' => $now]);
        try {
            $response = Http::withToken($token)->timeout(12)->post("https://graph.facebook.com/{$version}/{$mapping->phoneNumberId}/messages", [
                'messaging_product' => 'whatsapp', 'recipient_type' => 'individual',
                'to' => $conversation->customerPhone, 'type' => 'text',
                'text' => ['preview_url' => false, 'body' => trim($data['body'])],
            ]);
            $providerId = $response->json('messages.0.id');
            if (! $response->successful() || ! is_string($providerId) || $providerId === '') {
                throw new \RuntimeException('Meta did not confirm acceptance.');
            }
            DB::transaction(function () use ($logId, $providerId, $conversation, $id): void {
                $sentAt = now();
                DB::table('TravelCommunicationLog')->where('id', $logId)->update(['providerMessageId' => $providerId,
                    'status' => 'SENT', 'sentAt' => $sentAt]);
                DB::table('TravelConversation')->where('id', $id)->where('accountBookId', $conversation->accountBookId)
                    ->update(['lastOutboundAt' => $sentAt, 'firstStaffResponseAt' => $conversation->firstStaffResponseAt ?? $sentAt,
                        'updatedAt' => $sentAt]);
                if ($conversation->enquiryId) {
                    DB::table('TravelEnquiry')->where('accountBookId', $conversation->accountBookId)
                        ->where('id', $conversation->enquiryId)->where('status', 'NEW')
                        ->update(['status' => 'CONTACTED', 'updatedAt' => $sentAt]);
                }
            });
        } catch (Throwable $exception) {
            DB::table('TravelCommunicationLog')->where('id', $logId)->where('status', 'QUEUED')->update(['status' => 'FAILED']);
            report($exception);
            throw ValidationException::withMessages(['body' => 'WhatsApp send outcome is uncertain. Check the conversation before retrying.']);
        }

        return back()->with('success', 'WhatsApp message accepted by Meta.');
    }

    public function sendQuote(Request $request, string $id, QuoteAcceptanceController $quoteLinks): RedirectResponse
    {
        $this->authorizeRead($request);
        $data = $request->validate(['bookingId' => ['required', 'uuid']]);
        $conversation = $this->conversation($request, $id);
        abort_if($request->attributes->get('atlas.role') === 'CLERK' && $conversation->assignedToUserId !== $request->user()->id, 403);
        $this->assertSendable($conversation);
        $booking = DB::table('TravelBooking as booking')
            ->join('TravelCustomer as customer', function ($join): void {
                $join->on('customer.id', '=', 'booking.customerId')->on('customer.accountBookId', '=', 'booking.accountBookId');
            })
            ->where('booking.accountBookId', $conversation->accountBookId)
            ->where('customer.accountBookId', $conversation->accountBookId)
            ->where('booking.enquiryId', $conversation->enquiryId)
            ->where('booking.id', $data['bookingId'])->where('booking.status', 'QUOTED')
            ->first(['booking.id', 'booking.reference', 'customer.phone']);
        abort_unless($booking && $this->phoneDigits($booking->phone) === $this->phoneDigits($conversation->customerPhone), 422);
        $url = $quoteLinks->issue($request, $booking->id);
        $request->merge(['body' => "Your Atlas quotation {$booking->reference} is ready. Review and respond here: {$url}"]);
        $this->send($request, $id);
        $quoteLinks->markSent($url, ['whatsapp']);

        return back()->with('success', 'Quotation link sent through WhatsApp.')->with('quoteUrl', $url);
    }

    private function phoneDigits(?string $phone): string
    {
        return ltrim(preg_replace('/\D+/', '', $phone ?? '') ?? '', '0');
    }

    private function assertSendable(object $conversation): void
    {
        if ($conversation->status !== 'OPEN' || $conversation->optedOutAt
            || ! $conversation->lastInboundAt
            || Carbon::parse($conversation->lastInboundAt)->lessThan(now()->subHours(24))) {
            throw ValidationException::withMessages(['bookingId' => 'This conversation cannot receive a free-form quote link. A new customer message or approved template is required.']);
        }
        $mapping = DB::table('WhatsAppNumberMapping')->where('accountBookId', $conversation->accountBookId)
            ->where('id', $conversation->mappingId)->where('isActive', true)->whereNull('removedAt')->exists();
        [$token] = $this->apiCredentials($conversation->accountBookId);
        if (! $mapping || $token === '') {
            throw ValidationException::withMessages(['bookingId' => 'WhatsApp Cloud API is not configured for this sender line.']);
        }
    }

    public function assign(Request $request, string $id): RedirectResponse
    {
        $this->authorizeRead($request);
        $data = $request->validate(['assignedToUserId' => ['required', 'uuid']]);
        $conversation = $this->conversation($request, $id);
        $canManage = in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true);
        abort_if(! $canManage && $data['assignedToUserId'] !== $request->user()->id, 403);
        $valid = app(AgencyAccess::class)->staff($conversation->accountBookId)
            ->where('id', $data['assignedToUserId'])->where('active', true)->exists();
        abort_unless($valid, 422);
        DB::transaction(function () use ($conversation, $id, $data): void {
            DB::table('TravelConversation')->where('id', $id)->update(['assignedToUserId' => $data['assignedToUserId'], 'updatedAt' => now()]);
            if ($conversation->enquiryId) {
                DB::table('TravelEnquiry')->where('id', $conversation->enquiryId)->where('accountBookId', $conversation->accountBookId)
                    ->update(['assignedToUserId' => $data['assignedToUserId'], 'updatedAt' => now()]);
            }
        });

        return back()->with('success', 'Conversation assigned.');
    }

    public function status(Request $request, string $id): RedirectResponse
    {
        $this->authorizeRead($request);
        $data = $request->validate(['status' => ['required', Rule::in(['OPEN', 'CLOSED'])]]);
        $conversation = $this->conversation($request, $id);
        if (! in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true)
            && $conversation->assignedToUserId !== $request->user()->id) {
            abort(403);
        }
        DB::table('TravelConversation')->where('id', $id)->where('accountBookId', $conversation->accountBookId)
            ->update(['status' => $data['status'], 'updatedAt' => now()]);

        return back()->with('success', 'Conversation updated.');
    }

    private function conversation(Request $request, string $id): object
    {
        $canManage = in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true);

        return DB::table('TravelConversation')->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->where('id', $id)
            ->when(! $canManage, fn ($query) => $query->where(fn ($scope) => $scope->where('assignedToUserId', $request->user()->id)
                ->orWhereNull('assignedToUserId')))
            ->firstOrFail();
    }

    private function authorizeRead(Request $request): void
    {
        abort_if($request->attributes->get('atlas.role') === 'VIEWER', 403);
    }

    /** @return array{string, string} */
    private function apiCredentials(string $companyId): array
    {
        $integration = DB::table('WhatsAppBusinessIntegration')->where('accountBookId', $companyId)
            ->where('connected', true)->first(['accessToken', 'graphVersion']);
        if ($integration) {
            try {
                return [Crypt::decryptString($integration->accessToken), $integration->graphVersion];
            } catch (DecryptException) {
                report(new \RuntimeException('The stored WhatsApp Business token could not be decrypted.'));

                return ['', $integration->graphVersion];
            }
        }

        return [(string) config('atlas.whatsapp.access_token', ''), (string) config('atlas.whatsapp.graph_version', 'v22.0')];
    }
}
