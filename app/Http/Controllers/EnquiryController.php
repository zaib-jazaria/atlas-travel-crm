<?php

namespace App\Http\Controllers;

use App\Support\RecordAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class EnquiryController extends Controller
{
    public function create(Request $request): InertiaResponse
    {
        $this->authorizeWrite($request);

        return Inertia::render('Travel/EnquiryForm', [
            'enquiry' => null,
            'team' => $this->team($request),
        ]);
    }

    public function edit(Request $request, string $id): InertiaResponse
    {
        $this->authorizeWrite($request);

        return Inertia::render('Travel/EnquiryForm', [
            'enquiry' => $this->findEnquiry($request, $id),
            'team' => $this->team($request),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeWrite($request);
        $data = $this->validatedData($request);
        $now = now();
        $companyId = $request->attributes->get('atlas.company')->id;
        $reference = 'EN-'.$now->year.'-'.strtoupper(Str::random(8));
        if ($data['followUpAt'] === null) {
            $data['followUpAt'] = $this->defaultFollowUpAt();
        }

        DB::table('TravelEnquiry')->insert([
            'id' => (string) Str::uuid(),
            'accountBookId' => $companyId,
            'reference' => $reference,
            ...$data,
            'created_by_id' => $request->user()->id,
            'created_at' => $now->toDateString(),
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);

        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'enquiries'])->with('success', "Enquiry {$reference} created.");
    }

    public function import(Request $request): RedirectResponse
    {
        $this->authorizeWrite($request);
        $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:500'],
            'rows.*' => ['required', 'array'],
        ]);
        if (! array_is_list($request->input('rows'))) {
            throw ValidationException::withMessages(['rows' => 'Provide enquiries as a list of rows.']);
        }
        $companyId = $request->attributes->get('atlas.company')->id;
        $now = now();
        $rows = [];
        $errors = [];
        $seenContacts = ['email' => [], 'phone' => []];

        foreach ($request->input('rows') as $index => $row) {
            try {
                Validator::make($row, ['assignedToEmail' => ['nullable', 'email', 'max:255']])->validate();
                unset($row['assignedToUserId']);
                $assignedEmail = trim((string) ($row['assignedToEmail'] ?? ''));
                if ($assignedEmail !== '' && ! RecordAccess::restricted($request)) {
                    $assigneeId = DB::table('User')->whereRaw('LOWER(email) = ?', [mb_strtolower($assignedEmail)])
                        ->where('active', true)->where(function ($query) use ($companyId): void {
                            $query->where('accountBookId', $companyId)
                                ->orWhereIn('id', DB::table('AtlasCompanyMembership')->where('accountBookId', $companyId)->where('active', true)->select('userId'));
                        })->value('id');
                    if ($assigneeId === null) {
                        throw ValidationException::withMessages(['assignedToEmail' => 'Choose an active team member in this company.']);
                    }
                    $row['assignedToUserId'] = $assigneeId;
                }
                unset($row['assignedToEmail']);
                $data = $this->validatedData($request, $row);
                if ($data['requestedDestination'] !== null && $data['requestedTravelDate'] !== null) {
                    $destination = preg_replace('/\s+/u', ' ', mb_strtolower($data['requestedDestination']));
                    $contacts = [
                        'email' => $data['email'],
                        'phone' => $data['phone'] === null ? null : preg_replace('/\D+/', '', $data['phone']),
                    ];
                    $contactKeys = [];
                    $duplicateMessages = [];
                    foreach ($contacts as $field => $contact) {
                        if ($contact === null || $contact === '') {
                            continue;
                        }
                        $key = hash('sha256', $destination."\0".$data['requestedTravelDate']."\0".$contact);
                        $contactKeys[$field] = $key;
                        if (isset($seenContacts[$field][$key])) {
                            $earlierRow = $seenContacts[$field][$key] + 1;
                            $duplicateMessages[$field] = "Duplicate enquiry: matches row {$earlierRow} by destination, preferred travel date, and {$field}.";
                        }
                    }
                    if ($duplicateMessages !== []) {
                        throw ValidationException::withMessages($duplicateMessages);
                    }
                    foreach ($contactKeys as $field => $key) {
                        $seenContacts[$field][$key] = $index;
                    }
                }
                $data['followUpAt'] ??= $this->defaultFollowUpAt();
                $rows[] = ['id' => (string) Str::uuid(), 'accountBookId' => $companyId,
                    'reference' => 'EN-'.$now->year.'-'.strtoupper(Str::random(8)), ...$data,
                    'created_by_id' => $request->user()->id,
                    'created_at' => $now->toDateString(),
                    'createdAt' => $now, 'updatedAt' => $now];
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $field => $messages) {
                    $errors["rows.{$index}.{$field}"] = array_map(fn (string $message): string => 'Row '.($index + 1).': '.$message, $messages);
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        DB::transaction(fn () => DB::table('TravelEnquiry')->insert($rows));

        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'enquiries'])
            ->with('success', count($rows).' enquiries imported.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->authorizeWrite($request);
        $this->findEnquiry($request, $id);
        $data = $this->validatedData($request);

        DB::table('TravelEnquiry')
            ->where('id', $id)
            ->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->update([...$data, 'updatedAt' => now()]);

        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'enquiries'])->with('success', 'Enquiry updated.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $this->authorizeWrite($request);
        $enquiry = $this->findEnquiry($request, $id);
        abort_if(RecordAccess::restricted($request) && $enquiry->status !== 'NEW', 403);

        if (DB::table('TravelBooking')->where('accountBookId', $enquiry->accountBookId)->where('enquiryId', $id)->exists()) {
            throw ValidationException::withMessages(['enquiry' => 'This enquiry has bookings and cannot be deleted. Mark it lost instead.']);
        }

        DB::table('TravelEnquiry')->where('id', $id)->where('accountBookId', $enquiry->accountBookId)->delete();

        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'enquiries'])->with('success', 'Enquiry deleted.');
    }

    private function authorizeWrite(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true), 403);
    }

    private function defaultFollowUpAt(): CarbonImmutable
    {
        $nextFollowUp = CarbonImmutable::now('Asia/Kuala_Lumpur')->setTime(9, 0);
        if ($nextFollowUp->isPast()) {
            $nextFollowUp = $nextFollowUp->addDay();
        }
        while ($nextFollowUp->isWeekend()) {
            $nextFollowUp = $nextFollowUp->addDay();
        }

        return $nextFollowUp->utc();
    }

    private function findEnquiry(Request $request, string $id): object
    {
        $query = DB::table('TravelEnquiry')->where('id', $id)->where('accountBookId', $request->attributes->get('atlas.company')->id);
        if (RecordAccess::restricted($request)) {
            $query->where('assignedToUserId', $request->user()->id);
        }

        return $query->select('TravelEnquiry.*')->selectSub(
            DB::table('User')->select('name')->whereColumn('User.id', 'TravelEnquiry.created_by_id'),
            'createdBy',
        )->firstOrFail();
    }

    private function validatedData(Request $request, ?array $input = null): array
    {
        $data = Validator::make($input ?? $request->all(), [
            'customerName' => ['required', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'source' => ['nullable', 'string', 'max:100'],
            'requestedDestination' => ['nullable', 'string', 'max:150'],
            'requestedTravelDate' => ['nullable', 'date_format:d/m/Y'],
            'travelers' => ['required', 'integer', 'min:1', 'max:200'],
            'notes' => ['nullable', 'string', 'max:10000'],
            'followUpAt' => ['nullable', 'date_format:d/m/Y,d/m/Y H:i'],
            'status' => ['required', Rule::in(['NEW', 'CONTACTED', 'QUOTED', 'WON', 'LOST'])],
            'assignedToUserId' => ['nullable', 'uuid'],
        ])->validate();

        $companyId = $request->attributes->get('atlas.company')->id;
        $assigneeId = RecordAccess::restricted($request) ? $request->user()->id : ($data['assignedToUserId'] ?? $request->user()->id);
        $assignee = DB::table('User')->where('id', $assigneeId)->where('active', true)
            ->where(function ($query) use ($companyId): void {
                $query->where('accountBookId', $companyId)
                    ->orWhereIn('id', DB::table('AtlasCompanyMembership')->where('accountBookId', $companyId)->where('active', true)->select('userId'));
            })->exists();
        if (! $assignee) {
            throw ValidationException::withMessages(['assignedToUserId' => 'Choose an active team member in this company.']);
        }
        if (trim($data['customerName']) === '') {
            throw ValidationException::withMessages(['customerName' => 'Enter a customer name.']);
        }

        unset($data['assignedToUserId']);

        return [
            ...$data,
            'customerName' => trim($data['customerName']),
            'email' => isset($data['email']) ? strtolower(trim($data['email'])) : null,
            'phone' => isset($data['phone']) ? trim($data['phone']) : null,
            'source' => isset($data['source']) ? trim($data['source']) : null,
            'requestedDestination' => isset($data['requestedDestination']) ? trim($data['requestedDestination']) : null,
            'notes' => isset($data['notes']) ? trim($data['notes']) : null,
            'requestedTravelDate' => isset($data['requestedTravelDate'])
                ? CarbonImmutable::createFromFormat('!d/m/Y', $data['requestedTravelDate'])->format('Y-m-d') : null,
            'followUpAt' => isset($data['followUpAt']) ? $this->parseFollowUpAt($data['followUpAt']) : null,
            'assignedToUserId' => $assigneeId,
        ];
    }

    private function parseFollowUpAt(string $value): CarbonImmutable
    {
        $hasTime = str_contains($value, ' ');
        $date = CarbonImmutable::createFromFormat($hasTime ? '!d/m/Y H:i' : '!d/m/Y', $value, 'Asia/Kuala_Lumpur');

        return ($hasTime ? $date : $date->setTime(9, 0))->utc();
    }

    private function team(Request $request): array
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $userIds = DB::table('AtlasCompanyMembership')->where('accountBookId', $companyId)->where('active', true)->select('userId');

        return DB::table('User')->where('active', true)
            ->when(RecordAccess::restricted($request), fn ($query) => $query->where('id', $request->user()->id))
            ->where(function ($query) use ($companyId, $userIds): void {
                $query->where('accountBookId', $companyId)->orWhereIn('id', $userIds);
            })
            ->orderBy('name')->get(['id', 'name'])->all();
    }
}
