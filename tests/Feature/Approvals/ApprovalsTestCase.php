<?php

namespace Tests\Feature\Approvals;

use App\Models\Auth\User;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Approvals\ApprovalGate;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Approvals\Models\ApprovalTemplate;
use App\Modules\Approvals\Services\TemplateService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Access\AccessTestCase;

/**
 * The approvals module switched on for the fixture organization (AccessTestCase), with a test handler for
 * applications.approve whose subject is the fixture application: it records what the engine calls.
 */
abstract class ApprovalsTestCase extends AccessTestCase
{
    protected const PERMISSION = 'applications.approve';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->moduleOn('approvals');
        ApprovalGate::forgetDelegateResolver();
        TestApprovalHandler::$calls = [];
        TestApprovalHandler::$fail = false;
        ApprovalGate::handler(self::PERMISSION, TestApprovalHandler::class);
    }

    protected function tearDown(): void
    {
        ApprovalGate::forgetDelegateResolver();
        parent::tearDown();
    }

    /** A custom role holding applications.view (to see what is approved) and the given extra permissions */
    protected function approverRole(string $name, array $extra = []): AccessRole
    {
        return $this->customRole(array_merge(['applications.view' => 'organization'], $extra), $name);
    }

    /** A team member (base role Viewer) holding this role */
    protected function holder(AccessRole $role, string $scope = 'organization', array $programIds = []): User
    {
        $person = $this->member('viewer');
        $this->give($person, $role, $scope, $programIds);

        return $person->fresh();
    }

    protected function step(array $overrides = []): array
    {
        return array_merge(['name' => 'Step', 'approver_role_ids' => [], 'approver_user_ids' => [], 'rule' => 'one'], $overrides);
    }

    /** An active template made by the owner */
    protected function template(array $steps, array $definition = [], array $data = []): ApprovalTemplate
    {
        return app(TemplateService::class)->create($this->orgUser, (int) $this->organization->id, array_merge([
            'name' => 'Selection approval',
            'permission' => self::PERMISSION,
            'status' => ApprovalTemplate::ACTIVE,
            'definition' => array_merge(['steps' => $steps], $definition),
        ], $data));
    }

    protected function submit(User $submitter, array $context = ['amount' => 1000], array $payload = ['note' => 'first']): ApprovalRequest
    {
        return ApprovalGate::submit($submitter, self::PERMISSION, $this->application, $context, $payload);
    }

    protected function decide(User $user, ApprovalRequest $request, string $decision, array $extra = [])
    {
        return $this->as($user)->postJson("/api/v1/approvals/requests/{$request->id}/decide", array_merge(['decision' => $decision], $extra));
    }

    protected function audit(string $action): array
    {
        return DB::table('organization_audit_logs')->where('action', $action)->orderBy('id')->get()
            ->map(fn ($row) => (array) $row + ['changes_array' => json_decode((string) $row->changes, true)])->all();
    }

    protected function notificationsOf(User $user): array
    {
        return DB::table('notifications')->where('receiver_id', $user->id)->orderBy('id')->pluck('text')->all();
    }
}
