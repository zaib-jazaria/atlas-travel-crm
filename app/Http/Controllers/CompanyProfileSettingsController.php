<?php

namespace App\Http\Controllers;

use App\Services\CompanyProfileMatrixService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

final class CompanyProfileSettingsController extends Controller
{
    private const LOGO_MAX_KILOBYTES = 2048;

    public function edit(Request $request): InertiaResponse
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
        $companyId = $request->attributes->get('atlas.company')->id;
        $profile = DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first([
            'name', 'verificationStatus', 'lastVerifiedDate', 'registrationType', 'registrationNumber', 'remark', 'msicCode',
            'businessActivity', 'tin', 'tourismRegistrationNo', 'allowTinSearch', 'sstRegistrationNo', 'sstCommenceDate',
            'sstCeaseDate', 'sstStatus', 'phonePrimary', 'phoneSecondary', 'fax', 'email', 'website',
            'mailingAddress1', 'mailingAddress2', 'mailingCity', 'mailingState', 'mailingPostCode', 'mailingCountry',
            'legalAddress1', 'legalAddress2', 'legalCity', 'legalState', 'legalPostCode', 'legalCountry',
        ]);
        $settings = DB::table('AtlasCompanySettings')->where('accountBookId', $companyId)->first();
        $decodeList = static function (mixed $value): array {
            if (is_array($value)) {
                return $value;
            }
            if (! is_string($value) || $value === '') {
                return [];
            }
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : [];
        };

