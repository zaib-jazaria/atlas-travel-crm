<?php

namespace App\Http\Controllers;

use App\Services\Hr\ClaimWorkflowService;
use App\Support\RecordAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ClaimController extends Controller
{
    public function __construct(private ClaimWorkflowService $workflow) {}

    public function create(Request $request): InertiaResponse
    {
        return $this->form($request);
    }

    public function edit(Request $request, string $id): InertiaResponse
    {
        return $this->form($request, $this->row($request, $id, true));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->save($request);

        return $this->backToList()->with('success', 'Claim submitted.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->save($request, $this->row($request, $id));

        return $this->backToList()->with('success', 'Claim updated.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $row = $this->row($request, $id);
        abort_unless($row->userId === $request->user()->id, 403, 'Only the employee who submitted this claim can remove it.');
        if (! in_array($row->status, ['PENDING', 'RETURNED'], true) || $row->approvalStep > 0) {
            throw ValidationException::withMessages(['claim' => 'Only an unreviewed or returned claim can be removed.']);
        }
        DB::table('AtlasHrClaim')->where('accountBookId', $row->accountBookId)->where('id', $id)->delete();

        return $this->backToList()->with('success', 'Claim removed.');
    }

    public function decide(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:APPROVED,REJECTED,RETURNED'], 'reason' => ['nullable', 'string', 'max:5000']]);
        $this->workflow->decide($request->attributes->get('atlas.company')->id, $request->user()->id,
            RecordAccess::workflowRole($request), $id, $data['decision'], $data['reason'] ?? null);

        return $this->backToList()->with('success', 'Claim decision saved.');
    }

    public function attachment(Request $request, string $id): BinaryFileResponse
    {
        $row = $this->row($request, $id, true);
        abort_unless($row->attachmentName && $row->attachmentMime && $row->attachmentData, 404);
        $path = tempnam(sys_get_temp_dir(), 'atlas-claim-');
        file_put_contents($path, is_resource($row->attachmentData) ? stream_get_contents($row->attachmentData) : $row->attachmentData);

        return response()->download($path, $row->attachmentName, ['Content-Type' => $row->attachmentMime])->deleteFileAfterSend(true);
    }

    private function form(Request $request, ?object $row = null): InertiaResponse
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $employeeQuery = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('employmentStatus', 'ACTIVE');
        $employeeLocked = ! $this->manager($request);
        if ($employeeLocked) {
            $employeeQuery->where('userId', $request->user()->id);
        }
        $employee = $row ? DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $row->employeeId)->first(['id', 'fullName', 'employeeNo', 'userId', 'managerUserId']) : null;
        $roles = $this->approvalRoles($this->setting($companyId, 'claims-approval'));
        $general = $this->setting($companyId, 'claims-general');
        $customSettings = $this->setting($companyId, 'claims-custom-fields');
        $claim = $row ? collect($row)->except(['attachmentData', 'attachmentMime'])->all() : null;
        if ($claim) {
            $claim['customValues'] = is_string($row->customValues) ? (json_decode($row->customValues, true) ?: []) : ($row->customValues ?: []);
        }

        return Inertia::render('Hr/ClaimForm', [
            'claim' => $claim,
            'employees' => $employeeLocked && $employee
                ? [collect($employee)->only(['id', 'fullName', 'employeeNo'])->all()]
                : $employeeQuery->orderBy('fullName')->orderBy('id')->get(['id', 'fullName', 'employeeNo']),
            'employeeLocked' => $employeeLocked,
            'categories' => collect($general['categories'] ?? [])->filter(fn ($item) => ($item['enabled'] ?? true) !== false)->pluck('name')->values(),
            'mileageCategory' => ($general['mileageEnabled'] ?? false) ? ($general['mileageCategory'] ?? null) : null,
            'customFields' => collect($customSettings['fields'] ?? [])->filter(fn ($item) => ($item['enabled'] ?? true) !== false)
                ->map(fn ($item) => ['name' => (string) ($item['name'] ?? ''), 'type' => (string) ($item['type'] ?? 'text'), 'required' => (bool) ($item['required'] ?? false)])->values(),
            'requiresDecisionReason' => (bool) ($this->setting($companyId, 'claims-approval')['requireReason'] ?? false),
            'canEdit' => ! $row || (in_array('hr.claims.manage', $request->attributes->get('atlas.permissions', ['hr.claims.manage']), true) && $row->status === 'PENDING' && (int) $row->approvalStep === 0
                && ($this->manager($request) || $employee?->userId === $request->user()->id)),
            'canDelete' => $row && $employee?->userId === $request->user()->id,
            'canDecide' => (bool) ($row && $row->status === 'PENDING' && $employee && $employee->userId !== $request->user()->id
                && $this->canDecide($request, $roles[$row->approvalStep] ?? 'ADMIN', $employee->managerUserId)),
        ]);
    }

    private function save(Request $request, ?object $existing = null): void
    {
        $request->validate(['attachment' => ['nullable', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:3072']]);
        $file = $request->file('attachment');
        $attachment = $file ? ['name' => $file->getClientOriginalName(), 'mime' => $file->getMimeType(), 'data' => file_get_contents($file->getRealPath())] : null;
        $this->workflow->save($request->attributes->get('atlas.company')->id, $request->user()->id,
            RecordAccess::workflowRole($request), $request->except('attachment'), $attachment, $existing?->id);
    }

    private function row(Request $request, string $id, bool $review = false): object
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $query = DB::table('AtlasHrClaim as claim')->join('AtlasEmployee as employee', function ($join): void {
            $join->on('employee.id', '=', 'claim.employeeId')->on('employee.accountBookId', '=', 'claim.accountBookId');
        })
            ->where('claim.accountBookId', $companyId)->where('employee.accountBookId', $companyId)->where('claim.id', $id);
        RecordAccess::scope($request, $query, 'AtlasHrClaim', 'claim', $review);

        return $query->select(['claim.*', 'employee.userId'])->selectSub(
            DB::table('User')->select('name')->whereColumn('User.id', 'claim.created_by_id'), 'createdBy',
        )->first() ?? abort(404);
    }

    private function canDecide(Request $request, string $requiredRole, ?string $managerUserId): bool
    {
        $role = RecordAccess::workflowRole($request);

        return in_array($role, ['OWNER', 'ADMIN'], true) || match ($requiredRole) {
            'DIRECT_MANAGER' => $managerUserId === $request->user()->id,
            'OWNER' => $role === 'OWNER',
            default => in_array($role, ['OWNER', 'ADMIN'], true),
        };
    }

    private function manager(Request $request): bool
    {
        return ! RecordAccess::restricted($request);
    }

    private function setting(string $companyId, string $key): array
    {
        $raw = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', $key)->value('data');
        $data = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($data) ? $data : [];
    }

    private function approvalRoles(array $settings): array
    {
        if (($settings['enabled'] ?? true) === false) {
            return [];
        }
        $roles = collect($settings['steps'] ?? [])->pluck('role')->filter(fn ($role) => in_array($role, ['DIRECT_MANAGER', 'ADMIN', 'OWNER'], true))->values()->all();

        return $roles ?: (($settings['secondApproval'] ?? false) ? [($settings['approverRole'] ?? 'ADMIN'), 'OWNER'] : [($settings['approverRole'] ?? 'ADMIN')]);
    }

    private function backToList(): RedirectResponse
    {
        return redirect()->route('resources.index', ['module' => 'hr', 'resource' => 'claims']);
    }
}
