<?php

namespace App\Http\Controllers;

use App\Services\Finance\GeneralLedgerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class FinancePartyController extends Controller
{
    public function index(Request $request, string $kind): Response
    {
        $this->authorizeFinance($request);
        $definition = $this->definition($kind);
        $companyId = $request->attributes->get('atlas.company')->id;
        $rows = DB::table($definition['table'])->where('accountBookId', $companyId)->orderBy('name')->paginate(25)->withQueryString();

        return Inertia::render('Finance/Parties', ['kind' => $kind, 'title' => $definition['title'], 'rows' => $rows]);
    }

    public function create(Request $request, string $kind): Response
    {
        $this->authorizeFinance($request);
        $this->definition($kind);

        return Inertia::render('Finance/PartyForm', ['kind' => $kind, 'party' => null]);
    }

    public function edit(Request $request, string $kind, string $id): Response
    {
        $this->authorizeFinance($request);
        $definition = $this->definition($kind);
        $party = DB::table($definition['table'])->where('accountBookId', $request->attributes->get('atlas.company')->id)->where('id', $id)->first();
        abort_unless($party, 404);

        return Inertia::render('Finance/PartyForm', ['kind' => $kind, 'party' => $party]);
    }

    public function store(Request $request, string $kind): RedirectResponse
    {
        $this->authorizeFinance($request);
        $definition = $this->definition($kind);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $this->validated($request, $kind, $companyId);
        DB::table($definition['table'])->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId, ...$data, 'outstanding' => 0, 'createdAt' => now(), 'updatedAt' => now()]);

        return redirect()->route('finance.parties.index', ['kind' => $kind])->with('success', $definition['singular'].' created.');
    }

    public function update(Request $request, string $kind, string $id): RedirectResponse
    {
        $this->authorizeFinance($request);
        $definition = $this->definition($kind);
        $companyId = $request->attributes->get('atlas.company')->id;
        abort_unless(DB::table($definition['table'])->where('accountBookId', $companyId)->where('id', $id)->exists(), 404);
        $data = $this->validated($request, $kind, $companyId, $id);
        DB::table($definition['table'])->where('accountBookId', $companyId)->where('id', $id)->update([...$data, 'updatedAt' => now()]);

        return redirect()->route('finance.parties.index', ['kind' => $kind])->with('success', $definition['singular'].' updated.');
    }

    public function archive(Request $request, string $kind, string $id): RedirectResponse
    {
        $this->authorizeFinance($request);
        $definition = $this->definition($kind);
        $companyId = $request->attributes->get('atlas.company')->id;
        $party = DB::table($definition['table'])->where('accountBookId', $companyId)->where('id', $id)->first();
        abort_unless($party, 404);
        abort_if(GeneralLedgerService::toSignedCents((string) ($party->outstanding ?? '0')) > 0, 409, 'Settle the outstanding balance before archiving this record.');
        DB::table($definition['table'])->where('id', $id)->update(['active' => false, 'updatedAt' => now()]);

        return back()->with('success', $definition['singular'].' archived.');
    }

    private function validated(Request $request, string $kind, string $companyId, ?string $id = null): array
    {
        $definition = $this->definition($kind);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', Rule::unique($definition['table'], 'code')->where('accountBookId', $companyId)->ignore($id)],
            'name' => ['required', 'string', 'max:180'], 'email' => ['nullable', 'email', 'max:180'], 'phone' => ['nullable', 'string', 'max:40'],
            'taxId' => ['nullable', 'string', 'max:50'], 'brn' => ['nullable', 'string', 'max:50'], 'addressLine1' => ['nullable', 'string', 'max:180'],
            'addressLine2' => ['nullable', 'string', 'max:180'], 'city' => ['nullable', 'string', 'max:100'], 'state' => ['nullable', 'string', 'max:100'],
            'postalCode' => ['nullable', 'string', 'max:20'], 'country' => ['required', 'string', 'size:2'],
            'currency' => ['required', 'string', 'size:3'], 'active' => ['required', 'boolean'],
            ...($kind === 'customers' ? [
                'identificationType' => ['nullable', 'required_with:identificationNumber', 'in:BRN,NRIC,PASSPORT,ARMY'],
                'identificationNumber' => ['nullable', 'required_with:identificationType', 'string', 'max:50'],
                'externalReference' => ['nullable', 'string', 'max:100', Rule::unique('Customer', 'externalReference')->where('accountBookId', $companyId)->ignore($id)],
                'creditLimit' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            ] : []),
        ]);
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = trim($value);
            }
        }

        return $data;
    }

    private function definition(string $kind): array
    {
        return match ($kind) {
            'customers' => ['table' => 'Customer', 'title' => 'Customers', 'singular' => 'Customer'],
            'suppliers' => ['table' => 'Supplier', 'title' => 'Suppliers', 'singular' => 'Supplier'],
            default => abort(404),
        };
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
