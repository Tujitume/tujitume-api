<?php

namespace App\Modules\Approvals\Services;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Catalog;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Approvals\Models\ApprovalTemplate;
use App\Modules\Approvals\Models\ApprovalTemplateVersion;
use App\Modules\Approvals\Support\Definition;
use Illuminate\Support\Facades\DB;

/**
 * Templates: create, change (a changed definition is a new version; requests keep theirs), activate, deactivate,
 * delete. One active template per action and scope (the organization, or one program). Every change is audited.
 */
final class TemplateService
{
    /** Modules whose actions are never approved through templates (they manage the engine and access itself) */
    public const NOT_APPROVABLE = ['approvals', 'roles', 'team', 'delegation', 'audit'];

    public function create(User $by, int $organizationId, array $data): ApprovalTemplate
    {
        $permission = $this->permission((string) ($data['permission'] ?? ''));
        $programId = $this->program($organizationId, $data['program_id'] ?? null);
        $definition = Definition::normalize($organizationId, $permission, (array) ($data['definition'] ?? []));
        $activate = ($data['status'] ?? ApprovalTemplate::INACTIVE) === ApprovalTemplate::ACTIVE;
        if ($activate) {
            $this->assertNoConflict($organizationId, $permission, $programId, null);
        }

        return DB::transaction(function () use ($by, $organizationId, $data, $permission, $programId, $definition, $activate) {
            $template = ApprovalTemplate::create([
                'organization_id' => $organizationId,
                'name' => trim((string) $data['name']),
                'description' => isset($data['description']) ? trim((string) $data['description']) : null,
                'permission' => $permission,
                'program_id' => $programId,
                'status' => $activate ? ApprovalTemplate::ACTIVE : ApprovalTemplate::INACTIVE,
                'current_version' => 1,
                'created_by' => $by->id,
                'updated_by' => $by->id,
            ]);
            $this->saveVersion($template, 1, $definition, $by);
            AccessAudit::log($organizationId, $by, 'approval_template_created', 'approval_template', $template->id, $template->name, [
                'permission' => ['old' => null, 'new' => $permission],
                'program_id' => ['old' => null, 'new' => $programId],
                'status' => ['old' => null, 'new' => $template->status],
                'version' => ['old' => null, 'new' => 1],
                'steps' => ['old' => null, 'new' => $this->stepsSummary($definition)],
            ]);

            return $template;
        });
    }

    public function update(User $by, ApprovalTemplate $template, array $data): ApprovalTemplate
    {
        $organizationId = (int) $template->organization_id;
        $old = $this->facts($template);
        $permission = array_key_exists('permission', $data) ? $this->permission((string) $data['permission']) : $template->permission;
        $programId = array_key_exists('program_id', $data) ? $this->program($organizationId, $data['program_id']) : $template->program_id;
        $current = (array) ($template->currentVersion()?->definition ?? []);
        $definition = array_key_exists('definition', $data) ? Definition::normalize($organizationId, $permission, (array) $data['definition']) : null;
        if ($definition === null && $permission !== $template->permission && $current) {
            $definition = Definition::normalize($organizationId, $permission, $current); // the editable fields follow the action
        }
        if ($template->isActive() && ($permission !== $template->permission || $programId !== $template->program_id)) {
            $this->assertNoConflict($organizationId, $permission, $programId, (int) $template->id);
        }

        return DB::transaction(function () use ($by, $template, $data, $permission, $programId, $definition, $current, $old, $organizationId) {
            $template->fill([
                'name' => array_key_exists('name', $data) ? trim((string) $data['name']) : $template->name,
                'description' => array_key_exists('description', $data) ? (trim((string) $data['description']) ?: null) : $template->description,
                'permission' => $permission,
                'program_id' => $programId,
                'updated_by' => $by->id,
            ]);
            if ($definition !== null && json_encode($definition) !== json_encode($current)) {
                $template->current_version = (int) $template->versions()->max('version') + 1;
                $this->saveVersion($template, $template->current_version, $definition, $by);
            }
            $template->save();
            $changes = AccessAudit::diff($old, $this->facts($template));
            if ($definition !== null && isset($changes['version'])) {
                $changes['steps'] = ['old' => $this->stepsSummary($current), 'new' => $this->stepsSummary($definition)];
            }
            if ($changes) {
                AccessAudit::log($organizationId, $by, 'approval_template_updated', 'approval_template', $template->id, $template->name, $changes);
            }

            return $template->fresh();
        });
    }

