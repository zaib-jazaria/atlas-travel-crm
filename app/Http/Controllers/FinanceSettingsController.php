<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class FinanceSettingsController extends Controller
{
    private const DOCUMENT_TYPES = [
        'SINV' => 'Supplier bill', 'JV' => 'Journal',
        'SO' => 'Sales order', 'PO' => 'Purchase order', 'CN' => 'Credit note',
        'DN' => 'Debit note', 'RCP' => 'Customer receipt', 'PAY' => 'Supplier payment',
        'CP' => 'Cash payment', 'CR' => 'Cash receipt',
    ];

    public function index(Request $request): Response
    {
        $companyId = $this->authorizeFinance($request);
        $configured = DB::table('AtlasFinanceDocumentNumber as n')
            ->leftJoin('AtlasBranch as b', function ($join): void {
                $join->on('b.id', '=', 'n.branchId')->on('b.accountBookId', '=', 'n.accountBookId');
            })
            ->where('n.accountBookId', $companyId)->whereIn('n.documentType', array_keys(self::DOCUMENT_TYPES))->orderBy('n.documentType')->orderBy('b.name')
            ->get(['n.id', 'n.branchId', 'n.branchKey', 'n.documentType', 'n.prefix', 'n.suffix', 'n.nextNumber', 'n.numberWidth', 'n.includeYear', 'n.editableOnEntry', 'b.name as branchName']);
        $configuredDefaults = $configured->where('branchKey', 'DEFAULT')->keyBy('documentType');
        $rows = collect(array_map(function (string $label, string $type) use ($configuredDefaults, $companyId): array {
            $saved = $configuredDefaults->get($type);

            return $saved ? (array) $saved : [
                'id' => null, 'branchId' => null, 'branchKey' => 'DEFAULT', 'documentType' => $type,
                'prefix' => $type, 'suffix' => '', 'nextNumber' => $this->legacyNextNumber($companyId, $type),
                'numberWidth' => $type === 'JV' ? 4 : 5, 'includeYear' => false,
                'editableOnEntry' => false, 'branchName' => null,
            ];
        }, array_values(self::DOCUMENT_TYPES), array_keys(self::DOCUMENT_TYPES)));
        $rows = $rows->concat($configured->reject(fn (object $row): bool => $row->branchKey === 'DEFAULT')->values());
        $branches = DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'code', 'name', 'isHeadOffice']);

        return Inertia::render('Finance/Settings', [
            'settings' => $rows, 'branches' => $branches, 'documentTypes' => self::DOCUMENT_TYPES,
            'canManage' => in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $companyId = $this->authorizeFinance($request);
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true), 403);
        $data = $request->validate([
            'settings' => ['required', 'array', 'max:500'],
            'settings.*.branchId' => ['nullable', 'uuid', Rule::exists('AtlasBranch', 'id')->where('accountBookId', $companyId)->where('active', true)],
            'settings.*.documentType' => ['required', 'string', Rule::in(array_keys(self::DOCUMENT_TYPES))],
            'settings.*.prefix' => ['required', 'string', 'max:24', 'regex:/^[A-Za-z0-9]+$/'],
            'settings.*.suffix' => ['nullable', 'string', 'max:24', 'regex:/^[A-Za-z0-9]*$/'],
            'settings.*.nextNumber' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'settings.*.numberWidth' => ['required', 'integer', 'min:1', 'max:10'],
            'settings.*.includeYear' => ['required', 'boolean'],
            'settings.*.editableOnEntry' => ['required', 'boolean'],
        ]);
        $scopes = [];
        foreach ($data['settings'] as $index => $row) {
            $scope = ($row['branchId'] ?? '') ?: 'DEFAULT';
            $unique = $scope.'|'.$row['documentType'];
            if (isset($scopes[$unique])) {
                return back()->withErrors(["settings.{$index}.documentType" => 'Only one sequence is allowed per document type and branch.'])->withInput();
            }
            $scopes[$unique] = true;
        }
        $numberPrefixes = [];
        foreach ($data['settings'] as $index => $row) {
            $key = $row['documentType'].'|'.strtoupper($row['prefix']);
            if (isset($numberPrefixes[$key])) {
                return back()->withErrors(["settings.{$index}.prefix" => 'A prefix must be unique for each document type across company and branch sequences.'])->withInput();
            }
            $numberPrefixes[$key] = true;
        }

        DB::transaction(function () use ($companyId, $data): void {
            foreach ($data['settings'] as $row) {
                $branchId = $row['branchId'] ?: null;
                $branchKey = $branchId ?: 'DEFAULT';
                $existing = DB::table('AtlasFinanceDocumentNumber')->where('accountBookId', $companyId)->where('branchKey', $branchKey)->where('documentType', $row['documentType'])->lockForUpdate()->first();
                $minimum = $existing ? (int) $existing->nextNumber : ($branchId ? 1 : $this->legacyNextNumber($companyId, $row['documentType']));
                if ((int) $row['nextNumber'] < $minimum) {
                    abort(409, "The {$row['documentType']} next number has already advanced. Reload settings before saving.");
                }
                $values = ['branchId' => $branchId, 'prefix' => $row['prefix'], 'suffix' => $row['suffix'] ?? '', 'nextNumber' => $row['nextNumber'],
                    'numberWidth' => $row['numberWidth'], 'includeYear' => $row['includeYear'],
                    'editableOnEntry' => $row['editableOnEntry'], 'updatedAt' => now()];
                if ($existing) {
                    DB::table('AtlasFinanceDocumentNumber')->where('id', $existing->id)->update($values);
                } else {
                    DB::table('AtlasFinanceDocumentNumber')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId,
                        'branchKey' => $branchKey, 'documentType' => $row['documentType'], ...$values, 'createdAt' => now()]);
                }
            }
        }, 3);

        return back()->with('success', 'Finance document numbering settings saved.');
    }

    private function legacyNextNumber(string $companyId, string $type): int
    {
        $sequence = DB::table('document_sequence')->where('accountBookId', $companyId)->where('prefix', $type)->first();
        if ($sequence) {
            return (int) $sequence->nextValue + 1;
        }
        $tables = match ($type) {
            'INV' => ['CustomerInvoice', 'SalesOrder'], 'SINV' => ['SupplierInvoice'], 'JV' => ['JournalEntry'],
            'SO' => ['SalesOrder'], 'PO' => ['PurchaseOrder'], 'CN' => ['CreditNote'], 'DN' => ['DebitNote'],
            'RCP' => ['CustomerPayment'], 'PAY' => ['SupplierPayment'], 'CP', 'CR' => ['AtlasCashTransaction'], default => [],
        };
        $highest = 0;
        foreach ($tables as $table) {
            foreach (DB::table($table)->where('accountBookId', $companyId)->where('number', 'like', $type.'-%')->pluck('number') as $number) {
                if (preg_match('/^'.preg_quote($type, '/').'-(\d+)$/', (string) $number, $matches) === 1) {
                    $highest = max($highest, (int) $matches[1]);
                }
            }
        }

        return $highest + 1;
    }

    private function authorizeFinance(Request $request): string
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
        Gate::authorize('manage-financial-ledger');

        return $request->attributes->get('atlas.company')->id;
    }
}
