<?php

namespace Tests\Feature\Approvals;

use App\Modules\Approvals\Models\ApprovalTemplate;
use App\Modules\Approvals\Models\ApprovalTemplateVersion;
use App\Modules\Access\SystemRoles;

/**
 * Templates through the API: who may manage them (Q-16: only the owner, Super Admins and Admins), the module switch,
 * tenant isolation, validation, versions, one active template per action and scope, delete only when unused.
 */
class TemplateApiTest extends ApprovalsTestCase
{
    private function body(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Funding over 500k',
            'permission' => 'funding.pay',
            'definition' => ['steps' => [
                ['name' => 'Program Manager', 'approver_user_ids' => [$this->orgUser->id], 'rule' => 'one'],
            ]],
        ], $overrides);
    }

    public function test_guests_get_401_and_the_module_off_or_the_engine_off_answers_404(): void
    {
        $this->getJson('/api/v1/approvals/templates')->assertUnauthorized();

        $this->moduleOff('approvals');
        $this->as($this->orgUser)->getJson('/api/v1/approvals/templates')->assertNotFound()->assertJsonPath('errors.code', 'module_off');
        $this->as($this->orgUser)->getJson('/api/v1/approvals/inbox')->assertNotFound();

        $this->moduleOn('approvals');
        $this->engineOff();
        $this->as($this->orgUser)->getJson('/api/v1/approvals/templates')->assertNotFound();
        $this->assertFalse(\App\Modules\Approvals\ApprovalGate::requires((int) $this->organization->id, 'funding.pay', null, ['amount' => 10]));
    }

    public function test_only_the_owner_super_admins_and_admins_manage_templates(): void
    {
        foreach (['editor', 'viewer', 'internal_reviewer'] as $role) {
            $person = $this->member($role);
            $this->as($person)->getJson('/api/v1/approvals/templates')->assertForbidden();
            $this->as($person)->postJson('/api/v1/approvals/templates', $this->body())->assertForbidden();
            // Everyone on the team still has the inbox and their own requests
            $this->as($person)->getJson('/api/v1/approvals/inbox')->assertOk();
            $this->as($person)->getJson('/api/v1/approvals/requests')->assertOk();
        }
        $this->as($this->member('super_admin'))->getJson('/api/v1/approvals/templates')->assertOk();
        $this->as($this->admin())->postJson('/api/v1/approvals/templates', $this->body())->assertCreated();
        $this->as($this->orgUser)->getJson('/api/v1/approvals/options')->assertOk()
            ->assertJsonPath('data.permissions.0.key', 'programs.view')
            ->assertJsonFragment(['key' => 'funding.pay', 'connected' => true]);

        // A custom role with approvals.view reads, but cannot create
        $reader = $this->holder($this->customRole(['approvals.view' => 'organization'], 'Approvals reader'));
        $this->as($reader)->getJson('/api/v1/approvals/templates')->assertOk();
        $this->as($reader)->postJson('/api/v1/approvals/templates', $this->body())->assertForbidden();

        // The system roles per Q-16
        foreach (['approvals.view', 'approvals.create', 'approvals.edit', 'approvals.delete'] as $permission) {
            $this->assertArrayHasKey($permission, SystemRoles::all()[SystemRoles::ADMIN]['permissions']);
            $this->assertArrayNotHasKey($permission, SystemRoles::all()[SystemRoles::EDITOR]['permissions']);
            $this->assertArrayNotHasKey($permission, SystemRoles::all()[SystemRoles::VIEWER]['permissions']);
        }
    }

    public function test_create_change_version_activate_deactivate_and_delete(): void
    {
        $id = $this->as($this->orgUser)->postJson('/api/v1/approvals/templates', $this->body(['program_id' => $this->program->id]))->assertCreated()
            ->assertJsonPath('data.status', 'inactive')->assertJsonPath('data.version', 1)->assertJsonPath('data.scope', 'program')
            ->assertJsonPath('data.definition.prevent_self_approval', true)->assertJsonPath('data.definition.flow', 'sequential')
            ->json('data.id');
        $created = $this->audit('approval_template_created')[0]['changes_array'];
        $this->assertSame('funding.pay', $created['permission']['new']);

        // A name change keeps the version; a definition change makes version 2
        $this->as($this->orgUser)->patchJson("/api/v1/approvals/templates/{$id}", ['name' => 'Big releases'])->assertOk()->assertJsonPath('data.version', 1);
        $this->as($this->orgUser)->patchJson("/api/v1/approvals/templates/{$id}", ['definition' => ['steps' => [
            ['name' => 'Program Manager', 'approver_user_ids' => [$this->orgUser->id]],
            ['name' => 'Finance', 'approver_user_ids' => [$this->orgUser->id], 'rule' => 'all', 'due_hours' => 48, 'reminder_hours' => 24],
        ]]])->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.definition.steps.1.due_hours', 48);
        $updated = $this->audit('approval_template_updated');
        $this->assertSame(['old' => 'Funding over 500k', 'new' => 'Big releases'], $updated[0]['changes_array']['name']);
        $this->assertSame(['old' => 1, 'new' => 2], $updated[1]['changes_array']['version']);
        $this->as($this->orgUser)->getJson("/api/v1/approvals/templates/{$id}/versions")->assertOk()
            ->assertJsonCount(2, 'data.items')->assertJsonPath('data.items.0.version', 2)->assertJsonPath('data.items.0.current', true);

        $this->as($this->orgUser)->postJson("/api/v1/approvals/templates/{$id}/activate")->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertCount(1, $this->audit('approval_template_activated'));
        // A second active template for the same action and program is refused; the organization-wide one is fine
        $second = $this->as($this->orgUser)->postJson('/api/v1/approvals/templates', $this->body(['program_id' => $this->program->id]))->json('data.id');
        $this->as($this->orgUser)->postJson("/api/v1/approvals/templates/{$second}/activate")->assertStatus(422)->assertJsonPath('errors.code', 'template_conflict');
        $wide = $this->as($this->orgUser)->postJson('/api/v1/approvals/templates', $this->body(['status' => 'active']))->assertCreated()->json('data.id');
        $this->assertSame($id, app(\App\Modules\Approvals\Services\Engine::class)->templateFor((int) $this->organization->id, 'funding.pay', (int) $this->program->id)->id, 'the program\'s own wins');
        $this->assertSame($wide, app(\App\Modules\Approvals\Services\Engine::class)->templateFor((int) $this->organization->id, 'funding.pay', null)->id);

        $this->as($this->orgUser)->postJson("/api/v1/approvals/templates/{$id}/deactivate")->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->as($this->orgUser)->getJson('/api/v1/approvals/templates?status=active')->assertOk()->assertJsonCount(1, 'data.items');

        $this->as($this->orgUser)->deleteJson("/api/v1/approvals/templates/{$id}")->assertOk();
        $this->assertSoftDeleted('approval_templates', ['id' => $id]);
        $this->assertSame(2, ApprovalTemplateVersion::where('approval_template_id', $id)->count(), 'versions stay as history');
        $this->assertCount(1, $this->audit('approval_template_deleted'));
        $this->as($this->orgUser)->getJson("/api/v1/approvals/templates/{$id}")->assertNotFound();
    }

    public function test_a_template_with_open_requests_cannot_be_deleted(): void
    {
        $template = $this->template([$this->step(['approver_user_ids' => [$this->member('viewer')->id]])]);
        $this->submit($this->member('editor'));
        $this->as($this->orgUser)->deleteJson("/api/v1/approvals/templates/{$template->id}")->assertStatus(422)->assertJsonPath('errors.code', 'template_in_use');
        $this->as($this->orgUser)->postJson("/api/v1/approvals/templates/{$template->id}/deactivate")->assertOk();
    }

    public function test_validation(): void
    {
        $other = $this->otherOrganization();
        $stranger = $this->member('viewer', 'active', $other[1]);
        $pending = $this->member('viewer', 'pending');
        $cases = [
            [['permission' => 'nope.view'], 'permission'],
            [['permission' => 'approvals.edit'], 'permission'],
            [['program_id' => $other[2]->id], 'program_id'],
            [['definition' => ['steps' => []]], 'definition.steps'],
            [['definition' => ['steps' => [['name' => '', 'approver_user_ids' => [$this->orgUser->id]]]]], 'definition.steps.0.name'],
            [['definition' => ['steps' => [['name' => 'A']]]], 'definition.steps.0.approver_role_ids'],
            [['definition' => ['steps' => [['name' => 'A', 'approver_user_ids' => [$stranger->id]]]]], 'definition.steps.0.approver_user_ids'],
            [['definition' => ['steps' => [['name' => 'A', 'approver_user_ids' => [$pending->id]]]]], 'definition.steps.0.approver_user_ids'],
            [['definition' => ['steps' => [['name' => 'A', 'approver_role_ids' => [999999]]]]], 'definition.steps.0.approver_role_ids'],
            [['definition' => ['steps' => [['name' => 'A', 'approver_user_ids' => [$this->orgUser->id], 'rule' => 'quorum', 'quorum' => 1]]]], 'definition.steps.0.quorum'],
            [['definition' => ['steps' => [['name' => 'A', 'approver_user_ids' => [$this->orgUser->id], 'rule' => 'quorum', 'quorum' => 3]]]], 'definition.steps.0.quorum'],
            [['definition' => ['steps' => [['name' => 'A', 'approver_user_ids' => [$this->orgUser->id], 'conditions' => [['field' => 'amount', 'operator' => 'gt', 'value' => 'big']]]]]], 'definition.steps.0.conditions.0.value'],
            [['definition' => ['steps' => [['name' => 'A', 'approver_user_ids' => [$this->orgUser->id], 'conditions' => [['field' => 'Amount!', 'operator' => 'zz', 'value' => 1]]]]]], 'definition.steps.0.conditions.0.field'],
            [['definition' => ['steps' => [['name' => 'A', 'approver_user_ids' => [$this->orgUser->id], 'escalate_after_hours' => 24]]]], 'definition.steps.0.escalate_to_user_id'],
            [['definition' => ['steps' => [['name' => 'A', 'approver_user_ids' => [$this->orgUser->id], 'due_hours' => 0]]]], 'definition.steps.0.due_hours'],
            // funding.pay's adapter lets approvers edit nothing
            [['definition' => ['steps' => [['name' => 'A', 'approver_user_ids' => [$this->orgUser->id], 'can_edit' => true, 'editable_fields' => ['amount']]]]], 'definition.steps.0.editable_fields'],
            [['definition' => ['steps' => [['name' => 'A', 'approver_user_ids' => [$this->orgUser->id]]], 'flow' => 'zigzag']], 'definition.flow'],
        ];
        foreach ($cases as [$overrides, $field]) {
            $this->as($this->orgUser)->postJson('/api/v1/approvals/templates', $this->body($overrides))
                ->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->assertSame(0, ApprovalTemplate::count());
    }

    public function test_another_organizations_template_is_not_found(): void
    {
        [$owner, $organization] = $this->otherOrganization();
        $this->moduleOn('approvals', $organization);
        $theirs = app(\App\Modules\Approvals\Services\TemplateService::class)->create($owner, (int) $organization->id, $this->body(['definition' => ['steps' => [
            ['name' => 'A', 'approver_user_ids' => [$owner->id]],
        ]]]));
        foreach (['getJson' => "/api/v1/approvals/templates/{$theirs->id}", 'patchJson' => "/api/v1/approvals/templates/{$theirs->id}",
            'deleteJson' => "/api/v1/approvals/templates/{$theirs->id}"] as $method => $url) {
            $this->as($this->orgUser)->{$method}($url, ['name' => 'x'])->assertNotFound();
        }
        $this->as($this->orgUser)->postJson("/api/v1/approvals/templates/{$theirs->id}/activate")->assertNotFound();
        $this->as($this->orgUser)->getJson('/api/v1/approvals/templates')->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_options_list_roles_members_and_programs_of_the_organization_only(): void
    {
        $role = $this->customRole(['funding.view' => 'organization'], 'Finance Manager');
        $member = $this->member('editor');
        [$owner] = $this->otherOrganization();
        $data = $this->as($this->orgUser)->getJson('/api/v1/approvals/options')->assertOk()->json('data');
        $this->assertContains($role->id, array_column($data['roles'], 'id'));
        $this->assertContains($member->id, array_column($data['members'], 'id'));
        $this->assertNotContains($owner->id, array_column($data['members'], 'id'));
        $this->assertContains($this->program->id, array_column($data['programs'], 'id'));
        $this->assertSame(['eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'in', 'not_in'], $data['operators']);
        $this->assertNotContains('approvals.view', array_column($data['permissions'], 'key'));
    }
}
