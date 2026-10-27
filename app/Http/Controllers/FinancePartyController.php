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
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', $kind === 'customers' ? 'active' : 'all');
        $customerType = (string) $request->query('customerType', 'all');
        $taxRegisteredOnly = in_array($kind, ['customers', 'suppliers'], true) && $request->boolean('taxRegistered');

        $query = DB::table($definition['table'])->where('accountBookId', $companyId);
        if ($status === 'active') {
            $query->where('active', true);
        } elseif ($status === 'archived') {
            $query->where('active', false);
        }
        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                foreach (['code', 'name', 'phone', 'email', 'city', 'state'] as $column) {
                    $builder->orWhere($column, 'ilike', '%'.$search.'%');
                }
            });
        }
        if ($kind === 'customers') {
            if ($customerType === 'business') {
                $query->where('customerType', 'BUSINESS');
            } elseif ($customerType === 'individual') {
                $query->where('customerType', 'INDIVIDUAL');
            }
        }
        if ($taxRegisteredOnly) {
            $query->whereNotNull('taxId')->where('taxId', '!=', '');
        }

        $rows = $query->orderBy('name')->paginate(25)->withQueryString();

        return Inertia::render('Finance/Parties', [
            'kind' => $kind,
            'title' => $definition['title'],
            'rows' => $rows,
            'filters' => [
                'search' => $search,
                'status' => $status,
                'customerType' => $customerType,
                'taxRegistered' => $taxRegisteredOnly,
            ],
        ]);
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

        $contacts = $kind === 'customers'
            ? DB::table('CustomerContactPerson')->where('accountBookId', $request->attributes->get('atlas.company')->id)->where('customerId', $id)->orderBy('createdAt')->get()
            : [];

        return Inertia::render('Finance/PartyForm', ['kind' => $kind, 'party' => $party, 'contacts' => $contacts]);
    }

    public function store(Request $request, string $kind): RedirectResponse
    {
        $this->authorizeFinance($request);
        $definition = $this->definition($kind);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $this->validated($request, $kind, $companyId);
        $contacts = $kind === 'customers' ? ($data['contacts'] ?? []) : [];
        unset($data['contacts']);
        $id = (string) Str::uuid();

        DB::transaction(function () use ($definition, $companyId, $data, $contacts, $id): void {
            DB::table($definition['table'])->insert(['id' => $id, 'accountBookId' => $companyId, ...$data, 'outstanding' => 0, 'createdAt' => now(), 'updatedAt' => now()]);
            $this->saveCustomerContacts($companyId, $id, $contacts);
        });

        return redirect()->route('finance.parties.index', ['kind' => $kind])->with('success', $definition['singular'].' created.');
    }

    public function update(Request $request, string $kind, string $id): RedirectResponse
    {
        $this->authorizeFinance($request);
        $definition = $this->definition($kind);
        $companyId = $request->attributes->get('atlas.company')->id;
        abort_unless(DB::table($definition['table'])->where('accountBookId', $companyId)->where('id', $id)->exists(), 404);
        $data = $this->validated($request, $kind, $companyId, $id);
        $contacts = $kind === 'customers' ? ($data['contacts'] ?? []) : [];
        unset($data['contacts']);
        DB::transaction(function () use ($definition, $companyId, $id, $data, $contacts, $kind): void {
            DB::table($definition['table'])->where('accountBookId', $companyId)->where('id', $id)->update([...$data, 'updatedAt' => now()]);
            if ($kind === 'customers') {
                DB::table('CustomerContactPerson')->where('accountBookId', $companyId)->where('customerId', $id)->delete();
                $this->saveCustomerContacts($companyId, $id, $contacts);
            }
        });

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
                'customerType' => ['required', 'in:BUSINESS,INDIVIDUAL'],
                'description' => ['nullable', 'string', 'max:2000'],
                'defaultPaymentTerm' => ['nullable', 'string', 'max:100'],
                'salesperson' => ['nullable', 'string', 'max:100'],
                'phone2' => ['nullable', 'string', 'max:40'], 'fax' => ['nullable', 'string', 'max:40'],
                'website' => ['nullable', 'url', 'max:180'], 'emailCc' => ['nullable', 'email', 'max:180'],
                'governmentExempt' => ['required', 'boolean'], 'requiresEinvoice' => ['required', 'boolean'],
                'salesTaxExemptionCertNo' => ['nullable', 'string', 'max:100'],
                'sstRegistrationNo' => ['nullable', 'string', 'max:50'],
                'sstCommenceDate' => ['nullable', 'date'], 'sstCeaseDate' => ['nullable', 'date', 'after_or_equal:sstCommenceDate'],
                'deliveryAddressLine1' => ['nullable', 'string', 'max:180'], 'deliveryAddressLine2' => ['nullable', 'string', 'max:180'],
                'deliveryCity' => ['nullable', 'string', 'max:100'], 'deliveryState' => ['nullable', 'string', 'max:100'],
                'deliveryPostalCode' => ['nullable', 'string', 'max:20'], 'deliveryCountry' => ['nullable', 'string', 'size:2'],
                'contacts' => ['nullable', 'array', 'max:50'], 'contacts.*.name' => ['required', 'string', 'max:160'],
                'contacts.*.phone' => ['nullable', 'string', 'max:40'], 'contacts.*.email' => ['nullable', 'email', 'max:180'],
                'contacts.*.jobTitle' => ['nullable', 'string', 'max:100'],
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

    /** @param list<array{name: string, phone?: ?string, email?: ?string, jobTitle?: ?string}> $contacts */
    private function saveCustomerContacts(string $companyId, string $customerId, array $contacts): void
    {
        foreach ($contacts as $contact) {
            DB::table('CustomerContactPerson')->insert([
                'id' => (string) Str::uuid(),
                'accountBookId' => $companyId,
                'customerId' => $customerId,
                'name' => trim($contact['name']),
                'phone' => trim((string) ($contact['phone'] ?? '')) ?: null,
                'email' => trim((string) ($contact['email'] ?? '')) ?: null,
                'jobTitle' => trim((string) ($contact['jobTitle'] ?? '')) ?: null,
                'createdAt' => now(),
                'updatedAt' => now(),
            ]);
        }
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
