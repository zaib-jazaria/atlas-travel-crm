<?php

namespace App\Http\Controllers;

use App\Services\Auth\AgencyAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $expected = config('atlas.whatsapp.verify_token');
        abort_unless(is_string($expected) && $expected !== '', 503);
        $supplied = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));
        $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));
        $mode = $request->query('hub_mode', $request->query('hub.mode'));
        abort_unless($mode === 'subscribe' && $challenge !== null
            && hash_equals($expected, $supplied), 403);

        return response((string) $challenge, 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request): JsonResponse
    {
        $secret = config('atlas.whatsapp.app_secret');
        abort_unless(is_string($secret) && $secret !== '', 503);
        $raw = $request->getContent();
        $signature = $request->header('X-Hub-Signature-256', '');
        abort_unless($raw !== '' && strlen($raw) <= 1_000_000
            && preg_match('/^sha256=[a-f0-9]{64}$/iD', $signature) === 1
            && hash_equals('sha256='.hash_hmac('sha256', $raw, $secret), strtolower($signature)), 401);
        $payload = json_decode($raw, true);
        if (! is_array($payload) || ($payload['object'] ?? null) !== 'whatsapp_business_account'
            || ! is_array($payload['entry'] ?? null)) {
            return response()->json(['received' => true, 'processed' => 0]);
        }
        $processed = 0;
        foreach (array_slice($payload['entry'] ?? [], 0, 20) as $entry) {
            if (! is_array($entry) || ! is_array($entry['changes'] ?? null)) {
                continue;
            }
            foreach (array_slice($entry['changes'], 0, 20) as $change) {
                $value = is_array($change) ? ($change['value'] ?? null) : null;
                if (! is_array($value)) {
                    continue;
                }
                $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
                $mapping = DB::table('WhatsAppNumberMapping')->where('phoneNumberId', $phoneNumberId)
                    ->where('isActive', true)->whereNull('removedAt')->first();
                if (! $mapping || ! DB::table('AccountBook')->where('id', $mapping->accountBookId)->where('active', true)->exists()) {
                    continue;
                }
                $this->applyStatuses($mapping, is_array($value['statuses'] ?? null) ? $value['statuses'] : []);
                $contacts = collect(is_array($value['contacts'] ?? null) ? $value['contacts'] : [])
                    ->filter(fn ($contact) => is_array($contact))
                    ->mapWithKeys(fn ($contact) => [(string) ($contact['wa_id'] ?? '') => trim((string) ($contact['profile']['name'] ?? ''))]);
                foreach (array_slice(is_array($value['messages'] ?? null) ? $value['messages'] : [], 0, 100) as $message) {
                    if (is_array($message) && $this->saveMessage($mapping, $message, $contacts->get((string) ($message['from'] ?? '')))) {
                        $processed++;
                    }
                }
            }
        }

        return response()->json(['received' => true, 'processed' => $processed]);
    }

    private function saveMessage(object $mapping, array $message, ?string $contactName): bool
    {
        $phone = substr(preg_replace('/\D/', '', (string) ($message['from'] ?? '')), 0, 20);
        $providerId = substr((string) ($message['id'] ?? ''), 0, 200);
        if (strlen($phone) < 7 || $providerId === '') {
            return false;
        }
        $type = substr(strtolower((string) ($message['type'] ?? 'unknown')), 0, 40);
        $body = substr($this->body($message, $type), 0, 4000);
        $timestamp = filter_var($message['timestamp'] ?? null, FILTER_VALIDATE_INT);
        abort_if($timestamp && ($timestamp < 946684800 || $timestamp > time() + 600), 422);
        $receivedAt = $timestamp ? Carbon::createFromTimestampUTC($timestamp) : now();
        abort_if($receivedAt->greaterThan(now()->addMinutes(10)), 422);

        return DB::transaction(function () use ($mapping, $phone, $providerId, $type, $body, $receivedAt, $contactName): bool {
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["wa:{$mapping->id}:{$phone}"]);
            }
            if (DB::table('TravelCommunicationLog')->where('providerMessageId', $providerId)->exists()) {
                return false;
            }
            $conversation = DB::table('TravelConversation')->where('accountBookId', $mapping->accountBookId)->where('mappingId', $mapping->id)->where('customerPhone', $phone)->first();
            $staffId = $conversation?->assignedToUserId ?? $mapping->assignedStaffId;
            $validStaff = $staffId ? app(AgencyAccess::class)->staff($mapping->accountBookId)
                ->where('id', $staffId)->where('active', true)->exists() : false;
            if (! $validStaff) {
                $staffId = app(AgencyAccess::class)->staff($mapping->accountBookId)
                    ->where('active', true)
                    ->orderBy('createdAt')->value('id');
            }
            abort_unless($staffId, 503);
            $enquiry = $conversation?->enquiryId ? DB::table('TravelEnquiry')->where('accountBookId', $mapping->accountBookId)
                ->where('id', $conversation->enquiryId)->first() : null;
            $newLead = ! $conversation || $conversation->status === 'CLOSED' || ! $enquiry || in_array($enquiry->status, ['WON', 'LOST'], true);
            $now = now();
            $contactName = Str::limit(trim($contactName ?? ''), 160, '');
            if ($newLead) {
                $enquiryId = (string) Str::uuid();
                DB::table('TravelEnquiry')->insert(['id' => $enquiryId, 'accountBookId' => $mapping->accountBookId,
                    'reference' => 'WA-'.$now->year.'-'.strtoupper(Str::random(8)),
                    'customerName' => $contactName ?: 'WhatsApp '.substr($phone, -4),
                    'phone' => '+'.$phone, 'source' => 'WhatsApp',
                    'requestedDestination' => $mapping->targetPackageName, 'travelers' => 1,
                    'notes' => $body, 'status' => 'NEW', 'assignedToUserId' => $staffId,
                    'created_at' => $now->toDateString(), 'createdAt' => $now, 'updatedAt' => $now]);
            } else {
                $enquiryId = $enquiry->id;
                if ($contactName !== '') {
                    DB::table('TravelEnquiry')->where('id', $enquiryId)->where('accountBookId', $mapping->accountBookId)
                        ->update(['customerName' => $contactName, 'updatedAt' => $now]);
                }
            }
            $optedOut = preg_match('/^(stop|unsubscribe|stop all|quit)$/iD', trim($body)) === 1;
            $optedBackIn = preg_match('/^start$/iD', trim($body)) === 1;
            $values = ['customerName' => $contactName ?: $conversation?->customerName,
                'enquiryId' => $enquiryId, 'assignedToUserId' => $staffId, 'status' => 'OPEN',
                'lastInboundAt' => $receivedAt, 'updatedAt' => $now];
            if ($newLead) {
                $values['firstInboundAt'] = $receivedAt;
                $values['firstStaffResponseAt'] = null;
            }
            if ($optedOut || $optedBackIn) {
                $values['optedOutAt'] = $optedOut ? $receivedAt : null;
            }
            if ($conversation) {
                $conversationId = $conversation->id;
                DB::table('TravelConversation')->where('id', $conversationId)->where('accountBookId', $mapping->accountBookId)->update($values);
            } else {
                $conversationId = (string) Str::uuid();
                DB::table('TravelConversation')->insert(['id' => $conversationId, 'accountBookId' => $mapping->accountBookId,
                    'mappingId' => $mapping->id, 'customerPhone' => $phone, ...$values, 'createdAt' => $now]);
            }
            DB::table('TravelCommunicationLog')->insert(['id' => (string) Str::uuid(),
                'accountBookId' => $mapping->accountBookId, 'conversationId' => $conversationId,
                'enquiryId' => $enquiryId, 'senderType' => 'CUSTOMER', 'providerMessageId' => $providerId,
                'messageType' => $type, 'body' => $body, 'status' => 'RECEIVED', 'createdAt' => $receivedAt]);

            return true;
        }, 3);
    }

    private function applyStatuses(object $mapping, array $statuses): void
    {
        $ranks = ['ACCEPTED' => 0, 'RECEIVED' => 0, 'QUEUED' => 1, 'SENT' => 2, 'DELIVERED' => 3, 'READ' => 4, 'FAILED' => 5];
        foreach ($statuses as $status) {
            $next = strtoupper((string) ($status['status'] ?? ''));
            if (! isset($ranks[$next]) || ! isset($status['id'])) {
                continue;
            }
            $log = DB::table('TravelCommunicationLog as log')->join('TravelConversation as conversation', function ($join): void {
                $join->on('conversation.id', '=', 'log.conversationId')->on('conversation.accountBookId', '=', 'log.accountBookId');
            })
                ->where('log.providerMessageId', $status['id'])->where('log.accountBookId', $mapping->accountBookId)
                ->where('conversation.mappingId', $mapping->id)->first(['log.id', 'log.status']);
            if ($log && ($next === 'FAILED' || $ranks[$next] > ($ranks[$log->status] ?? 0))) {
                DB::table('TravelCommunicationLog')->where('id', $log->id)->update(['status' => $next]);

                continue;
            }

            if (! Schema::hasTable('WhatsAppTestMessageStatus')) {
                continue;
            }

            $testMessage = DB::table('WhatsAppTestMessageStatus')
                ->where('accountBookId', $mapping->accountBookId)
                ->where('phoneNumberId', $mapping->phoneNumberId)
                ->where('providerMessageId', $status['id'])
                ->first(['id', 'status']);
            if (! $testMessage || ($testMessage->status === 'FAILED' && $next !== 'FAILED')) {
                continue;
            }

            $currentRank = $ranks[$testMessage->status] ?? 0;
            if ($next === 'FAILED' || $ranks[$next] > $currentRank) {
                $error = is_array($status['errors'][0] ?? null) ? $status['errors'][0] : [];
                $details = trim(implode(' ', array_filter([
                    (string) ($error['title'] ?? ''),
                    (string) ($error['message'] ?? ''),
                    (string) data_get($error, 'error_data.details', ''),
                ])));
                DB::table('WhatsAppTestMessageStatus')->where('id', $testMessage->id)->update([
                    'status' => $next,
                    'providerErrorCode' => isset($error['code']) ? (string) $error['code'] : null,
                    'providerError' => $details !== '' ? substr($details, 0, 2000) : null,
                    'updatedAt' => now(),
                ]);
            }
        }
    }

    private function body(array $message, string $type): string
    {
        return match ($type) {
            'text' => (string) ($message['text']['body'] ?? '[Empty text message]'),
            'button' => (string) ($message['button']['text'] ?? '[Button response]'),
            'interactive' => (string) ($message['interactive']['button_reply']['title'] ?? $message['interactive']['list_reply']['title'] ?? '[Interactive response]'),
            'image', 'video', 'document', 'audio', 'sticker' => "[{$type} received]".(isset($message[$type]['caption']) ? ' '.$message[$type]['caption'] : ''),
            'location' => '[Location shared]', 'contacts' => '[Contact card shared]',
            default => "[{$type} message received]",
        };
    }
}
