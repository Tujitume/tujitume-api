<?php

namespace Tests\Feature\Access;

use App\Modules\Access\AccessEngine;
use App\Modules\Access\RouteMap;
use App\Modules\Access\SystemRoles;

/**
 * Phase 10A: routes that configure or copy something moved to the new configure and duplicate actions. Each answers by
 * the new permission: a custom role holding only the old one is refused, one holding the new one gets through. The
 * system roles answer exactly as before (RouteRegressionTest).
 */
class ConfigureDuplicateRoutesTest extends AccessTestCase
{
    private const MOVED = [
        'POST api/v1/programs/{program}/duplicate' => ['programs.create', 'programs.duplicate'],
        'POST api/v1/programs/programs/{program}/duplicate' => ['programs.create', 'programs.duplicate'],
        'POST api/v1/access/roles/{role}/clone' => ['roles.create', 'roles.duplicate'],
        'POST api/v1/surveys/{survey}/duplicate' => ['surveys.create', 'surveys.duplicate'],
        'POST api/v1/programs/rounds/{round}/configuration-steps' => ['rounds.edit', 'rounds.configure'],
        'POST api/v1/programs/questions/import/google-form' => ['rounds.edit', 'rounds.configure'],
        'PUT api/v1/calendar/rounds/{round}/activity' => ['rounds.edit', 'rounds.configure'],
        'PATCH api/v1/programs/{program}/email-templates/language' => ['programs.edit', 'programs.configure'],
        'PATCH api/v1/programs/{program}/email-templates/{event}' => ['programs.edit', 'programs.configure'],
        'DELETE api/v1/programs/{program}/email-templates/{event}' => ['programs.edit', 'programs.configure'],
        'POST api/v1/programs/applications/{application}/planning-mode' => ['funding.edit', 'funding.configure'],
    ];

    /** A member whose only access is this custom role (base role: a Viewer, who holds every *.view) */
    private function holder(array $permissions, string $name)
    {
        $person = $this->member('viewer');
        $this->give($person, $this->customRole($permissions, $name));

        return $person->fresh();
    }

    public function test_each_moved_route_names_its_new_permission_and_the_system_roles_hold_it_as_before(): void
    {
        foreach (self::MOVED as $route => [$old, $new]) {
            $this->assertSame($new, RouteMap::all()[$route] ?? null, $route);
        }
        $people = ['editor' => $this->member('editor'), 'viewer' => $this->member('viewer'), 'coach' => $this->member('internal_reviewer'), 'admin' => $this->admin()];
        foreach (self::MOVED as $route => [$old, $new]) {
            foreach ($people as $label => $person) {
                AccessEngine::forgetMemo();
                $this->assertSame(AccessEngine::holds($person, $old), AccessEngine::holds($person, $new), "{$label}: {$old} vs {$new}");
            }
        }
    }

    public function test_duplicating_a_program_needs_programs_duplicate(): void
    {
        $old = $this->holder(['programs.view' => 'organization', 'programs.create' => 'organization'], 'Creator');
        $new = $this->holder(['programs.view' => 'organization', 'programs.duplicate' => 'organization'], 'Copier');

        $this->as($old)->postJson("/api/v1/programs/{$this->program->id}/duplicate")->assertForbidden();
        $this->as($old)->postJson("/api/v1/programs/programs/{$this->program->id}/duplicate")->assertForbidden();
        $this->assertNotSame(403, $this->as($new)->postJson("/api/v1/programs/{$this->program->id}/duplicate")->status());
        $this->assertNotSame(403, $this->as($new)->postJson("/api/v1/programs/programs/{$this->program->id}/duplicate")->status());
    }

    public function test_cloning_a_role_needs_roles_duplicate(): void
    {
        $source = $this->customRole(['programs.view' => 'organization'], 'Reader');
        $old = $this->holder(['roles.view' => 'organization', 'roles.create' => 'organization'], 'Role Maker');
        $new = $this->holder(['roles.view' => 'organization', 'roles.duplicate' => 'organization'], 'Role Copier');

        $this->as($old)->postJson("/api/v1/access/roles/{$source->id}/clone")->assertForbidden();
        $this->as($new)->postJson("/api/v1/access/roles/{$source->id}/clone")->assertCreated()->assertJsonPath('data.name', 'Copy of Reader');
        // Creating a role from scratch still needs roles.create
        $this->as($new)->postJson('/api/v1/access/roles', ['name' => 'Blank', 'permissions' => ['programs.view' => 'organization']])->assertForbidden();
        $this->as($this->member('editor'))->postJson("/api/v1/access/roles/{$source->id}/clone")->assertForbidden();
        $this->as($this->orgUser)->postJson("/api/v1/access/roles/{$this->systemRole(SystemRoles::VIEWER)->id}/clone")->assertCreated();
    }

