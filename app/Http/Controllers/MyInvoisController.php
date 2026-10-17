<?php

namespace App\Http\Controllers;

use App\Services\MyInvoisService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class MyInvoisController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $configs = DB::table('EinvoiceConfig')->where('accountBookId', $companyId)->get(['environment', 'clientId', 'taxpayerTin', 'taxpayerBrn', 'taxpayerName', 'active', 'updatedAt']);

        return Inertia::render('Finance/MyInvoisSettings', ['configs' => $configs]);
    }

    public function save(Request $request): RedirectResponse
    {
        $this->authorizeFinance($request);
        $data = $request->validate([
            'environment' => ['required', 'in:SANDBOX,PRODUCTION'], 'clientId' => ['required', 'string', 'max:255'],
            'clientSecret' => ['nullable', 'string', 'max:2000'], 'taxpayerTin' => ['required', 'string', 'max:30'],
            'taxpayerBrn' => ['nullable', 'string', 'max:30'], 'taxpayerName' => ['required', 'string', 'max:300'],
            'active' => ['required', 'boolean'],
        ]);
        $companyId = $request->attributes->get('atlas.company')->id;
        $existing = DB::table('EinvoiceConfig')->where('accountBookId', $companyId)->where('environment', $data['environment'])->first();
        abort_unless($existing || filled($data['clientSecret']), 422, 'Enter the client secret when creating environment credentials.');
        $values = [
            'clientId' => trim($data['clientId']), 'taxpayerTin' => trim($data['taxpayerTin']),
            'taxpayerBrn' => filled($data['taxpayerBrn']) ? trim($data['taxpayerBrn']) : null,
            'taxpayerName' => trim($data['taxpayerName']), 'active' => (bool) $data['active'], 'updatedAt' => now(),
        ];
        if (filled($data['clientSecret'])) {
            $values['clientSecret'] = Crypt::encryptString($data['clientSecret']);
        } elseif ($existing) {
            try {
                Crypt::decryptString($existing->clientSecret);
            } catch (\Illuminate\Contracts\Encryption\DecryptException) {
                $values['clientSecret'] = Crypt::encryptString($existing->clientSecret);
            }
        }
        if ($existing) {
            DB::table('EinvoiceConfig')->where('id', $existing->id)->update($values);
        } else {
            DB::table('EinvoiceConfig')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId,
                'environment' => $data['environment'], 'createdAt' => now(), ...$values]);
        }

        return back()->with('success', 'MyInvois environment credentials saved.');
    }

    public function submit(Request $request, string $invoiceId, MyInvoisService $service): RedirectResponse
    {
        $this->authorizeFinance($request);
        $data = $request->validate(['environment' => ['required', 'in:SANDBOX,PRODUCTION']]);
        $result = $service->submitInvoice($request->attributes->get('atlas.company')->id, $invoiceId, $data['environment']);

        return back()->with('success', 'Invoice sent to MyInvois. Initial acceptance is pending authority validation. Reference: '.($result['response']['submissionUid'] ?? 'recorded'));
    }

    public function refresh(Request $request, string $submissionId, MyInvoisService $service): RedirectResponse
    {
        $this->authorizeFinance($request);
        $result = $service->refreshSubmission($request->attributes->get('atlas.company')->id, $submissionId);

        return back()->with('success', 'MyInvois status refreshed: '.$result['status'].'.');
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
