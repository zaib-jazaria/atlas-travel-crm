<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class BookingRefundDebitNoteController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $supplierNotes = DB::table('DebitNote as note')
            ->join('Supplier as supplier', function ($join): void {
                $join->on('supplier.id', '=', 'note.supplierId')->on('supplier.accountBookId', '=', 'note.accountBookId');
            })
            ->leftJoin('SupplierInvoice as bill', function ($join): void {
                $join->on('bill.id', '=', 'note.invoiceId')->on('bill.accountBookId', '=', 'note.accountBookId');
            })
            ->where('note.accountBookId', $companyId)->orderByDesc('note.createdAt')->limit(100)
            ->get(['note.id', 'note.number', 'note.date', 'note.total', 'note.currency', 'note.status',
                'note.reason', 'supplier.name as supplierName', 'bill.number as billNumber']);

        return Inertia::render('Finance/BookingRefundDebitNotes', ['supplierNotes' => $supplierNotes]);
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
