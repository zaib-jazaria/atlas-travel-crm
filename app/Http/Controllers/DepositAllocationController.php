<?php

namespace App\Http\Controllers;

use App\Services\Travel\TravelDepositAllocationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DepositAllocationController extends Controller
{
    public function store(Request $request, string $depositId, TravelDepositAllocationService $allocations): RedirectResponse
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
        $data = $request->validate(['bookingId' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2']]);
        $companyId = $request->attributes->get('atlas.company')->id;
        $allocations->allocate($companyId, $request->user()->id, $depositId, $data['bookingId'], (string) $data['amount']);

        return back()->with('success', 'Deposit applied to the invoice and Finance ledger.');
    }
}