        return Inertia::render('Settings/CompanyProfile', [
            'account' => $request->attributes->get('atlas.company'),
            'profile' => $profile,
            'enabledCurrencies' => $decodeList($settings?->enabledCurrencies),
            'branchIds' => $decodeList($settings?->branchIds),
            'branches' => DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->orderByDesc('isHeadOffice')->orderBy('name')->get(['id', 'code', 'name', 'isHeadOffice']),
            'canManage' => in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true),
            'settingsUrl' => $request->routeIs('finance.settings.company') ? '/finance/settings/company' : '/settings/company-profile',
            'isFinanceSettings' => $request->routeIs('finance.settings.company'),
        ]);
    }

    public function updateProfile(Request $request, CompanyProfileMatrixService $service): RedirectResponse
    {
        $this->authorizeSettings($request);
        $data = $request->validate([
            'companyName' => ['required', 'string', 'max:160'],
            'baseCurrency' => ['required', 'string', 'size:3'],
            'enabledCurrencies' => ['required', 'array', 'min:1', 'max:30'],
            'enabledCurrencies.*' => ['required', 'string', 'size:3'],
            'branchIds' => ['sometimes', 'array', 'max:200'],
            'branchIds.*' => ['required', 'uuid'],
            'registrationType' => ['required', Rule::in(['BRN', 'NRIC', 'PASSPORT', 'ARMY', 'POLICE'])],
            'registrationNumber' => ['nullable', 'string', 'max:30'], 'remark' => ['nullable', 'string', 'max:1000'],
            'msicCode' => ['nullable', 'regex:/^\d{5}$/'],
            'businessActivity' => ['nullable', 'string', 'max:300'], 'tin' => ['nullable', 'string', 'max:30'],
            'tourismRegistrationNo' => ['nullable', 'string', 'max:40'],
            'allowTinSearch' => ['required', 'boolean'], 'sstRegistrationNo' => ['nullable', 'string', 'max:30'],
            'sstCommenceDate' => ['nullable', 'date_format:Y-m-d'], 'sstCeaseDate' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:sstCommenceDate'],
            'sstStatus' => ['nullable', 'string', 'max:30'],
            'phonePrimary' => ['nullable', 'string', 'max:40'], 'phoneSecondary' => ['nullable', 'string', 'max:40'],
            'fax' => ['nullable', 'string', 'max:40'], 'email' => ['nullable', 'email', 'max:160'], 'website' => ['nullable', 'url', 'max:200'],
            'mailingAddress1' => ['nullable', 'string', 'max:160'], 'mailingAddress2' => ['nullable', 'string', 'max:160'],
            'mailingCity' => ['nullable', 'string', 'max:100'], 'mailingState' => ['nullable', 'string', 'max:100'],
            'mailingPostCode' => ['nullable', 'string', 'max:20'], 'mailingCountry' => ['required', 'string', 'max:100'],
            'legalAddress1' => ['nullable', 'string', 'max:160'], 'legalAddress2' => ['nullable', 'string', 'max:160'],
            'legalCity' => ['nullable', 'string', 'max:100'], 'legalState' => ['nullable', 'string', 'max:100'],
            'legalPostCode' => ['nullable', 'string', 'max:20'], 'legalCountry' => ['nullable', 'string', 'max:100'],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::LOGO_MAX_KILOBYTES], 'removeLogo' => ['required', 'boolean'],
        ]);
        $data['branchIds'] ??= [];
        $companyId = $request->attributes->get('atlas.company')->id;
        $companyName = trim($data['companyName']);
        abort_if($companyName === '', 422, 'Enter the registered company name.');
        $service->validateForCompany($companyId, $data['baseCurrency'], $data['enabledCurrencies'], $data['branchIds']);

        $taxRegistry = array_intersect_key($data, array_flip(['tin', 'registrationNumber', 'msicCode', 'businessActivity', 'sstRegistrationNo', 'sstCommenceDate', 'sstCeaseDate', 'tourismRegistrationNo']));
        $profileValues = array_intersect_key($data, array_flip([
            'registrationType', 'registrationNumber', 'remark', 'msicCode', 'businessActivity', 'tin',
            'tourismRegistrationNo', 'allowTinSearch',
            'sstRegistrationNo', 'sstCommenceDate', 'sstCeaseDate', 'sstStatus', 'phonePrimary',
            'phoneSecondary', 'fax', 'email', 'website', 'mailingAddress1', 'mailingAddress2', 'mailingCity', 'mailingState',
            'mailingPostCode', 'mailingCountry', 'legalAddress1', 'legalAddress2', 'legalCity', 'legalState', 'legalPostCode', 'legalCountry',
        ]));
        if ($data['removeLogo']) {
            $profileValues['logoData'] = null;
            $profileValues['logoMimeType'] = null;
        } elseif ($request->hasFile('logo')) {
            $file = $request->file('logo');
            $profileValues['logoData'] = base64_encode($file->getContent());
            $profileValues['logoMimeType'] = $file->getMimeType();
        }
        $now = now();

        DB::transaction(function () use ($request, $companyId, $companyName, $data, $taxRegistry, $profileValues, $service, $now): void {
            DB::table('AccountBook')->where('id', $companyId)->update(['name' => $companyName, 'baseCurrency' => strtoupper($data['baseCurrency']), 'updatedAt' => $now]);
            $existing = DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first(['id']);
            if ($existing) {
                DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->update([...$profileValues, 'name' => $companyName, 'updatedAt' => $now]);
            } else {
                DB::table('TravelCompanyProfile')->insert([
                    'id' => (string) Str::uuid(), 'accountBookId' => $companyId, 'name' => $companyName,
                    'verificationStatus' => 'NEW', 'mailingCountry' => 'Malaysia', 'createdAt' => $now, 'updatedAt' => $now,
                    ...$profileValues,
                ]);
            }
            $service->save($companyId, $data['baseCurrency'], $data['enabledCurrencies'], $data['branchIds'], $taxRegistry, $request->user()->id);
        });

        $destination = $request->routeIs('finance.settings.company.update') ? 'finance.settings.company' : 'settings.company-profile';

        return redirect()->route($destination)->with('success', 'Company profile and settings saved.');
    }

    public function show(Request $request): JsonResponse
    {
        $this->authorizeSettings($request);
        $companyId = $request->attributes->get('atlas.company')->id;

        return response()->json([
            'company' => DB::table('AccountBook')->where('id', $companyId)->first(['id', 'name', 'baseCurrency']),
            'profile' => DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first(['tin', 'registrationNumber', 'msicCode', 'businessActivity', 'sstRegistrationNo', 'sstCommenceDate', 'sstCeaseDate', 'tourismRegistrationNo']),
            'settings' => DB::table('AtlasCompanySettings')->where('accountBookId', $companyId)->first(),
            'branches' => DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->get(['id', 'code', 'name']),
        ]);
    }

    public function logo(Request $request): Response
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $profile = DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first(['logoData', 'logoMimeType']);
        $data = $profile?->logoData;
        $mimeType = $profile?->logoMimeType;
        $maxBytes = self::LOGO_MAX_KILOBYTES * 1024;

        abort_unless(
            is_string($data)
                && strlen($data) <= 4 * intdiv($maxBytes + 2, 3)
                && is_string($mimeType)
                && in_array($mimeType, ['image/png', 'image/jpeg', 'image/webp'], true)
                && preg_match('/^[A-Za-z0-9+\/]*={0,2}$/D', $data) === 1,
            404,
        );

        $decoded = base64_decode($data, true);
        abort_unless(is_string($decoded) && strlen($decoded) <= $maxBytes, 404);

        $etag = '"'.hash('sha256', $data).'"';
        $headers = [
            'Cache-Control' => 'private, max-age=60',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($request->header('If-None-Match') === $etag) {
            return response('', 304, $headers);
        }

        return response($decoded, 200, [...$headers, 'Content-Type' => $mimeType]);
    }

    public function update(Request $request, CompanyProfileMatrixService $service): JsonResponse
    {
        $this->authorizeSettings($request);
        $data = $request->validate([
            'baseCurrency' => ['required', 'string', 'size:3'], 'enabledCurrencies' => ['required', 'array', 'min:1', 'max:30'],
            'enabledCurrencies.*' => ['required', 'string', 'size:3'], 'branchIds' => ['present', 'array', 'max:200'],
            'branchIds.*' => ['required', 'uuid'], 'taxRegistry' => ['required', 'array'],
            'taxRegistry.tin' => ['nullable', 'string', 'max:30'], 'taxRegistry.registrationNumber' => ['nullable', 'string', 'max:30'],
            'taxRegistry.msicCode' => ['nullable', 'regex:/^\d{5}$/'], 'taxRegistry.businessActivity' => ['nullable', 'string', 'max:300'],
            'taxRegistry.sstRegistrationNo' => ['nullable', 'string', 'max:30'], 'taxRegistry.sstCommenceDate' => ['nullable', 'date_format:Y-m-d'],
            'taxRegistry.sstCeaseDate' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:taxRegistry.sstCommenceDate'],
            'taxRegistry.tourismRegistrationNo' => ['nullable', 'string', 'max:30'],
        ]);
        $service->save($request->attributes->get('atlas.company')->id, $data['baseCurrency'], $data['enabledCurrencies'], $data['branchIds'], $data['taxRegistry'], $request->user()->id);

        return response()->json(['saved' => true]);
    }

    private function authorizeSettings(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true), 403);
    }
}
