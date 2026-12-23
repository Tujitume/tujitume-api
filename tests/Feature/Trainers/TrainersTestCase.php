<?php

namespace Tests\Feature\Trainers;

use App\Models\Auth\User;
use App\Models\Organizations\OrganizationProvider;
use App\Modules\Trainers\Models\Trainer;
use App\Modules\Trainers\Services\TrainerService;
use App\Modules\Trainers\Support\TrainerSessions;
use Tests\Feature\Access\AccessTestCase;

/**
 * The access engine and the trainers module on for the fixture organization. Calendar sessions are fixed in
 * $this->sessions (session id => [facilitator user id, attendance [user id => status], status, program id]).
 */
abstract class TrainersTestCase extends AccessTestCase
{
    /** @var array<int, array{facilitator:int, attendance:array<int,string>, status?:string, program_id?:?int, organization_id?:int}> */
    protected array $sessions = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->moduleOn('trainers');
        $test = $this;
        app()->instance(TrainerSessions::class, new class($test) extends TrainerSessions {
            public function __construct(private $test)
            {
            }

            public function available(): bool
            {
                return true;
            }

            public function forFacilitator(int $userId, int $organizationId): array
            {
                $out = [];
                foreach ($this->test->fixedSessions() as $id => $s) {
                    if ($s['facilitator'] === $userId && ($s['organization_id'] ?? $organizationId) === $organizationId) {
                        $out[] = ['id' => $id, 'title' => 'Session '.$id, 'starts_at' => now()->subDays(2)->toISOString(), 'ends_at' => now()->subDays(2)->addHours(2)->toISOString(),
                            'status' => $s['status'] ?? 'completed', 'program_id' => $s['program_id'] ?? null, 'cohort_id' => null, 'location' => null, 'format' => null,
                            'delivered' => ($s['status'] ?? 'completed') === 'completed'];
                    }
                }

                return $out;
            }

            public function attendanceOf(int $sessionId): array
            {
                $out = [];
                foreach ($this->test->fixedSessions()[$sessionId]['attendance'] ?? [] as $userId => $status) {
                    $out[] = ['user_id' => $userId, 'attended' => in_array($status, ['present', 'late'], true), 'status' => $status];
                }

                return $out;
            }

            public function session(int $sessionId): ?array
            {
                $s = $this->test->fixedSessions()[$sessionId] ?? null;

                return $s ? ['id' => $sessionId, 'title' => 'Session '.$sessionId, 'starts_at' => null, 'ends_at' => null, 'status' => $s['status'] ?? 'completed',
                    'program_id' => $s['program_id'] ?? null, 'cohort_id' => null, 'location' => null, 'delivered' => true,
                    'organization_id' => $s['organization_id'] ?? (int) $this->test->organizationId(), 'facilitator_user_id' => $s['facilitator']] : null;
            }
        });
    }

    public function fixedSessions(): array
    {
        return $this->sessions;
    }

    public function organizationId(): int
    {
        return (int) $this->organization->id;
    }

    /** A service provider account (user type 3), linked to the fixture organization's provider list when $linked */
    protected function provider(bool $linked = true, ?string $email = null): User
    {
        $provider = User::factory()->create(['user_type_id' => 3] + ($email ? ['email' => $email] : []));
        if ($linked) {
            OrganizationProvider::create(['organization_id' => $this->organization->id, 'user_id' => $provider->id, 'added_by' => $this->orgUser->id]);
        }

        return $provider;
    }

    protected function internalTrainer(?User $member = null): Trainer
    {
        $member ??= $this->member('viewer');

        return app(TrainerService::class)->addInternal($this->orgUser, (int) $this->organization->id, (int) $member->id, ['headline' => 'Agribusiness coach']);
    }

    protected function externalTrainer(?User $provider = null): Trainer
    {
        $provider ??= $this->provider();

        return app(TrainerService::class)->addExternal($this->orgUser, (int) $this->organization->id, (int) $provider->id, ['headline' => 'Finance trainer']);
    }

    protected function auditRow(string $action): ?object
    {
        return \Illuminate\Support\Facades\DB::table('organization_audit_logs')->where('organization_id', $this->organization->id)
            ->where('action', $action)->orderByDesc('id')->first();
    }

    protected function auditChanges(string $action): array
    {
        $row = $this->auditRow($action);
        $this->assertNotNull($row, "no audit row {$action}");

        return json_decode((string) $row->changes, true) ?: [];
    }
}
