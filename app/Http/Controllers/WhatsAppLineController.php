<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class WhatsAppLineController extends Controller
{
    public function create(Request $request): InertiaResponse
    {
        $this->authorizeManage($request);

        return $this->form($request);
    }

    public function edit(Request $request, string $id): InertiaResponse
    {
        $this->authorizeManage($request);
        $line = DB::table('WhatsAppNumberMapping')->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->where('id', $id)->whereNull('removedAt')->firstOrFail();

        return $this->form($request, $line);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $data = $this->validated($request);
        DB::table('WhatsAppNumberMapping')->insert(['id' => (string) Str::uuid(),
            'accountBookId' => $request->attributes->get('atlas.company')->id,
            ...$data, 'createdAt' => now(), 'updatedAt' => now()]);

        return $this->back()->with('success', 'WhatsApp line added.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->authorizeManage($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        abort_unless(DB::table('WhatsAppNumberMapping')->where('accountBookId', $companyId)
            ->where('id', $id)->whereNull('removedAt')->exists(), 404);
        $data = $this->validated($request, $id);
        DB::table('WhatsAppNumberMapping')->where('accountBookId', $companyId)->where('id', $id)
            ->update([...$data, 'updatedAt' => now()]);

        return $this->back()->with('success', 'WhatsApp line updated.');
    }

    private function form(Request $request, ?object $line = null): InertiaResponse
    {
        $companyId = $request->attributes->get('atlas.company')->id;

        return Inertia::render('Travel/WhatsAppLineForm', ['line' => $line,
            'team' => DB::table('User')->where('accountBookId', $companyId)->where('active', true)
                ->where('role', '!=', 'VIEWER')->orderBy('name')->get(['id', 'name', 'staffId'])]);
    }

    private function validated(Request $request, ?string $id = null): array
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate([
            'phoneNumberId' => ['required', 'regex:/^\d{5,30}$/', Rule::unique('WhatsAppNumberMapping', 'phoneNumberId')->ignore($id)],
            'displayPhoneNumber' => ['required', 'regex:/^\+[1-9]\d{7,14}$/',
                Rule::unique('WhatsAppNumberMapping', 'displayPhoneNumber')->where('accountBookId', $companyId)->ignore($id)],
            'assignedStaffId' => ['nullable', 'uuid'], 'targetPackageName' => ['nullable', 'string', 'max:150'],
            'isActive' => ['required', 'boolean'],
        ]);
        if ($data['assignedStaffId'] ?? null) {
            $staff = DB::table('User')->where('accountBookId', $companyId)->where('id', $data['assignedStaffId'])
                ->where('active', true)->where('role', '!=', 'VIEWER')->exists();
            if (! $staff) {
                throw ValidationException::withMessages(['assignedStaffId' => 'Choose an active staff member in this company.']);
            }
        }

        return [...$data, 'assignedStaffId' => $data['assignedStaffId'] ?? null,
            'targetPackageName' => trim($data['targetPackageName'] ?? '') ?: null];
    }

    private function back(): RedirectResponse
    {
        return redirect()->route('resources.index', ['module' => 'settings', 'resource' => 'whatsapp']);
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true), 403);
    }
}
