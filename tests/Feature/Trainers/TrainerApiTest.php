<?php

namespace Tests\Feature\Trainers;

use App\Modules\Access\SystemRoles;
use App\Modules\Trainers\Models\Trainer;
use App\Modules\Trainers\Models\TrainerAssignment;
use App\Modules\Trainers\Support\TrainerDirectory;

/**
 * Staff side of the trainers module: the switch, permissions (Q-16), tenant isolation, adding internal and external
 * trainers, the profile, filters, removal and export, with their audit entries and notices.
 */
class TrainerApiTest extends TrainersTestCase
{
    public function test_guests_get_401_and_the_module_off_or_the_engine_off_answers_404(): void
    {
        $this->getJson('/api/v1/trainers')->assertUnauthorized();

        $this->as($this->orgUser)->getJson('/api/v1/trainers')->assertOk();

        $this->moduleOff('trainers');
        $this->as($this->orgUser)->getJson('/api/v1/trainers')->assertNotFound()->assertJsonPath('errors.code', 'module_off');
        $this->as($this->orgUser)->getJson('/api/v1/my/trainer')->assertNotFound();

        $this->moduleOn('trainers');
        $this->engineOff();
        $this->as($this->orgUser)->getJson('/api/v1/trainers')->assertNotFound();
    }

    public function test_the_owner_adds_an_internal_trainer_with_profile_and_topics(): void
    {
        $member = $this->member('editor');
        $response = $this->as($this->orgUser)->postJson('/api/v1/trainers', [
            'kind' => 'internal', 'user_id' => $member->id, 'headline' => 'Agribusiness coach', 'bio' => 'Ten years in dairy value chains.',
            'timezone' => 'Africa/Nairobi', 'expertise' => ['Dairy', 'Finance', 'dairy'], 'topics' => ['Record keeping'],
        ])->assertCreated();

        $response->assertJsonPath('data.kind', 'internal')->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.expertise', ['Dairy', 'Finance'])->assertJsonPath('data.topics', ['Record keeping'])
            ->assertJsonPath('data.timezone', 'Africa/Nairobi');
        $this->assertSame(['old' => null, 'new' => 'internal'], $this->auditChanges('trainer_added')['kind']);
        $this->assertDatabaseHas('notifications', ['receiver_id' => $member->id, 'link' => 'dashboard.programOrg.myTrainerWork']);
        $this->assertTrue(TrainerDirectory::isTrainer((int) $member->id, (int) $this->organization->id));
        $this->assertSame([(int) $member->id], TrainerDirectory::trainersOf((int) $this->organization->id)->pluck('user_id')->all());

        // The same person again
        $this->as($this->orgUser)->postJson('/api/v1/trainers', ['kind' => 'internal', 'user_id' => $member->id])
            ->assertStatus(422)->assertJsonPath('errors.code', 'already_trainer');
    }

    public function test_internal_trainers_are_active_team_members_and_external_ones_linked_providers(): void
    {
        $outsider = \App\Models\Auth\User::factory()->create(['user_type_id' => 4]);
        $this->as($this->orgUser)->postJson('/api/v1/trainers', ['kind' => 'internal', 'user_id' => $outsider->id])
            ->assertStatus(422)->assertJsonPath('errors.code', 'not_a_member');
        $ended = $this->member('viewer', 'revoked');
        $this->as($this->orgUser)->postJson('/api/v1/trainers', ['kind' => 'internal', 'user_id' => $ended->id])
            ->assertStatus(422)->assertJsonPath('errors.code', 'not_a_member');

        $unlinked = $this->provider(false);
        $this->as($this->orgUser)->postJson('/api/v1/trainers', ['kind' => 'external', 'user_id' => $unlinked->id])
            ->assertStatus(422)->assertJsonPath('errors.code', 'not_a_provider');
        $this->as($this->orgUser)->postJson('/api/v1/trainers', ['kind' => 'external', 'user_id' => $this->applicantUser->id])
            ->assertStatus(422)->assertJsonPath('errors.code', 'not_a_provider');

        $provider = $this->provider();
        $this->as($this->orgUser)->postJson('/api/v1/trainers', ['kind' => 'external', 'user_id' => $provider->id])
            ->assertCreated()->assertJsonPath('data.kind', 'external');
        $this->assertDatabaseHas('notifications', ['receiver_id' => $provider->id, 'link' => 'dashboard.serviceProvider.trainerWork']);

        // Candidates: people who can still be added
        $member = $this->member('viewer');
        $ids = collect($this->as($this->orgUser)->getJson('/api/v1/trainers/candidates?kind=internal')->assertOk()->json('data.items'))->pluck('id')->all();
        $this->assertContains((int) $member->id, $ids);
        $this->assertNotContains((int) $ended->id, $ids);
        $external = collect($this->as($this->orgUser)->getJson('/api/v1/trainers/candidates?kind=external')->assertOk()->json('data.items'))->pluck('id')->all();
        $this->assertSame([], $external, 'the only linked provider is already a trainer');
    }

