<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class WhatsAppBusinessSettingsController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $this->authorizeManage($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $integration = DB::table('WhatsAppBusinessIntegration')->where('accountBookId', $companyId)->first();
        $phoneNumbers = $integration ? $this->decodePhoneNumbers($integration->phoneNumbers) : [];
        $mappedIds = DB::table('WhatsAppNumberMapping')->where('accountBookId', $companyId)->whereNull('removedAt')->pluck('phoneNumberId')->all();
        $removedIds = DB::table('WhatsAppNumberMapping')->where('accountBookId', $companyId)->whereNotNull('removedAt')->pluck('phoneNumberId')->all();
        $phoneNumbers = array_map(function (array $phoneNumber) use ($mappedIds, $removedIds): array {
            // Older saved records used `status` for Meta's code_verification_status.
            // Keep that legacy value from being shown as the Cloud API connection state.
            if (! filled($phoneNumber['codeVerificationStatus'] ?? null)
                && in_array(strtoupper((string) ($phoneNumber['status'] ?? '')), ['VERIFIED', 'NOT_VERIFIED', 'EXPIRED'], true)) {
                $phoneNumber['codeVerificationStatus'] = $phoneNumber['status'];
                $phoneNumber['status'] = '';
            }

            return [
                ...$phoneNumber,
                'isAdded' => in_array($phoneNumber['id'] ?? '', $mappedIds, true),
                'isRemoved' => in_array($phoneNumber['id'] ?? '', $removedIds, true),
            ];
        }, $phoneNumbers);

        return Inertia::render('Settings/WhatsAppBusiness', [
            'integration' => $integration ? [
                'businessAccountId' => $integration->businessAccountId,
                'graphVersion' => $integration->graphVersion,
                'connected' => (bool) $integration->connected,
                'verifiedAt' => $integration->verifiedAt,
                'hasAccessToken' => true,
                'phoneNumbers' => $phoneNumbers,
            ] : null,
            'webhook' => [
                'callbackUrl' => url('/api/v1/whatsapp/webhook'),
                'configured' => filled(config('atlas.whatsapp.verify_token')) && filled(config('atlas.whatsapp.app_secret')),
            ],
            'senderLines' => DB::table('WhatsAppNumberMapping')->where('accountBookId', $companyId)
                ->whereNull('removedAt')
                ->orderBy('displayPhoneNumber')->get(['id', 'phoneNumberId', 'displayPhoneNumber', 'isActive']),
            'testMessages' => Schema::hasTable('WhatsAppTestMessageStatus')
                ? DB::table('WhatsAppTestMessageStatus')->where('accountBookId', $companyId)
                    ->orderByDesc('createdAt')->limit(5)->get([
                        'id', 'phoneNumberId', 'recipientPhone', 'templateName', 'templateLanguage',
                        'providerMessageId', 'status', 'providerErrorCode', 'providerError', 'createdAt',
                    ])
                : [],
            'defaultGraphVersion' => config('atlas.whatsapp.graph_version', 'v22.0'),
        ]);
    }

    public function connect(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $existing = DB::table('WhatsAppBusinessIntegration')->where('accountBookId', $companyId)->first();
        $data = $request->validate([
            'businessAccountId' => ['required', 'regex:/^\d{5,30}$/D'],
            'accessToken' => [$existing ? 'nullable' : 'required', 'string', 'min:20', 'max:10000'],
            'graphVersion' => ['required', 'regex:/^v\d+\.\d+$/D', 'max:8'],
        ]);
        $accessToken = trim((string) ($data['accessToken'] ?? ''));
        if ($accessToken === '' && $existing) {
            $accessToken = $this->decryptToken($existing->accessToken);
        }

        try {
            $response = Http::connectTimeout(5)->timeout(15)->withToken($accessToken)
                ->get("https://graph.facebook.com/{$data['graphVersion']}/{$data['businessAccountId']}/phone_numbers", [
                    'fields' => 'id,display_phone_number,verified_name,quality_rating,status,code_verification_status',
                    'limit' => 100,
                ]);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['connection' => 'Could not reach Meta. Check your internet connection and try again.']);
        }

        if (! $response->successful() || ! is_array($response->json('data'))) {
            $message = (string) $response->json('error.message', 'Meta could not verify these credentials. Check the business account ID and access token.');
            throw ValidationException::withMessages(['connection' => Str::limit($message, 240)]);
        }

        $phoneNumbers = collect($response->json('data'))
            ->filter(fn (mixed $row): bool => is_array($row) && preg_match('/^\d{5,30}$/D', (string) ($row['id'] ?? '')) === 1)
            ->map(fn (array $row): array => [
                'id' => (string) $row['id'],
                'displayPhoneNumber' => (string) ($row['display_phone_number'] ?? ''),
                'verifiedName' => (string) ($row['verified_name'] ?? ''),
                'qualityRating' => (string) ($row['quality_rating'] ?? ''),
                'status' => (string) ($row['status'] ?? ''),
                'codeVerificationStatus' => (string) ($row['code_verification_status'] ?? ''),
            ])->values()->all();
        $now = now();
        $values = [
            'businessAccountId' => $data['businessAccountId'],
            'accessToken' => Crypt::encryptString($accessToken),
            'graphVersion' => $data['graphVersion'],
            'phoneNumbers' => json_encode($phoneNumbers, JSON_THROW_ON_ERROR),
            'connected' => true,
            'verifiedAt' => $now,
            'updatedAt' => $now,
        ];

        if ($existing) {
            DB::table('WhatsAppBusinessIntegration')->where('accountBookId', $companyId)->update($values);
        } else {
            DB::table('WhatsAppBusinessIntegration')->insert([
                'id' => (string) Str::uuid(), 'accountBookId' => $companyId, ...$values, 'createdAt' => $now,
            ]);
        }

        return back()->with('success', count($phoneNumbers)
            ? 'WhatsApp Business connected. Meta returned '.count($phoneNumbers).' phone number(s).'
            : 'WhatsApp Business credentials verified. No phone numbers were returned for this business account.');
    }

    public function templates(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $integration = DB::table('WhatsAppBusinessIntegration')
            ->where('accountBookId', $companyId)
            ->where('connected', true)
            ->first();

        abort_unless($integration, 422, 'Connect and verify WhatsApp Business before loading templates.');

        try {
            $response = Http::connectTimeout(5)->timeout(15)->withToken($this->decryptToken($integration->accessToken))
                ->get("https://graph.facebook.com/{$integration->graphVersion}/{$integration->businessAccountId}/message_templates", [
                    'fields' => 'name,language,status,category',
                    'limit' => 100,
                ]);
        } catch (ConnectionException) {
            return response()->json(['message' => 'Could not reach Meta. Check your internet connection and try again.'], 503);
        }

        if (! $response->successful() || ! is_array($response->json('data'))) {
            $message = (string) $response->json('error.message', 'Meta could not load message templates. Check the WhatsApp Business Management permission on the saved token.');

            return response()->json(['message' => Str::limit($message, 240)], 422);
        }

        $templates = collect($response->json('data'))
            ->filter(fn (mixed $row): bool => is_array($row)
                && in_array(strtoupper((string) ($row['status'] ?? '')), ['APPROVED', 'ACTIVE'], true)
                && filled($row['name'] ?? null)
                && filled($row['language'] ?? null))
            ->map(fn (array $row): array => [
                'name' => (string) $row['name'],
                'language' => (string) $row['language'],
                'category' => (string) ($row['category'] ?? ''),
            ])->values();

        return response()->json(['templates' => $templates]);
    }

    public function testMessage(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate([
            'phoneNumberId' => ['required', 'regex:/^\d{5,30}$/D'],
            'recipientPhone' => ['required', 'regex:/^\+?[1-9]\d{7,14}$/D'],
            'templateName' => ['required', 'regex:/^[a-z0-9_]{2,512}$/D'],
            'templateLanguage' => ['required', 'regex:/^[a-z]{2,3}(?:_[A-Z]{2,4})?$/D'],
        ]);
        $integration = DB::table('WhatsAppBusinessIntegration')->where('accountBookId', $companyId)->where('connected', true)->first();
        abort_unless($integration, 422, 'Connect and verify WhatsApp Business before sending a test.');
        abort_unless(collect($this->decodePhoneNumbers($integration->phoneNumbers))->contains('id', $data['phoneNumberId']), 422,
            'Select a phone number returned by Meta for this business account.');
        $recipient = preg_replace('/\D+/', '', $data['recipientPhone']);

        try {
            $response = Http::connectTimeout(5)->timeout(15)->withToken($this->decryptToken($integration->accessToken))
                ->post("https://graph.facebook.com/{$integration->graphVersion}/{$data['phoneNumberId']}/messages", [
                    'messaging_product' => 'whatsapp',
                    'to' => $recipient,
                    'type' => 'template',
                    'template' => ['name' => $data['templateName'], 'language' => ['code' => $data['templateLanguage']]],
                ]);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['testMessage' => 'Could not reach Meta. The test message was not confirmed; check the recipient before retrying.']);
        }

        $providerMessageId = $response->json('messages.0.id');
        if (! $response->successful() || ! is_string($providerMessageId) || $providerMessageId === '') {
            if ((int) $response->json('error.code') === 131058) {
                throw ValidationException::withMessages(['testMessage' => 'Meta only allows the hello_world sample template from its public test numbers. Select a Meta public test number, or use the exact name and language of a template approved for your business phone number.']);
            }

            if ((int) $response->json('error.code') === 132001) {
                throw ValidationException::withMessages(['testMessage' => "Meta could not find an approved '{$data['templateName']}' template in language '{$data['templateLanguage']}'. Load the approved templates and choose the exact language code returned by Meta; the display name 'English' is not necessarily the code en_US."]);
            }

            $message = (string) $response->json('error.message', 'Meta did not accept the test message. Check the approved template and recipient.');
            throw ValidationException::withMessages(['testMessage' => Str::limit($message, 240)]);
        }

        DB::table('WhatsAppTestMessageStatus')->insert([
            'id' => (string) Str::uuid(),
            'accountBookId' => $companyId,
            'phoneNumberId' => $data['phoneNumberId'],
            'recipientPhone' => $recipient,
            'templateName' => $data['templateName'],
            'templateLanguage' => $data['templateLanguage'],
            'providerMessageId' => $providerMessageId,
            'status' => 'ACCEPTED',
            'createdAt' => now(),
            'updatedAt' => now(),
        ]);

        return back()->with('success', 'Meta accepted the test message for processing. Delivery is not confirmed yet; check the test message status below.');
    }

    public function addSenderLine(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate([
            'phoneNumberId' => ['required', 'regex:/^\d{5,30}$/D'],
            'assignedStaffId' => ['nullable', 'uuid'],
            'targetPackageName' => ['nullable', 'string', 'max:150'],
        ]);
        $integration = DB::table('WhatsAppBusinessIntegration')->where('accountBookId', $companyId)->where('connected', true)->first();
        abort_unless($integration, 422, 'Connect WhatsApp Business before adding a sender line.');
        $phoneNumber = collect($this->decodePhoneNumbers($integration->phoneNumbers))->firstWhere('id', $data['phoneNumberId']);
        abort_unless($phoneNumber, 422, 'Select a phone number returned by Meta for this business account.');
        $existingMapping = DB::table('WhatsAppNumberMapping')->where('phoneNumberId', $data['phoneNumberId'])->first();
        if ($existingMapping) {
            if ($existingMapping->accountBookId !== $companyId || $existingMapping->removedAt === null) {
                throw ValidationException::withMessages(['phoneNumberId' => 'This phone number is already assigned to a MyAtlas company.']);
            }

            DB::table('WhatsAppNumberMapping')->where('id', $existingMapping->id)->update([
                'isActive' => true, 'removedAt' => null, 'updatedAt' => now(),
            ]);

            return back()->with('success', 'Sender line restored to MyAtlas WhatsApp routing.');
        }
        if (isset($data['assignedStaffId']) && ! DB::table('User')->where('accountBookId', $companyId)
            ->where('id', $data['assignedStaffId'])->where('active', true)->where('role', '!=', 'VIEWER')->exists()) {
            throw ValidationException::withMessages(['assignedStaffId' => 'Choose an active staff member in this company.']);
        }
        $displayPhoneNumber = trim((string) $phoneNumber['displayPhoneNumber']);
        if ($displayPhoneNumber === '') {
            throw ValidationException::withMessages(['phoneNumberId' => 'Meta did not return a display number for this sender.']);
        }

        DB::table('WhatsAppNumberMapping')->insert([
            'id' => (string) Str::uuid(), 'accountBookId' => $companyId,
            'phoneNumberId' => $data['phoneNumberId'], 'displayPhoneNumber' => $displayPhoneNumber,
            'assignedStaffId' => $data['assignedStaffId'] ?? null,
            'targetPackageName' => trim((string) ($data['targetPackageName'] ?? '')) ?: null,
            'isActive' => true, 'createdAt' => now(), 'updatedAt' => now(),
        ]);

        return back()->with('success', 'Sender line added to MyAtlas WhatsApp routing.');
    }

    public function removeSenderLine(Request $request, string $id): RedirectResponse
    {
        $this->authorizeManage($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $mapping = DB::table('WhatsAppNumberMapping')->where('accountBookId', $companyId)
            ->where('id', $id)->whereNull('removedAt')->first();
        abort_unless($mapping, 404);

        DB::table('WhatsAppNumberMapping')->where('accountBookId', $companyId)->where('id', $id)
            ->update(['isActive' => false, 'removedAt' => now(), 'updatedAt' => now()]);

        return back()->with('success', 'WhatsApp number removed from MyAtlas. Existing conversation history was kept.');
    }

    /** @return list<array{id: string, displayPhoneNumber: string, verifiedName: string, qualityRating: string, status: string}> */
    private function decodePhoneNumbers(mixed $value): array
    {
        $phoneNumbers = is_string($value) ? json_decode($value, true) : $value;

        return is_array($phoneNumbers) ? array_values(array_filter($phoneNumbers, 'is_array')) : [];
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true), 403);
    }

    private function decryptToken(string $encryptedToken): string
    {
        try {
            return Crypt::decryptString($encryptedToken);
        } catch (DecryptException) {
            throw ValidationException::withMessages([
                'connection' => 'The saved access token could not be opened. Enter the token again and save the connection.',
            ]);
        }
    }
}
