<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            $nextFollowUp = CarbonImmutable::now('Asia/Kuala_Lumpur')->setTime(9, 0);
            if ($nextFollowUp->isPast()) {
                $nextFollowUp = $nextFollowUp->addDay();
            }
            while ($nextFollowUp->isWeekend()) {
                $nextFollowUp = $nextFollowUp->addDay();
            }
            $data['followUpAt'] = $nextFollowUp->utc();
        }

        DB::table('TravelEnquiry')->insert([
            'id' => (string) Str::uuid(),
            'accountBookId' => $companyId,
            'reference' => $reference,
            ...$data,
            'createdAt' => $now,
            'updatedAt' => $now,
        ]);

        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'enquiries'])->with('success', "Enquiry {$reference} created.");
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
        abort_if($request->attributes->get('atlas.role') === 'CLERK' && $enquiry->status !== 'NEW', 403);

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

    private function findEnquiry(Request $request, string $id): object
    {
        $query = DB::table('TravelEnquiry')->where('id', $id)->where('accountBookId', $request->attributes->get('atlas.company')->id);
        if ($request->attributes->get('atlas.role') === 'CLERK') {
            $query->where('assignedToUserId', $request->user()->id);
        }

        return $query->firstOrFail();
    }

    private function validatedData(Request $request): array
    {
        $data = $request->validate([
            'customerName' => ['required', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'source' => ['nullable', 'string', 'max:100'],
            'requestedDestination' => ['nullable', 'string', 'max:150'],
            'requestedTravelDate' => ['nullable', 'date_format:Y-m-d'],
            'travelers' => ['required', 'integer', 'min:1', 'max:200'],
            'notes' => ['nullable', 'string', 'max:10000'],
            'followUpAt' => ['nullable', 'date'],
            'status' => ['required', Rule::in(['NEW', 'CONTACTED', 'QUOTED', 'WON', 'LOST'])],
            'assignedToUserId' => ['nullable', 'uuid'],
        ]);

        $companyId = $request->attributes->get('atlas.company')->id;
        $assigneeId = $request->attributes->get('atlas.role') === 'CLERK' ? $request->user()->id : ($data['assignedToUserId'] ?? $request->user()->id);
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
            'requestedTravelDate' => $data['requestedTravelDate'] ?? null,
            'followUpAt' => $data['followUpAt'] ?? null,
            'assignedToUserId' => $assigneeId,
        ];
    }

    private function team(Request $request): array
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $userIds = DB::table('AtlasCompanyMembership')->where('accountBookId', $companyId)->where('active', true)->select('userId');

        return DB::table('User')->where('active', true)
            ->where(function ($query) use ($companyId, $userIds): void {
                $query->where('accountBookId', $companyId)->orWhereIn('id', $userIds);
            })
            ->orderBy('name')->get(['id', 'name'])->all();
    }
}