    public function test_system_roles_follow_q16_and_the_providers_permissions(): void
    {
        $trainer = $this->externalTrainer();
        $viewer = $this->member('viewer');
        $editor = $this->member('editor');
        $coach = $this->member('internal_reviewer');
        $superAdmin = $this->member('super_admin');
        $admin = $this->admin();

        foreach ([$viewer, $editor, $superAdmin, $admin] as $person) {
            $this->as($person)->getJson('/api/v1/trainers')->assertOk();
            $this->as($person)->getJson("/api/v1/trainers/{$trainer->id}")->assertOk();
        }
        // Viewers and Editors hold providers.view only: no changes, no contracts (a Business Coach gets nothing, D-054)
        foreach ([$viewer, $editor, $coach] as $person) {
            $this->as($person)->patchJson("/api/v1/trainers/{$trainer->id}", ['headline' => 'x'])->assertForbidden();
            $this->as($person)->getJson("/api/v1/trainers/{$trainer->id}/contracts")->assertForbidden();
            $this->as($person)->postJson('/api/v1/trainers/invite', ['email' => 'a@example.com'])->assertForbidden();
            $this->as($person)->deleteJson("/api/v1/trainers/{$trainer->id}")->assertForbidden();
        }
        foreach ([$superAdmin, $admin] as $person) {
            $this->as($person)->patchJson("/api/v1/trainers/{$trainer->id}", ['headline' => 'Lead trainer'])->assertOk();
            $this->as($person)->getJson("/api/v1/trainers/{$trainer->id}/contracts")->assertOk();
        }
        $this->as($admin)->getJson("/api/v1/trainers/{$trainer->id}")->assertJsonPath('data.can.contracts', true);
        $this->as($viewer)->getJson("/api/v1/trainers/{$trainer->id}")->assertJsonPath('data.can.contracts', false);
    }

    public function test_a_person_whose_only_role_is_business_coach_is_not_staff_of_the_module(): void
    {
        $trainer = $this->externalTrainer();
        $assignment = TrainerAssignment::create([
            'organization_id' => $this->organizationId(), 'trainer_id' => $trainer->id, 'program_id' => $this->program->id,
            'role' => 'lead', 'assigned_by' => $this->orgUser->id,
        ]);
        $coach = $this->member('internal_reviewer');
        $this->assertTrue(\App\Modules\Access\AccessEngine::can($coach, 'providers.view')); // kept for the existing provider routes

        // Q-16: list, profile, candidates, work, performance and export answer 403
        foreach (['/api/v1/trainers', '/api/v1/trainers/export', "/api/v1/trainers/{$trainer->id}",
            "/api/v1/trainers/{$trainer->id}/sessions", "/api/v1/trainers/{$trainer->id}/materials", "/api/v1/trainers/{$trainer->id}/deliverables",
            "/api/v1/trainers/{$trainer->id}/ratings", "/api/v1/trainers/{$trainer->id}/performance"] as $url) {
            $this->as($coach)->getJson($url)->assertForbidden()->assertJsonPath('errors.code', 'forbidden');
        }
        $this->as($coach)->getJson('/api/v1/trainers/candidates?kind=internal')->assertForbidden();
        $this->as($coach)->deleteJson("/api/v1/trainers/{$trainer->id}/assignments/{$assignment->id}")->assertForbidden();
        $this->assertNull($this->auditRow('trainers_exported'));

        // Another organization's trainer stays a 404 for everyone else, and the module off is still a 404
        $this->moduleOff('trainers');
        $this->as($coach)->getJson('/api/v1/trainers')->assertNotFound();
        $this->moduleOn('trainers');

        // A Business Coach who also holds another role is judged by that role
        $this->give($coach, $this->customRole(['providers.view' => 'organization'], 'Trainer desk'));
        $this->as($coach)->getJson('/api/v1/trainers')->assertOk()->assertJsonPath('data.total', 1);
        $this->as($coach)->getJson("/api/v1/trainers/{$trainer->id}/performance")->assertOk();

        // Viewers and the owner are unaffected; a coach still sees their own trainer page (my/trainer)
        $this->as($this->member('viewer'))->getJson('/api/v1/trainers')->assertOk();
        $this->as($this->orgUser)->getJson('/api/v1/trainers')->assertOk();
        $this->as($this->member('internal_reviewer'))->getJson('/api/v1/my/trainer')->assertOk();
    }