    public function activate(User $by, ApprovalTemplate $template): ApprovalTemplate
    {
        if ($template->isActive()) {
            return $template;
        }
        $this->assertNoConflict((int) $template->organization_id, $template->permission, $template->program_id, (int) $template->id);

        return $this->setStatus($by, $template, ApprovalTemplate::ACTIVE, 'approval_template_activated');
    }

    public function deactivate(User $by, ApprovalTemplate $template): ApprovalTemplate
    {
        if (! $template->isActive()) {
            return $template;
        }

        return $this->setStatus($by, $template, ApprovalTemplate::INACTIVE, 'approval_template_deactivated');
    }

    public function delete(User $by, ApprovalTemplate $template): void
    {
        $open = ApprovalRequest::where('approval_template_id', $template->id)->whereIn('status', ApprovalRequest::OPEN)->count();
        if ($open > 0) {
            throw new AccessRefused("{$open} request(s) on this template are still open. Wait for them, or deactivate the template instead.", 'template_in_use', 422, ['open_requests' => $open]);
        }
        DB::transaction(function () use ($by, $template) {
            $old = $template->status;
            $template->update(['status' => ApprovalTemplate::INACTIVE, 'updated_by' => $by->id]);
            $template->delete();
            AccessAudit::log((int) $template->organization_id, $by, 'approval_template_deleted', 'approval_template', $template->id, $template->name, [
                'status' => ['old' => $old, 'new' => 'deleted'],
                'permission' => ['old' => $template->permission, 'new' => null],
            ]);
        });
    }

    private function setStatus(User $by, ApprovalTemplate $template, string $status, string $action): ApprovalTemplate
    {
        return DB::transaction(function () use ($by, $template, $status, $action) {
            $old = $template->status;
            $template->update(['status' => $status, 'updated_by' => $by->id]);
            AccessAudit::log((int) $template->organization_id, $by, $action, 'approval_template', $template->id, $template->name, [
                'status' => ['old' => $old, 'new' => $status],
            ]);

            return $template->fresh();
        });
    }

    private function saveVersion(ApprovalTemplate $template, int $version, array $definition, User $by): void
    {
        ApprovalTemplateVersion::create([
            'approval_template_id' => $template->id, 'version' => $version, 'definition' => $definition,
            'created_by' => $by->id, 'created_at' => now(),
        ]);
    }

    private function permission(string $permission): string
    {
        if (! Catalog::exists($permission) || in_array(Catalog::moduleOf($permission), self::NOT_APPROVABLE, true)) {
            $message = 'Choose an action from the permission catalog (for example funding.pay).';
            throw new AccessRefused($message, 'invalid', 422, ['errors' => ['permission' => [$message]]]);
        }

        return $permission;
    }

    private function program(int $organizationId, $programId): ?int
    {
        if ($programId === null || $programId === '') {
            return null;
        }
        $program = is_numeric($programId) ? Program::find((int) $programId) : null;
        if (! $program || $program->organizationId() !== $organizationId) {
            $message = 'This program is not one of your organization\'s programs.';
            throw new AccessRefused($message, 'invalid', 422, ['errors' => ['program_id' => [$message]]]);
        }

        return (int) $program->id;
    }

    private function assertNoConflict(int $organizationId, string $permission, ?int $programId, ?int $exceptId): void
    {
        $other = ApprovalTemplate::where('organization_id', $organizationId)->where('permission', $permission)->where('status', ApprovalTemplate::ACTIVE)
            ->when($programId === null, fn ($q) => $q->whereNull('program_id'), fn ($q) => $q->where('program_id', $programId))
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->first();
        if ($other) {
            throw new AccessRefused("The template “{$other->name}” is already active for this action here. Deactivate it first.", 'template_conflict', 422, ['template_id' => (int) $other->id]);
        }
    }

    private function facts(ApprovalTemplate $template): array
    {
        return [
            'name' => $template->name, 'description' => $template->description, 'permission' => $template->permission,
            'program_id' => $template->program_id, 'version' => (int) $template->current_version,
        ];
    }

    /** "1. Program Manager (one) → 2. Finance (quorum 2)" for the audit entry */
    private function stepsSummary(array $definition): string
    {
        $parts = [];
        foreach (array_values((array) ($definition['steps'] ?? [])) as $i => $step) {
            $rule = ($step['rule'] ?? 'one') === 'quorum' ? 'quorum '.($step['quorum'] ?? '') : ($step['rule'] ?? 'one');
            $parts[] = ($i + 1).'. '.($step['name'] ?? '').' ('.$rule.')';
        }

        return \Illuminate\Support\Str::limit(implode(' → ', $parts), 900);
    }
}
