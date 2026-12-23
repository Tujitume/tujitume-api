<?php

namespace App\Modules\Surveys\Services;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Organizations\Organization;
use App\Models\Programs\ProgramApplication;
use App\Modules\Access\Models\AccessRole;
use App\Modules\Access\Models\AccessRoleAssignment;
use App\Modules\Access\SystemRoles;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Surveys\Models\Survey;
use App\Modules\Surveys\Models\SurveyParticipant;
use App\Modules\Surveys\Models\SurveyTarget;
use Illuminate\Support\Facades\DB;

/**
 * Who a survey asks: its targets turned into people (programs → their participants or applicants, cohorts → current
 * members, roles → the members holding them, people → themselves), and keeping survey_participants in step with that
 * while the survey is open. Session feedback surveys ask the people who attended each session instead.
 */
class SurveyAudience
{
    /** Program application statuses that make someone a participant (not only an applicant) */
    public const PARTICIPANT_STATUSES = ['approved', 'awarded', 'in_monitoring', 'completed'];

    public const APPLICANT_EXCLUDED = ['draft', 'withdrawn'];

    /** Order of the reason kept when someone is reached in several ways */
    private const SOURCE_ORDER = ['user', 'cohort', 'program', 'role'];

    public function __construct(private SurveyNotifier $notifier)
    {
    }

    /** @return array<int,string> user id => source (the first reason that reaches them) */
    public function resolve(Survey $survey): array
    {
        $out = [];
        $targets = $survey->targets()->get()->sortBy(fn (SurveyTarget $t) => array_search($t->target_type, self::SOURCE_ORDER, true));
        foreach ($targets as $target) {
            foreach ($this->peopleOf((int) $survey->organization_id, $target) as $userId) {
                $out[$userId] ??= $target->target_type;
            }
        }

        return $out;
    }

    /** @return list<int> */
    public function peopleOf(int $organizationId, SurveyTarget $target): array
    {
        $id = (int) $target->target_id;

        switch ($target->target_type) {
            case 'user':
                return [$id];
            case 'cohort':
                return CohortDirectory::find($organizationId, $id) ? CohortDirectory::memberUserIds($id) : [];
            case 'program':
                $query = ProgramApplication::where('program_id', $id)->whereNotNull('user_id');
                $target->audience === 'applicants'
                    ? $query->whereNotIn('status', self::APPLICANT_EXCLUDED)
                    : $query->whereIn('status', self::PARTICIPANT_STATUSES);

                return $query->pluck('user_id')->map(fn ($u) => (int) $u)->unique()->values()->all();
            case 'role':
                return $this->roleHolders($organizationId, $id);
        }

        return [];
    }

    /** @return list<int> active members holding the role (as their base role, or as an extra role) */
    public function roleHolders(int $organizationId, int $roleId): array
    {
        $role = AccessRole::query()->availableTo($organizationId)->find($roleId);
        if (! $role) {
            return [];
        }
        $active = OrganizationUserRole::where('organization_id', $organizationId)->where('status', 'active');
        $ids = [];

        if ($role->is_system && isset(SystemRoles::LEGACY[$role->key])) {
            $rows = (clone $active)->join('roles', 'roles.id', '=', 'organization_user_roles.role_id')
                ->get(['organization_user_roles.user_id', 'roles.name']);
            foreach ($rows as $row) {
                if (SystemRoles::forMembershipRole($row->name) === $role->key) {
                    $ids[] = (int) $row->user_id;
                }
            }
            if ($role->key === SystemRoles::SUPER_ADMIN && ($owner = Organization::whereKey($organizationId)->value('owner_user_id'))) {
                $ids[] = (int) $owner;
            }
        }

        $extra = AccessRoleAssignment::where('organization_id', $organizationId)->where('access_role_id', $role->id)->pluck('user_id')->map(fn ($u) => (int) $u)->all();
        if ($extra) {
            $stillActive = (clone $active)->whereIn('user_id', $extra)->pluck('user_id')->map(fn ($u) => (int) $u)->all();
            $ids = array_merge($ids, $stillActive);
        }

        return array_values(array_unique($ids));
    }

    /**
     * Brings the participants of an open survey in line with its targets: newcomers are asked (and told), people no
     * longer reached who have not answered are removed (their draft too), people reached again come back.
     *
     * @return array{added:int, removed:int}
     */
    public function refresh(Survey $survey, bool $notify = true): array
    {
        if ($survey->status !== 'open' || $survey->is_template || $survey->trigger_type === 'after_session') {
            return ['added' => 0, 'removed' => 0];
        }
        $wanted = $this->resolve($survey);
        $existing = SurveyParticipant::where('survey_id', $survey->id)->where('session_key', 0)->get()->keyBy('user_id');
        $added = [];
        $removed = 0;

        DB::transaction(function () use ($survey, $wanted, $existing, &$added, &$removed) {
            foreach ($wanted as $userId => $source) {
                $row = $existing->get($userId);
                if (! $row) {
                    $added[] = SurveyParticipant::create($this->newRow($survey, $userId, $source, 0));
                } elseif ($row->status === 'removed') {
                    $row->forceFill(['status' => 'pending', 'source' => $source, 'invited_at' => now(), 'due_at' => $this->dueAt($survey)])->save();
                    $added[] = $row;
                }
            }
            foreach ($existing as $userId => $row) {
                if (! isset($wanted[$userId]) && in_array($row->status, ['pending', 'in_progress'], true)) {
                    $row->forceFill(['status' => 'removed', 'draft' => null])->save();
                    $removed++;
                }
            }
        });

        if ($notify) {
            foreach ($added as $participant) {
                $this->notifier->invited($survey, $participant);
            }
        }

        return ['added' => count($added), 'removed' => $removed];
    }

    /**
     * A training session ended (Calendar's SessionCompleted): its attendees are asked to give feedback on it, each with
     * their own due date. A survey with targets asks only the attendees it also targets.
     */
    public function addSessionAttendees(Survey $survey, int $sessionId, array $attendeeUserIds): int
    {
        $attendees = array_values(array_unique(array_filter(array_map('intval', $attendeeUserIds))));
        if ($survey->targets()->exists()) {
            $attendees = array_values(array_intersect($attendees, array_keys($this->resolve($survey))));
        }
        $added = [];
        DB::transaction(function () use ($survey, $sessionId, $attendees, &$added) {
            foreach ($attendees as $userId) {
                $exists = SurveyParticipant::where('survey_id', $survey->id)->where('user_id', $userId)->where('session_key', $sessionId)->exists();
                if (! $exists) {
                    $added[] = SurveyParticipant::create($this->newRow($survey, $userId, 'session', $sessionId));
                }
            }
        });
        foreach ($added as $participant) {
            $this->notifier->invited($survey, $participant);
        }

        return count($added);
    }

    private function newRow(Survey $survey, int $userId, string $source, int $sessionKey): array
    {
        return [
            'survey_id' => $survey->id,
            'organization_id' => $survey->organization_id,
            'user_id' => $userId,
            'session_key' => $sessionKey,
            'source' => $source,
            'status' => 'pending',
            'invited_at' => now(),
            'due_at' => $this->dueAt($survey),
        ];
    }

    /** The person's deadline: the survey's close, or their own window, whichever comes first */
    public function dueAt(Survey $survey): ?\Illuminate\Support\Carbon
    {
        $own = $survey->respond_within_days ? now()->addDays((int) $survey->respond_within_days)->endOfDay() : null;
        $close = $survey->closes_at;
        if ($own && $close) {
            return $own->lt($close) ? $own : $close->copy();
        }

        return $own ?? $close?->copy();
    }
}