    public function test_another_organizations_trainer_is_not_found(): void
    {
        [$otherOwner, $otherOrganization] = $this->otherOrganization();
        $this->moduleOn('trainers', $otherOrganization);
        $member = $this->member('viewer', 'active', $otherOrganization);
        $theirs = app(\App\Modules\Trainers\Services\TrainerService::class)->addInternal($otherOwner, (int) $otherOrganization->id, (int) $member->id, []);

        $this->as($this->orgUser)->getJson("/api/v1/trainers/{$theirs->id}")->assertNotFound();
        $this->as($this->orgUser)->patchJson("/api/v1/trainers/{$theirs->id}", ['headline' => 'x'])->assertNotFound();
        $this->as($this->orgUser)->deleteJson("/api/v1/trainers/{$theirs->id}")->assertNotFound();
        $this->as($this->orgUser)->getJson("/api/v1/trainers/{$theirs->id}/performance")->assertNotFound();
        $this->assertSame([], $this->as($this->orgUser)->getJson('/api/v1/trainers')->json('data.items'));
        // Their member cannot be added here either
        $this->as($this->orgUser)->postJson('/api/v1/trainers', ['kind' => 'internal', 'user_id' => $member->id])->assertStatus(422);
    }

    public function test_a_custom_role_with_own_scope_edits_only_the_trainers_it_added(): void
    {
        $role = $this->customRole(['providers.view' => 'own', 'providers.create' => 'organization', 'providers.edit' => 'own'], 'Trainer coordinator');
        $coordinator = $this->member('viewer');
        $this->give($coordinator, $role);
        $theirs = $this->externalTrainer(); // added by the owner
        $mine = $this->as($coordinator)->postJson('/api/v1/trainers', ['kind' => 'internal', 'user_id' => $this->member('editor')->id])->assertCreated()->json('data.id');

        $this->as($coordinator)->patchJson("/api/v1/trainers/{$mine}", ['headline' => 'Mine'])->assertOk();
        $this->as($coordinator)->patchJson("/api/v1/trainers/{$theirs->id}", ['headline' => 'Not mine'])->assertForbidden()->assertJsonPath('errors.code', 'forbidden');
        $this->as($coordinator)->getJson("/api/v1/trainers/{$mine}")->assertJsonPath('data.can.edit', true);
        $this->as($coordinator)->getJson("/api/v1/trainers/{$theirs->id}")->assertJsonPath('data.can.edit', false);
        // Taking the role away takes effect at once
        \App\Modules\Access\Models\AccessRoleAssignment::where('user_id', $coordinator->id)->get()
            ->each(fn ($a) => app(\App\Modules\Access\Services\AssignmentService::class)->take($this->orgUser, $a));
        $this->as($coordinator->fresh())->patchJson("/api/v1/trainers/{$mine}", ['headline' => 'Again'])->assertForbidden();
    }

    public function test_profile_edit_status_filters_and_search(): void
    {
        $a = $this->internalTrainer($this->member('editor'));
        $b = $this->externalTrainer();
        $this->as($this->orgUser)->patchJson("/api/v1/trainers/{$b->id}", ['headline' => 'Digital marketing', 'topics' => ['Marketing', 'Sales'], 'status' => 'inactive'])
            ->assertOk()->assertJsonPath('data.status', 'inactive')->assertJsonPath('data.topics', ['Marketing', 'Sales']);
        $changes = $this->auditChanges('trainer_updated');
        $this->assertSame(['old' => 'Finance trainer', 'new' => 'Digital marketing'], $changes['headline']);
        $this->assertSame(['old' => 'active', 'new' => 'inactive'], $changes['status']);
        $this->assertSame(['old' => [], 'new' => ['Marketing', 'Sales']], $changes['topics']);
        $this->as($this->orgUser)->patchJson("/api/v1/trainers/{$b->id}", ['timezone' => 'Mars/Olympus'])->assertStatus(422);

        TrainerAssignment::create(['trainer_id' => $a->id, 'organization_id' => $this->organization->id, 'program_id' => $this->program->id]);
        $ids = fn (string $query) => collect($this->as($this->orgUser)->getJson('/api/v1/trainers?'.$query)->assertOk()->json('data.items'))->pluck('id')->all();
        $this->assertSame([(int) $a->id], $ids('kind=internal'));
        $this->assertSame([(int) $b->id], $ids('kind=external'));
        $this->assertSame([(int) $b->id], $ids('topic=marketing'));
        $this->assertSame([(int) $a->id], $ids('program_id='.$this->program->id));
        $this->assertSame([(int) $b->id], $ids('q=digital'));
        $this->assertSame([(int) $b->id], $ids('status=inactive'));

        $list = $this->as($this->orgUser)->getJson('/api/v1/trainers')->json('data');
        $this->assertSame(['total' => 2, 'internal' => 1, 'external' => 1, 'active' => 1, 'invited' => 0], $list['stats']);
        $this->assertContains('Marketing', $list['topics']);
    }

