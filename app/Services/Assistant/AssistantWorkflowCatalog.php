<?php

namespace App\Services\Assistant;

final class AssistantWorkflowCatalog
{
    /** @return array{version: string, workflows: list<array<string, mixed>>} */
    public function forActor(AssistantActor $actor): array
    {
        $workflows = collect(config('assistant_workflows.workflows', []))
            ->filter(fn (array $workflow): bool => $actor->allowsPermission($workflow['permission']))
            ->map(function (array $workflow, string $key) use ($actor): array {
                $writePermission = $workflow['write_permission'] ?? null;
                if (is_string($writePermission) && $actor->allowsPermission($writePermission)) {
                    $workflow['status'] = $workflow['write_status'] ?? $workflow['status'];
                    $workflow['actions'] = [...($workflow['actions'] ?? []), ...($workflow['write_actions'] ?? [])];
                }
                unset($workflow['write_permission'], $workflow['write_status'], $workflow['write_actions']);

                return ['key' => $key, ...$workflow];
            })
            ->values()
            ->all();

        return ['version' => (string) config('assistant_workflows.version'), 'workflows' => $workflows];
    }

    public function instructionsFor(AssistantActor $actor): string
    {
        return collect($this->forActor($actor)['workflows'])
            ->map(fn (array $workflow): string => '- '.$workflow['label'].': '.$this->statusDescription($workflow['status']).
                (! empty($workflow['actions']) ? ' Supported actions: '.implode(', ', $workflow['actions']).'.' : ''))
            ->implode("\n");
    }

    private function statusDescription(string $status): string
    {
        return match ($status) {
            'implemented' => 'can be prepared through the existing MyAtlas workflow and requires proposal review',
            'implemented_with_approval' => 'can be prepared but requires review and the existing MyAtlas approval path',
            'read_only' => 'the agent can search permitted live records; changes remain on the MyAtlas page',
            'portal_workflow' => 'customer acceptance happens through the existing customer portal',
            'partial_approval_required' => 'period and line preparation exist; full payroll review, approval, release and payslip steps are not yet connected to the agent',
            'policy_audit_required' => 'not offered until the company overtime policy and approval workflow are confirmed in MyAtlas settings',
            default => 'available in the MyAtlas module, but not yet connected to the assistant; use the module page to complete it',
        };
    }
}
