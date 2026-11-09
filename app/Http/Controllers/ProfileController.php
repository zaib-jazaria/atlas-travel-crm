<?php

namespace App\Http\Controllers;

use App\Services\Auth\AgencyAccess;
use App\Services\Auth\UserIdentityProtection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function edit(Request $request): Response
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $employee = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('userId', $request->user()->id)->first();
        $employment = $employee ? [
            'employeeNo' => $employee->employeeNo,
            'status' => $employee->employmentStatus === 'TERMINATED' ? 'Inactive' : 'Active',
            'department' => $employee->department, 'jobTitle' => $employee->jobTitle,
            'startDate' => $employee->startDate, 'endDate' => $employee->endDate,
            'basicSalary' => $employee->basicSalary, 'fixedAllowance' => $employee->fixedAllowance,
            'branch' => $employee->branchId ? DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('id', $employee->branchId)->value('name') : null,
            'manager' => $employee->managerUserId ? DB::table('User')->whereIn('id', app(AgencyAccess::class)->userIds($companyId, false))
                ->where('id', $employee->managerUserId)->value('name') : null,
        ] : null;

        return Inertia::render('Profile', [
            'profile' => $request->user()->only(['name', 'email', 'staffId', 'active', 'createdAt']),
            'personal' => $employee ? Arr::only((array) $employee, $this->personalFields()) : null,
            'employment' => $employment,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $hasEmployee = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('userId', $request->user()->id)->exists();
        $request->merge([
            'name' => trim((string) $request->input('name')),
        ]);
        $rules = [
            'name' => ['required', 'string', 'max:160'], 'email' => ['sometimes', 'email', 'max:255'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:1024'],
            'removePhoto' => ['sometimes', 'boolean'],
            'dateOfBirth' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'citizenship' => [$hasEmployee ? 'sometimes' : 'nullable', $hasEmployee ? 'required' : 'nullable', 'string', 'size:2'], 'countryCode' => ['nullable', 'string', 'size:2'],
        ];
        foreach (['identityNumber', 'oldIdentityNumber', 'passportNumber', 'taxNumber', 'epfNumber', 'socsoNumber', 'eisNumber'] as $field) {
            $rules[$field] = ['nullable', 'string', 'max:40'];
        }
        foreach (['password', 'passwordHash', 'password_confirmation', 'role', 'role_id', 'active', 'accountBookId', 'userId', 'employee_id', 'employeeNo',
            'employmentStatus', 'basicSalary', 'fixedAllowance', 'branchId', 'managerUserId', 'department', 'jobTitle', 'startDate', 'endDate', 'staffId'] as $field) {
            $rules[$field] = ['prohibited'];
        }
        $data = $request->validate($rules);
        DB::transaction(function () use ($request, $data, $companyId): void {
            $identities = app(UserIdentityProtection::class);
            $identities->lockCompany($companyId);
            $user = $identities->lockUser((string) $request->user()->id);
            $employee = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('userId', $user->id)->lockForUpdate()->first();
            if (array_key_exists('email', $data) && $data['email'] !== $user->email) {
                throw ValidationException::withMessages(['email' => 'Your email address cannot be changed from your profile.']);
            }
            $user->name = $data['name'];
            if ($data['removePhoto'] ?? false) {
                $user->photoData = null;
                $user->photoMimeType = null;
            }
            if ($photo = $request->file('photo')) {
                $user->photoData = base64_encode($photo->getContent());
                $user->photoMimeType = $photo->getMimeType();
            }
            $user->save();
            if ($employee) {
                $personal = Arr::only($data, $this->personalFields());
                foreach ($personal as $field => $value) {
                    $personal[$field] = is_string($value) ? (trim($value) ?: null) : $value;
                }
                foreach (['citizenship', 'countryCode'] as $field) {
                    if (! empty($personal[$field])) {
                        $personal[$field] = mb_strtoupper($personal[$field]);
                    }
                }
                DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $employee->id)->where('userId', $user->id)
                    ->update([...$personal, 'fullName' => $user->name, 'updatedAt' => now()]);
            }
        });

        return redirect()->route('profile.edit')->with('success', 'Your profile has been updated.');
    }

    /** @return list<string> */
    private function personalFields(): array
    {
        return ['dateOfBirth', 'citizenship', 'countryCode', 'identityNumber', 'oldIdentityNumber', 'passportNumber', 'taxNumber', 'epfNumber', 'socsoNumber', 'eisNumber'];
    }
}
