<?php

namespace App\Http\Controllers;

use App\Support\RecordAccess;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

class FinanceDocumentController extends Controller
{
    public function show(Request $request, string $kind, string $id): InertiaResponse
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
        $definitions = [
            'invoices' => ['title' => 'Customer invoice', 'table' => 'CustomerInvoice', 'partyTable' => 'Customer', 'partyKey' => 'customerId', 'lineTable' => 'CustomerInvoiceLine', 'applicationTable' => 'CustomerPaymentApplication', 'relatedTable' => 'CustomerPayment', 'relatedKey' => 'paymentId'],
            'receipts' => ['title' => 'Receipt payment', 'table' => 'CustomerPayment', 'partyTable' => 'Customer', 'partyKey' => 'customerId', 'lineTable' => null, 'applicationTable' => 'CustomerPaymentApplication', 'relatedTable' => 'CustomerInvoice', 'relatedKey' => 'invoiceId'],
            'supplier-bills' => ['title' => 'Supplier bill', 'table' => 'SupplierInvoice', 'partyTable' => 'Supplier', 'partyKey' => 'supplierId', 'lineTable' => 'SupplierInvoiceLine', 'applicationTable' => 'SupplierPaymentApplication', 'relatedTable' => 'SupplierPayment', 'relatedKey' => 'paymentId'],
            'supplier-payments' => ['title' => 'Supplier payment', 'table' => 'SupplierPayment', 'partyTable' => 'Supplier', 'partyKey' => 'supplierId', 'lineTable' => null, 'applicationTable' => 'SupplierPaymentApplication', 'relatedTable' => 'SupplierInvoice', 'relatedKey' => 'invoiceId'],
        ];
        $definition = $definitions[$kind] ?? null;
        abort_unless($definition, 404);
        $companyId = $request->attributes->get('atlas.company')->id;
        $documentColumns = $definition['lineTable']
            ? ['id', 'number', 'date', 'dueDate', 'currency', 'subtotal', 'taxTotal', 'total', 'paid', 'balance', 'status', 'notes', ...($kind === 'invoices' ? ['einvoiceStatus', 'einvoiceUuid', 'einvoiceLongId'] : []), $definition['partyKey']]
            : ['id', 'number', 'date', 'amount', 'status', 'method', 'reference', 'notes', $definition['partyKey']];
        $document = RecordAccess::table($request, $definition['table'])->where('id', $id)->where('accountBookId', $companyId)->first($documentColumns);
        abort_unless($document, 404);

        $party = DB::table($definition['partyTable'])->where('id', $document->{$definition['partyKey']})
            ->where('accountBookId', $companyId)->first(['name', 'code', 'email', 'phone']);
        $lines = $definition['lineTable'] ? DB::table($definition['lineTable'])->where('invoiceId', $id)
            ->when($kind === 'invoices', fn ($query) => $query->where('quantity', '!=', 0))
            ->orderBy('lineNo')->get(['description', 'quantity', 'unitPrice', 'discount', 'taxAmount', 'total'])->all() : [];
        $applicationForeignKey = $definition['lineTable'] ? 'invoiceId' : 'paymentId';
        $applications = RecordAccess::scope($request, DB::table($definition['applicationTable'].' as a'), $definition['relatedTable'], 'related')
            ->join($definition['relatedTable'].' as related', 'related.id', '=', 'a.'.$definition['relatedKey'])
            ->where('a.'.$applicationForeignKey, $id)
            ->where('related.accountBookId', $companyId)
            ->get(['a.amount', 'related.number'])->all();
        $myInvois = $kind === 'invoices' ? [
            'status' => $document->einvoiceStatus ?? 'NOT_SUBMITTED',
            'submissions' => DB::table('EinvoiceSubmission')->where('accountBookId', $companyId)->where('invoiceId', $id)
                ->orderByDesc('createdAt')->get(['id', 'environment', 'submissionUid', 'documentStatus', 'errorMessage', 'submittedAt', 'completedAt'])->all(),
            'configuredEnvironments' => DB::table('EinvoiceConfig')->where('accountBookId', $companyId)->where('active', true)->pluck('environment')->all(),
        ] : null;

        return Inertia::render('Finance/Document', [
            'kind' => $kind,
            'title' => $definition['title'],
            'document' => $document,
            'party' => $party,
            'lines' => $lines,
            'applications' => $applications,
            'myInvois' => $myInvois,
            'companyProfile' => DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first(),
        ]);
    }

    public function pdf(Request $request, string $id): Response
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
        $companyId = $request->attributes->get('atlas.company')->id;
        $invoice = RecordAccess::table($request, 'CustomerInvoice')->where('accountBookId', $companyId)->where('id', $id)->first();
        abort_unless($invoice, 404);
        $customer = DB::table('Customer')->where('accountBookId', $companyId)->where('id', $invoice->customerId)->first();
        $lines = DB::table('CustomerInvoiceLine')->where('invoiceId', $id)->where('quantity', '!=', 0)->orderBy('lineNo')->get();
        $profile = DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first();
        $companyName = $profile?->name ?: DB::table('AccountBook')->where('id', $companyId)->value('name');
        $logo = null;
        if ($profile?->logoData && in_array($profile->logoMimeType, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            $logo = 'data:'.$profile->logoMimeType.';base64,'.$profile->logoData;
        }

        return Pdf::loadView('finance.invoice-pdf', [
            'invoice' => $invoice,
            'customer' => $customer,
            'lines' => $lines,
            'profile' => $profile,
            'companyName' => $companyName,
            'logo' => $logo,
        ])->setPaper('a4')->download('Invoice-'.$invoice->number.'.pdf');
    }
}
