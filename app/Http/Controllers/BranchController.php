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

class BranchController extends Controller
{
    public function create(Request $request): InertiaResponse
    {
        $this->authorizeWrite($request);

        return Inertia::render('Settings/BranchForm', ['branch' => null]);
    }

    public function edit(Request $request, string $id): InertiaResponse
    {
        $this->authorizeWrite($request);

        return Inertia::render('Settings/BranchForm', ['branch' => $this->findBranch($request, $id)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeWrite($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $this->validatedData($request);

        DB::transaction(function () use ($companyId, $data): void {
            DB::table('AccountBook')->where('id', $companyId)->lockForUpdate()->first(['id']);
            if ($data['isHeadOffice']) {
                DB::table('AtlasBranch')->where('accountBookId', $companyId)->update(['isHeadOffice' => false, 'updatedAt' => now()]);
            }
            DB::table('AtlasBranch')->insert([
                'id' => (string) Str::uuid(), 'accountBookId' => $companyId, ...$data,
                'createdAt' => now(), 'updatedAt' => now(),
            ]);
        });

        return redirect()->route('resources.index', ['module' => 'settings', 'resource' => 'branches'])->with('success', 'Branch created.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->authorizeWrite($request);
        $existing = $this->findBranch($request, $id);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $this->validatedData($request, $id);
        if ($existing->isHeadOffice && ! $data['isHeadOffice']) {
            throw ValidationException::withMessages(['branch' => 'Choose a new head office before changing this branch.']);
        }

        DB::transaction(function () use ($companyId, $id, $data): void {
            DB::table('AccountBook')->where('id', $companyId)->lockForUpdate()->first(['id']);
            if ($data['isHeadOffice']) {
                DB::table('AtlasBranch')->where('accountBookId', $companyId)->update(['isHeadOffice' => false, 'updatedAt' => now()]);
            }
            DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('id', $id)->update([...$data, 'updatedAt' => now()]);
        });

        return redirect()->route('resources.index', ['module' => 'settings', 'resource' => 'branches'])->with('success', 'Branch updated.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $this->authorizeWrite($request);
        $branch = $this->findBranch($request, $id);
        if ($branch->isHeadOffice) {
            throw ValidationException::withMessages(['branch' => 'Choose another head office before archiving this branch.']);
        }
        DB::table('AtlasBranch')->where('id', $id)->where('accountBookId', $branch->accountBookId)
            ->update(['active' => false, 'updatedAt' => now()]);

        return redirect()->route('resources.index', ['module' => 'settings', 'resource' => 'branches'])->with('success', 'Branch archived.');
    }

    private function authorizeWrite(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true), 403);
    }

    private function findBranch(Request $request, string $id): object
    {
        return DB::table('AtlasBranch')->where('id', $id)->where('accountBookId', $request->attributes->get('atlas.company')->id)->firstOrFail();
    }

    private function validatedData(Request $request, ?string $id = null): array
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $code = strtoupper(trim((string) $request->input('code')));
        $request->merge(['code' => $code]);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32', Rule::unique('AtlasBranch', 'code')->where('accountBookId', $companyId)->ignore($id)],
            'name' => ['required', 'string', 'max:150'],
            'isHeadOffice' => ['required', 'boolean'],
            'active' => ['required', 'boolean'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
        ]);
        if (trim($data['name']) === '') {
            throw ValidationException::withMessages(['name' => 'Enter a branch name.']);
        }

        return [
            ...$data,
            'name' => trim($data['name']),
            'phone' => isset($data['phone']) ? trim($data['phone']) : null,
            'email' => isset($data['email']) ? trim($data['email']) : null,
            'address' => isset($data['address']) ? trim($data['address']) : null,
        ];
    }
}
