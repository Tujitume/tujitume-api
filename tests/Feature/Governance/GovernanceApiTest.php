<?php

namespace Tests\Feature\Governance;

use App\Models\Organizations\OrganizationAuditLog;
use App\Modules\Access\AccessAudit;
use App\Modules\Governance\Models\PurgeRun;
use App\Modules\Governance\Support\AuditProtected;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Access\AccessTestCase;

/** Audit and governance: retention and its purge, protected entries, acting on behalf of, session, the audit report. */
class GovernanceApiTest extends AccessTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->moduleOn('governance');
    }

    private function entry(array $attributes = []): int
    {
        return (int) DB::table('organization_audit_logs')->insertGetId($attributes + [
            'organization_id' => $this->organization->id, 'actor_user_id' => $this->orgUser->id, 'actor_name' => 'Owner',
            'actor_role' => 'owner', 'action' => 'updated', 'subject_type' => 'program', 'subject_id' => $this->program->id,
            'subject_label' => 'A program', 'created_at' => now(),
        ]);
    }

    public function test_guests_module_off_and_permissions(): void
    {
        $this->getJson('/api/v1/governance/settings')->assertUnauthorized();

        $this->as($this->member('editor'))->getJson('/api/v1/governance/settings')->assertForbidden();
        $this->as($this->member('viewer'))->getJson('/api/v1/governance/coverage')->assertForbidden();
        $this->as($this->admin())->getJson('/api/v1/governance/settings')->assertOk();

        $this->moduleOff('governance');
        $this->as($this->orgUser)->getJson('/api/v1/governance/settings')->assertNotFound()->assertJsonPath('errors.code', 'module_off');
        $this->moduleOn('governance');
        $this->engineOff();
        $this->as($this->orgUser)->getJson('/api/v1/governance/settings')->assertNotFound();
    }

    public function test_retention_is_seven_years_by_default_and_changes_are_audited(): void
    {
        $this->as($this->orgUser)->getJson('/api/v1/governance/settings')->assertOk()
            ->assertJsonPath('data.audit_retention_years', 7)->assertJsonPath('data.is_default', true)->assertJsonPath('data.entries_editable', false);

        $this->patchJson('/api/v1/governance/settings', ['audit_retention_years' => 10])->assertOk()->assertJsonPath('data.audit_retention_years', 10);
        $log = OrganizationAuditLog::where('action', 'retention_changed')->firstOrFail();
        $this->assertSame(['old' => 7, 'new' => 10], $log->changes['audit_retention_years']);

        // Shorter needs a confirmation; out of range is refused
        $this->patchJson('/api/v1/governance/settings', ['audit_retention_years' => 3])->assertUnprocessable()->assertJsonPath('errors.code', 'confirm_required');
        $this->patchJson('/api/v1/governance/settings', ['audit_retention_years' => 3, 'confirm' => true])->assertOk()->assertJsonPath('data.audit_retention_years', 3);
        $this->patchJson('/api/v1/governance/settings', ['audit_retention_years' => 0])->assertUnprocessable()->assertJsonValidationErrors('audit_retention_years');
        $this->patchJson('/api/v1/governance/settings', ['audit_retention_years' => 11])->assertUnprocessable();

        // Editors hold neither settings.edit nor audit.view
        $this->as($this->member('editor'))->patchJson('/api/v1/governance/settings', ['audit_retention_years' => 9])->assertForbidden();

        // Another organization's setting is its own
        [$owner, $organization] = $this->otherOrganization();
        $this->moduleOn('governance', $organization);
        $this->as($owner)->getJson('/api/v1/governance/settings')->assertOk()->assertJsonPath('data.audit_retention_years', 7);
    }

    public function test_the_purge_deletes_only_entries_older_than_the_retention_once_a_day(): void
    {
        $old = $this->entry(['created_at' => now()->subYears(8)]);
        $recent = $this->entry(['created_at' => now()->subYears(6)]);
        [, $other] = $this->otherOrganization(); // the module is off there: never purged
        $theirs = $this->entry(['organization_id' => $other->id, 'created_at' => now()->subYears(9)]);

        $this->artisan('governance:purge-audit')->assertSuccessful();
        $this->assertDatabaseMissing('organization_audit_logs', ['id' => $old]);
        $this->assertDatabaseHas('organization_audit_logs', ['id' => $recent]);
        $this->assertDatabaseHas('organization_audit_logs', ['id' => $theirs]);

        $run = PurgeRun::where('organization_id', $this->organization->id)->firstOrFail();
        $this->assertSame(1, $run->deleted);
        $this->assertSame(7, $run->retention_years);
        $purged = OrganizationAuditLog::where('action', 'audit_purged')->firstOrFail();
        $this->assertSame(1, $purged->changes['deleted']['new']);
        $this->assertNull($purged->actor_user_id);

        // Again the same day: nothing more, no second run
        $this->entry(['created_at' => now()->subYears(8)]);
        $this->artisan('governance:purge-audit')->assertSuccessful();
        $this->assertSame(1, PurgeRun::where('organization_id', $this->organization->id)->count());
        $this->assertSame(1, OrganizationAuditLog::where('action', 'audit_purged')->count());

        $this->as($this->orgUser)->getJson('/api/v1/governance/purge-runs')->assertOk()->assertJsonPath('data.items.0.deleted', 1);
        $this->getJson('/api/v1/governance/settings')->assertJsonPath('data.last_purge.deleted', 1);
    }

    public function test_entries_cannot_be_changed_or_deleted_except_by_the_purge(): void
    {
        $log = OrganizationAuditLog::findOrFail($this->entry());
        try {
            $log->update(['action' => 'deleted']);
            $this->fail('an audit entry was changed');
        } catch (AuditProtected $e) {
            $this->assertSame('updated', OrganizationAuditLog::find($log->id)->action);
        }
        try {
            $log->delete();
            $this->fail('an audit entry was deleted');
        } catch (AuditProtected $e) {
            $this->assertNotNull(OrganizationAuditLog::find($log->id));
        }
        \App\Modules\Governance\Support\AuditContext::purging(fn () => $log->delete());
        $this->assertNull(OrganizationAuditLog::find($log->id));
    }

    public function test_acting_on_behalf_of_and_the_session_are_recorded(): void
    {
        $delegator = $this->member('editor');
        AccessAudit::onBehalfOf((int) $delegator->id, fn () => AccessAudit::log((int) $this->organization->id, $this->orgUser, 'role_given', 'member', 1, 'X'));
        AccessAudit::log((int) $this->organization->id, $this->orgUser, 'role_taken', 'member', 1, 'X');
        $this->assertSame((int) $delegator->id, (int) OrganizationAuditLog::where('action', 'role_given')->value('on_behalf_of_user_id'));
        $this->assertNull(OrganizationAuditLog::where('action', 'role_taken')->value('on_behalf_of_user_id'));
        $this->assertNull(AccessAudit::actingFor());

        // A real API token: its id is recorded, never the token
        $token = $this->orgUser->createToken('test');
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token->plainTextToken)
            ->patchJson('/api/v1/governance/settings', ['audit_retention_years' => 8])->assertOk();
        $log = OrganizationAuditLog::where('action', 'retention_changed')->firstOrFail();
        $this->assertSame('token:'.$token->accessToken->id, $log->session_id);
        $this->assertStringNotContainsString(explode('|', $token->plainTextToken)[1], json_encode($log->toArray()));
    }

    public function test_the_audit_report_filters_by_module_and_acting_for_and_exports_are_audited(): void
    {
        $delegator = $this->member('editor');
        $this->entry(['action' => 'delegation_created', 'subject_type' => 'delegation', 'on_behalf_of_user_id' => $delegator->id,
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36', 'session_id' => 'token:9']);
        $this->entry(['action' => 'updated']);

        $this->as($this->orgUser);
        $data = $this->getJson('/api/v1/organizations/audit-logs')->assertOk()->json('data');
        $this->assertContains('module', array_column($data['filter_schema'], 'key'));
        $this->assertContains('on_behalf_of', array_column($data['filter_schema'], 'key'));

        $rows = $this->getJson('/api/v1/organizations/audit-logs?filters[module][]=delegation')->assertOk()->json('data.items');
        $this->assertCount(1, $rows);
        $this->assertSame('delegation', $rows[0]['module']);
        $this->assertSame((int) $delegator->id, $rows[0]['on_behalf_of_user_id']);
        $this->assertNotEmpty($rows[0]['on_behalf_of_name']);
        $this->assertSame('token:9', $rows[0]['session_id']);
        $this->assertSame('Chrome 120 on Windows', $rows[0]['device']);

        $this->assertCount(1, $this->getJson('/api/v1/organizations/audit-logs?filters[on_behalf_of][]='.$delegator->id)->json('data.items'));
        $this->assertCount(1, $this->getJson('/api/v1/organizations/audit-logs?filters[module][]=records')->json('data.items'));

        // The export: every matching row, and it is recorded (once, not for each block)
        $this->getJson('/api/v1/organizations/audit-logs?export=1&filters[module][]=delegation')->assertOk();
        $this->getJson('/api/v1/organizations/audit-logs?export=1&page=2&filters[module][]=delegation')->assertOk();
        $export = OrganizationAuditLog::where('action', 'audit_exported')->get();
        $this->assertCount(1, $export);
        $this->assertSame(1, $export[0]->changes['rows']['new']);
        $this->assertStringContainsString('delegation', $export[0]->changes['filters']['new']);

        // Exporting needs audit.export
        $this->as($this->member('editor'))->getJson('/api/v1/organizations/audit-logs?export=1')->assertForbidden();
    }

    public function test_with_the_module_off_the_audit_log_answers_as_before(): void
    {
        $this->entry(['action' => 'updated', 'session_id' => 'token:9']);
        $this->moduleOff('governance');
        $this->as($this->orgUser);
        $data = $this->getJson('/api/v1/organizations/audit-logs')->assertOk()->json('data');
        $this->assertNotContains('module', array_column($data['filter_schema'], 'key'));
        $this->assertArrayNotHasKey('session_id', $data['items'][0]);
        $this->assertArrayNotHasKey('device', $data['items'][0]);
        $this->getJson('/api/v1/organizations/audit-logs?export=1')->assertOk();
        $this->assertSame(0, OrganizationAuditLog::where('action', 'audit_exported')->count());
        // The purge never runs while the module is off
        $old = $this->entry(['created_at' => now()->subYears(9)]);
        $this->artisan('governance:purge-audit')->assertSuccessful();
        $this->assertDatabaseHas('organization_audit_logs', ['id' => $old]);
    }

    public function test_the_coverage_check_lists_the_named_actions_per_module(): void
    {
        $data = $this->as($this->orgUser)->getJson('/api/v1/governance/coverage')->assertOk()->json('data');
        $modules = collect($data['modules'])->keyBy('module');
        $this->assertContains('role_given', $modules['access']['actions']);
        $this->assertContains('audit_exported', $modules['governance']['actions']);
        $this->assertContains('delegation_reclaimed', $modules['delegation']['actions']);
        $events = collect($data['events'])->keyBy('key');
        $this->assertSame('covered', $events['role_changes']['status']);
        $this->assertSame('covered', $events['delegations']['status']);
        $this->assertSame('covered', $events['acting_on_behalf']['status']);
        $this->assertSame('covered', $events['retention']['status']);
        $this->assertContains($events['approval_decisions']['status'], ['covered', 'partial', 'missing']);
    }
}