    public function test_duplicating_a_survey_needs_surveys_duplicate(): void
    {
        $this->moduleOn('surveys');
        $survey = $this->as($this->orgUser)->postJson('/api/v1/surveys', ['title' => 'Exit survey', 'program_id' => $this->program->id])->assertCreated()->json('data.id');
        $old = $this->holder(['surveys.view' => 'organization', 'surveys.create' => 'organization'], 'Survey Maker');
        $new = $this->holder(['surveys.view' => 'organization', 'surveys.duplicate' => 'organization'], 'Survey Copier');

        $this->as($old)->postJson("/api/v1/surveys/{$survey}/duplicate", ['title' => 'Copy'])->assertForbidden();
        $this->as($new)->postJson("/api/v1/surveys/{$survey}/duplicate", ['title' => 'Copy'])->assertCreated()->assertJsonPath('data.title', 'Copy');
        $this->as($this->member('editor'))->postJson("/api/v1/surveys/{$survey}/duplicate", ['title' => 'Editor copy'])->assertCreated();
        $this->as($this->member('viewer'))->postJson("/api/v1/surveys/{$survey}/duplicate", ['title' => 'No'])->assertForbidden();
    }

    public function test_round_configuration_needs_rounds_configure(): void
    {
        $this->moduleOn('calendar');
        $old = $this->holder(['rounds.view' => 'organization', 'rounds.edit' => 'organization'], 'Round Editor');
        $new = $this->holder(['rounds.view' => 'organization', 'rounds.configure' => 'organization'], 'Round Setup');

        $this->as($old)->postJson("/api/v1/programs/rounds/{$this->round->id}/configuration-steps", ['step' => 'details'])->assertForbidden();
        $this->as($old)->postJson('/api/v1/programs/questions/import/google-form', [])->assertForbidden();
        $this->as($old)->putJson("/api/v1/calendar/rounds/{$this->round->id}/activity", ['activity_type' => 'interview'])->assertForbidden();

        $this->assertNotSame(403, $this->as($new)->postJson("/api/v1/programs/rounds/{$this->round->id}/configuration-steps", ['step' => 'details'])->status());
        $this->assertNotSame(403, $this->as($new)->postJson('/api/v1/programs/questions/import/google-form', [])->status());
        $this->as($new)->putJson("/api/v1/calendar/rounds/{$this->round->id}/activity", ['activity_type' => 'interview'])->assertOk()
            ->assertJsonPath('data.activity_type', 'interview');
    }

    public function test_email_templates_and_language_need_programs_configure(): void
    {
        // The controller also keeps its "program creator" check (Q-08 b): each holder works on a program they created
        $old = $this->holder(['programs.view' => 'organization', 'programs.edit' => 'organization'], 'Program Editor');
        $new = $this->holder(['programs.view' => 'organization', 'programs.configure' => 'organization'], 'Program Setup');
        $theirs = fn ($user) => \App\Models\Programs\Program::factory()->create(['user_id' => $user->id, 'organization_id' => $this->organization->id, 'status' => 'draft']);
        $oldBase = '/api/v1/programs/'.$theirs($old)->id.'/email-templates';
        $newBase = '/api/v1/programs/'.$theirs($new)->id.'/email-templates';

        $this->as($old)->patchJson("{$oldBase}/language", ['locale' => 'sw'])->assertForbidden();
        $this->as($old)->patchJson("{$oldBase}/application.rejected", ['subject' => 'Hi', 'body_html' => '<p>Hi</p>'])->assertForbidden();
        $this->as($old)->deleteJson("{$oldBase}/application.rejected")->assertForbidden();
        // Reading them still needs programs.view only
        $this->as($old)->getJson($oldBase)->assertOk();

        $this->as($new)->patchJson("{$newBase}/language", ['locale' => 'sw'])->assertOk();
        $this->as($new)->patchJson("{$newBase}/application.rejected", ['subject' => 'Hi', 'body_html' => '<p>Hi</p>'])->assertOk();
        $this->as($new)->deleteJson("{$newBase}/application.rejected")->assertOk();
        // As before: an Editor passes the route check but stays "creator only" in the controller; a Super Admin does not
        $this->as($this->member('editor'))->patchJson("/api/v1/programs/{$this->program->id}/email-templates/language", ['locale' => 'en'])->assertStatus(403);
        $this->as($this->member('super_admin'))->patchJson("/api/v1/programs/{$this->program->id}/email-templates/language", ['locale' => 'en'])->assertOk();
    }

    public function test_the_planning_mode_needs_funding_configure(): void
    {
        $old = $this->holder(['funding.view' => 'organization', 'funding.edit' => 'organization'], 'Funding Editor');
        $new = $this->holder(['funding.view' => 'organization', 'funding.configure' => 'organization'], 'Funding Setup');

        $this->as($old)->postJson("/api/v1/programs/applications/{$this->application->id}/planning-mode", ['planning_mode' => 'hybrid'])->assertForbidden();
        $this->as($new)->postJson("/api/v1/programs/applications/{$this->application->id}/planning-mode", ['planning_mode' => 'hybrid'])->assertOk();
        $this->assertSame('hybrid', $this->application->fresh()->planning_mode);
    }
}