    public function test_removing_a_trainer_keeps_history_ends_assignments_and_can_be_undone_by_adding_again(): void
    {
        $member = $this->member('viewer');
        $trainer = $this->internalTrainer($member);
        TrainerAssignment::create(['trainer_id' => $trainer->id, 'organization_id' => $this->organization->id, 'program_id' => $this->program->id]);

        $this->as($this->orgUser)->deleteJson("/api/v1/trainers/{$trainer->id}")->assertOk();
        $this->assertSoftDeleted('trainers', ['id' => $trainer->id]);
        $this->assertSame(0, TrainerAssignment::where('trainer_id', $trainer->id)->count());
        $changes = $this->auditChanges('trainer_removed');
        $this->assertSame(['old' => 'active', 'new' => 'removed'], $changes['status']);
        $this->assertSame(['old' => 1, 'new' => 0], $changes['assignments']);
        $this->assertFalse(TrainerDirectory::isTrainer((int) $member->id, (int) $this->organization->id));
        $this->assertNotNull(\App\Models\Auth\User::find($member->id), 'the account is untouched');

        $again = $this->as($this->orgUser)->postJson('/api/v1/trainers', ['kind' => 'internal', 'user_id' => $member->id])->assertCreated()->json('data.id');
        $this->assertSame((int) $trainer->id, (int) $again, 'the same record comes back');
        $this->assertSame(['old' => 'removed', 'new' => 'active'], $this->auditChanges('trainer_added')['status']);
    }

    public function test_export_needs_providers_export_and_is_audited(): void
    {
        $this->externalTrainer();
        $response = $this->as($this->orgUser)->get('/api/v1/trainers/export');
        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Name,Email,Kind,Status', $csv);
        $this->assertStringContainsString('external', $csv);
        $this->assertSame(['old' => null, 'new' => 1], $this->auditChanges('trainers_exported')['rows']);

        // A Viewer can export what they can see (D-014)
        $this->as($this->member('viewer'))->get('/api/v1/trainers/export')->assertOk();
        $this->as($this->member('viewer'))->getJson('/api/v1/trainers/candidates?kind=internal')->assertForbidden();
    }

    public function test_trainer_routes_never_show_a_token_and_need_valid_input(): void
    {
        $this->as($this->orgUser)->postJson('/api/v1/trainers', ['kind' => 'nope'])->assertStatus(422)->assertJsonValidationErrors(['kind', 'user_id']);
        $this->as($this->orgUser)->postJson('/api/v1/trainers/invite', ['email' => 'not-an-email'])->assertStatus(422)->assertJsonValidationErrors(['email']);
        $invited = $this->as($this->orgUser)->postJson('/api/v1/trainers/invite', ['email' => 'Trainer@Example.com', 'name' => 'Amina'])->assertCreated();
        $this->assertArrayNotHasKey('invite_token_hash', $invited->json('data'));
        $this->assertStringNotContainsString('token', strtolower(json_encode($invited->json('data'))));
        $this->assertSame('trainer@example.com', $invited->json('data.invitation.email'));
        $this->assertSame(1, Trainer::where('status', 'invited')->count());
    }

    public function test_the_system_roles_hold_the_providers_permissions_the_module_uses(): void
    {
        $editor = $this->systemRole(SystemRoles::EDITOR)->permissions->pluck('permission')->all();
        $this->assertContains('providers.view', $editor);
        $this->assertNotContains('providers.edit', $editor);
        $admin = $this->systemRole(SystemRoles::ADMIN)->permissions->pluck('permission')->all();
        foreach (['providers.view', 'providers.create', 'providers.edit', 'providers.delete', 'providers.export', 'providers.invite', 'providers.assign'] as $p) {
            $this->assertContains($p, $admin);
        }
    }
}
