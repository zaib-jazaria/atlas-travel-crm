<?php

namespace App\Http\Controllers;

use App\Support\RecordAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class TravelerController extends Controller
{
    public function create(Request $request): InertiaResponse
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);

        return Inertia::render('Travel/TravelerForm', ['traveler' => null]);
    }

    public function edit(Request $request, string $id): InertiaResponse
    {
        return Inertia::render('Travel/TravelerForm', ['traveler' => $this->find($request, $id)]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
        $data = $this->validated($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $existing = $data['email'] ? DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('email', $data['email'])->first() : null;
        if ($existing) {
            DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('id', $existing->id)->update([...$data, 'updatedAt' => now()]);
        } else {
            $now = now();
            DB::table('TravelCustomer')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId, ...$data, 'createdAt' => $now, 'updatedAt' => $now]);
        }

        return $this->backToList()->with('success', 'Traveller saved.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->find($request, $id);
        $data = $this->validated($request);
        DB::table('TravelCustomer')->where('accountBookId', $request->attributes->get('atlas.company')->id)->where('id', $id)
            ->update([...$data, 'updatedAt' => now()]);

        return $this->backToList()->with('success', 'Traveller updated.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $this->find($request, $id);
        $companyId = $request->attributes->get('atlas.company')->id;
        if (DB::table('TravelBooking')->where('accountBookId', $companyId)->where('customerId', $id)->exists()
            || DB::table('TravelUnallocatedDeposit')->where('accountBookId', $companyId)->where('customerId', $id)->exists()) {
            throw ValidationException::withMessages(['traveler' => 'This traveller has booking or deposit history. Update the contact details instead.']);
        }
        DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('id', $id)->delete();

        return $this->backToList()->with('success', 'Traveller removed.');
    }

    private function find(Request $request, string $id): object
    {
        abort_if($request->attributes->get('atlas.role') === 'VIEWER', 403);
        $companyId = $request->attributes->get('atlas.company')->id;
        $query = DB::table('TravelCustomer')->where('accountBookId', $companyId)->where('id', $id);
        if (RecordAccess::restricted($request)) {
            $query->whereIn('id', DB::table('TravelBooking')->where('accountBookId', $companyId)
                ->where('salesUserId', $request->user()->id)->select('customerId'));
        }

        return $query->firstOrFail(['id', 'name', 'email', 'phone', 'notes']);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'], 'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'], 'notes' => ['nullable', 'string', 'max:10000'],
        ]);

        return ['name' => trim($data['name']), 'email' => isset($data['email']) ? strtolower(trim($data['email'])) : null,
            'phone' => isset($data['phone']) ? trim($data['phone']) : null, 'notes' => isset($data['notes']) ? trim($data['notes']) : null];
    }

    private function backToList(): RedirectResponse
    {
        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'travellers']);
    }
}
