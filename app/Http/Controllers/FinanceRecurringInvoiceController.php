<?php

namespace App\Http\Controllers;

use App\Services\Finance\RecurringInvoiceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class FinanceRecurringInvoiceController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $templates = DB::table('RecurringInvoice as r')->join('Customer as c', function ($join): void {
            $join->on('c.id', '=', 'r.customerId')->on('c.accountBookId', '=', 'r.accountBookId');
        })
            ->where('r.accountBookId', $companyId)->where('c.accountBookId', $companyId)->orderBy('r.nextRunDate')->get(['r.*', 'c.name as customerName']);
        $lines = DB::table('RecurringInvoiceLine')->whereIn('recurringId', $templates->pluck('id'))->orderBy('lineNo')->get()->groupBy('recurringId');
        foreach ($templates as $template) {
            $template->lines = $lines->get($template->id, collect())->values();
        }

        return Inertia::render('Finance/RecurringInvoices', [
            'templates' => $templates,
            'customers' => DB::table('Customer')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'name', 'currency']),
            'items' => DB::table('Item')->where('accountBookId', $companyId)->where('active', true)->orderBy('code')->get(['id', 'code', 'name', 'price']),
            'taxCodes' => DB::table('TaxCode')->where('accountBookId', $companyId)->where('active', true)->orderBy('code')->get(['id', 'code', 'name', 'rate']),
            'today' => now('Asia/Kuala_Lumpur')->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate([
            'customerId' => ['required', 'string', 'max:80'], 'name' => ['required', 'string', 'max:120'],
            'frequency' => ['required', Rule::in(['WEEKLY', 'MONTHLY', 'QUARTERLY', 'YEARLY'])],
            'startDate' => ['required', 'date_format:Y-m-d'], 'endDate' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'currency' => ['required', 'string', 'size:3'], 'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'], 'lines.*.itemId' => ['nullable', 'string', 'max:80'],
            'lines.*.description' => ['required', 'string', 'max:300'], 'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'lines.*.unitPrice' => ['required', 'numeric', 'min:0', 'decimal:0,4'], 'lines.*.taxCodeId' => ['nullable', 'string', 'max:80'],
        ]);
        abort_unless(DB::table('Customer')->where('accountBookId', $companyId)->where('id', $data['customerId'])->where('active', true)->exists(), 422, 'Select a customer in this company.');
        foreach ($data['lines'] as $index => $line) {
            if (! empty($line['itemId'])) {
                abort_unless(DB::table('Item')->where('accountBookId', $companyId)->where('id', $line['itemId'])->where('active', true)->exists(), 422, 'Line '.($index + 1).' item is not active in this company.');
            }
            if (! empty($line['taxCodeId'])) {
                abort_unless(DB::table('TaxCode')->where('accountBookId', $companyId)->where('id', $line['taxCodeId'])->where('active', true)->exists(), 422, 'Line '.($index + 1).' tax code is not active in this company.');
            }
        }
        DB::transaction(function () use ($companyId, $data): void {
            $id = (string) Str::uuid();
            $now = now();
            DB::table('RecurringInvoice')->insert(['id' => $id, 'accountBookId' => $companyId, 'customerId' => $data['customerId'],
                'name' => trim($data['name']), 'frequency' => $data['frequency'], 'startDate' => $data['startDate'],
                'endDate' => $data['endDate'] ?? null, 'nextRunDate' => $data['startDate'], 'lastRunDate' => null,
                'currency' => strtoupper($data['currency']), 'notes' => $data['notes'] ?? null, 'active' => true,
                'createdAt' => $now, 'updatedAt' => $now]);
            foreach ($data['lines'] as $index => $line) {
                DB::table('RecurringInvoiceLine')->insert(['id' => (string) Str::uuid(), 'recurringId' => $id,
                    'itemId' => $line['itemId'] ?? null, 'description' => trim($line['description']), 'quantity' => $line['quantity'],
                    'unitPrice' => $line['unitPrice'], 'taxCodeId' => $line['taxCodeId'] ?? null, 'lineNo' => $index + 1]);
            }
        }, 3);

        return back()->with('success', 'Recurring invoice template saved.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $count = DB::table('RecurringInvoice')->where('accountBookId', $companyId)->where('id', $id)->update([...$data, 'updatedAt' => now()]);
        abort_unless($count === 1, 404);

        return back()->with('success', $data['active'] ? 'Recurring template resumed.' : 'Recurring template paused.');
    }

    public function run(Request $request, string $id, RecurringInvoiceService $service): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $invoiceId = $service->generateDue($companyId, $id);
        abort_unless($invoiceId, 409, 'Recurring template is past its end date and has been paused.');

        return redirect()->route('finance.documents.show', ['kind' => 'invoices', 'id' => $invoiceId])->with('success', 'Recurring invoice generated and posted.');
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
