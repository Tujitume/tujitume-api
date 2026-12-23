<?php

namespace App\Modules\Calendar\Services;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\Organizations\OrganizationProvider;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\Rounds\ProgramRound;
use App\Modules\Access\AccessRefused;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionAttendee;
use App\Modules\Calendar\Models\SessionParticipant;
use App\Modules\Cohorts\Support\CohortDirectory;
use Illuminate\Support\Facades\DB;

/**
 * Who a session invites: the choices (cohorts, a round's applicants, applications, people, guests), each checked inside
 * the organization (and the session's program, when it has one), and the people they resolve to (attendees, one row
 * per person). Marked attendance is never deleted: a person taken off the list keeps a row once they were marked.
 */
class AttendeeService
{
    /** Round statuses whose applicants are still in the round */
    private const ACTIVE_ROUND_STATUSES = ['submitted', 'assigned', 'under_review', 'scored', 'advanced'];

    /**
     * Validates the choices and returns them as rows to store.
     *
     * @return list<array<string,mixed>>
     */
    public function validateChoices(int $organizationId, ?int $programId, array $choices): array
    {
        $rows = [];
        $seen = [];
        foreach (array_values($choices) as $i => $choice) {
            $type = (string) ($choice['type'] ?? '');
            $field = "participants.{$i}";
            if (! in_array($type, SessionParticipant::KINDS, true)) {
                $this->invalid($field.'.type', 'Choose cohort, round, application, user or guest.');
            }
            $row = ['kind' => $type, 'cohort_id' => null, 'round_id' => null, 'application_id' => null, 'user_id' => null, 'guest_name' => null, 'guest_email' => null];
            $id = isset($choice['id']) && is_numeric($choice['id']) ? (int) $choice['id'] : 0;

            switch ($type) {
                case 'cohort':
                    $cohort = $id ? CohortDirectory::find($organizationId, $id) : null;
                    if (! $cohort) {
                        $this->invalid($field.'.id', 'This cohort was not found in your organization.');
                    }
                    if ($programId && (int) $cohort->program_id !== $programId) {
                        $this->invalid($field.'.id', 'This cohort belongs to another program.');
                    }
                    $row['cohort_id'] = $id;
                    break;
                case 'round':
                    $round = $id ? ProgramRound::find($id) : null;
                    if (! $round || ! $this->programInOrganization($round->program_id, $organizationId)) {
                        $this->invalid($field.'.id', 'This round was not found in your organization.');
                    }
                    if ($programId && (int) $round->program_id !== $programId) {
                        $this->invalid($field.'.id', 'This round belongs to another program.');
                    }
                    $row['round_id'] = $id;
                    break;
                case 'application':
                    $application = $id ? ProgramApplication::find($id) : null;
                    if (! $application || ! $this->programInOrganization($application->program_id, $organizationId)) {
                        $this->invalid($field.'.id', 'This application was not found in your organization.');
                    }
                    if ($programId && (int) $application->program_id !== $programId) {
                        $this->invalid($field.'.id', 'This application belongs to another program.');
                    }
                    if (! $application->user_id && ! filter_var((string) $application->email, FILTER_VALIDATE_EMAIL)) {
                        $this->invalid($field.'.id', 'This application has no account or email to invite.');
                    }
                    $row['application_id'] = $id;
                    break;
                case 'user':
                    if (! $id || ! $this->relatedPerson($organizationId, $id)) {
                        $this->invalid($field.'.id', 'This person is not on your team, a linked provider or one of your applicants.');
                    }
                    $row['user_id'] = $id;
                    break;
                case 'guest':
                    $email = strtolower(trim((string) ($choice['email'] ?? '')));
                    $name = trim((string) ($choice['name'] ?? ''));
                    if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
                        $this->invalid($field.'.email', 'Enter a valid email address.');
                    }
                    if ($name === '' || strlen($name) > 120) {
                        $this->invalid($field.'.name', 'Enter the guest\'s name (at most 120 characters).');
                    }
                    $row['guest_email'] = $email;
                    $row['guest_name'] = $name;
                    break;
            }
            $key = $type.':'.($row['guest_email'] ?? $id);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * The people the choices resolve to, keyed by identity (user:ID, application:ID, email:x).
     *
     * @return array<string, array<string,mixed>>
     */
    public function resolve(array $rows): array
    {
        $people = [];
        $add = function (array $person) use (&$people) {
            $key = $person['user_id'] ? 'user:'.$person['user_id'] : ($person['application_id'] ? 'application:'.$person['application_id'] : 'email:'.strtolower((string) $person['email']));
            $people[$key] ??= $person;
        };

        foreach ($rows as $row) {
            switch ($row['kind']) {
                case 'cohort':
                    foreach (CohortDirectory::memberUserIds((int) $row['cohort_id']) as $userId) {
                        $add($this->personFromUser($userId, 'cohort', (int) $row['cohort_id']));
                    }
                    break;
                case 'round':
                    ProgramApplication::where('current_round_id', $row['round_id'])->whereIn('round_status', self::ACTIVE_ROUND_STATUSES)
                        ->whereNotIn('status', ['rejected', 'withdrawn', 'draft'])->orderBy('id')
                        ->each(function (ProgramApplication $application) use ($add) {
                            if ($person = $this->personFromApplication($application, 'round')) {
                                $add($person);
                            }
                        });
                    break;
                case 'application':
                    $application = ProgramApplication::find($row['application_id']);
                    if ($application && ($person = $this->personFromApplication($application, 'application'))) {
                        $add($person);
                    }
                    break;
                case 'user':
                    $add($this->personFromUser((int) $row['user_id'], 'user', null));
                    break;
                case 'guest':
                    $add(['user_id' => null, 'application_id' => null, 'email' => $row['guest_email'], 'name' => $row['guest_name'], 'source' => 'guest', 'cohort_id' => null]);
                    break;
            }
        }

        // A guest whose email is already invited through their account is the same person
        $accountEmails = [];
        foreach ($people as $person) {
            if ($person['user_id'] && $person['email']) {
                $accountEmails[strtolower($person['email'])] = true;
            }
        }
        foreach ($people as $key => $person) {
            if (! $person['user_id'] && $person['email'] && isset($accountEmails[strtolower($person['email'])])) {
                unset($people[$key]);
            }
        }

        return $people;
    }

    /**
     * Stores the choices and brings the attendee list in line with them.
     *
     * @return array{added: list<SessionAttendee>, removed: list<SessionAttendee>, count: int}
     */
    public function sync(CalendarSession $session, array $rows, ?int $byUserId): array
    {
        $people = $this->resolve($rows);
        $this->assertCapacity($session, count($people));

        return DB::transaction(function () use ($session, $rows, $people, $byUserId) {
            SessionParticipant::where('session_id', $session->id)->delete();
            foreach ($rows as $row) {
                SessionParticipant::create($row + ['session_id' => $session->id, 'organization_id' => $session->organization_id, 'added_by' => $byUserId]);
            }

            $existing = SessionAttendee::where('session_id', $session->id)->get()->keyBy(fn (SessionAttendee $a) => $a->identity());
            $added = [];
            foreach ($people as $key => $person) {
                if ($existing->has($key)) {
                    continue;
                }
                $added[] = SessionAttendee::create($person + ['session_id' => $session->id, 'organization_id' => $session->organization_id, 'status' => 'expected']);
            }
            $removed = [];
            foreach ($existing as $key => $attendee) {
                if (! isset($people[$key]) && $attendee->status === 'expected') {
                    $removed[] = $attendee;
                    $attendee->delete();
                }
            }

            return ['added' => $added, 'removed' => $removed, 'count' => SessionAttendee::where('session_id', $session->id)->count()];
        });
    }

    /** A member joined a cohort this session invites: add them while seats remain. Returns the new row, or null. */
    public function addCohortMember(CalendarSession $session, int $cohortId, int $userId): ?SessionAttendee
    {
        $exists = SessionAttendee::where('session_id', $session->id)->where('user_id', $userId)->exists();
        if ($exists) {
            return null;
        }
        if ($session->capacity && SessionAttendee::where('session_id', $session->id)->count() >= $session->capacity) {
            throw new AccessRefused('This session is full.', 'over_capacity', 422);
        }

        return SessionAttendee::create($this->personFromUser($userId, 'cohort', $cohortId) + [
            'session_id' => $session->id, 'organization_id' => $session->organization_id, 'status' => 'expected',
        ]);
    }

    /** A member left a cohort: take them off unless they were invited another way or already marked */
    public function removeCohortMember(CalendarSession $session, int $cohortId, int $userId): ?SessionAttendee
    {
        $attendee = SessionAttendee::where('session_id', $session->id)->where('user_id', $userId)->first();
        if (! $attendee || $attendee->status !== 'expected') {
            return null;
        }
        $rows = SessionParticipant::where('session_id', $session->id)->get()->map(fn ($p) => $p->only(['kind', 'cohort_id', 'round_id', 'application_id', 'user_id', 'guest_name', 'guest_email']))->all();
        $people = $this->resolve($rows);
        if (isset($people['user:'.$userId])) {
            return null; // still invited (another cohort, their application, by name)
        }
        $attendee->delete();

        return $attendee;
    }

    public function assertCapacity(CalendarSession $session, int $count): void
    {
        $max = (int) config('calendar_module.max_attendees', 1000);
        if ($count > $max) {
            $this->invalid('participants', "A session can invite at most {$max} people.", 'too_many');
        }
        if ($session->capacity && $count > $session->capacity) {
            throw new AccessRefused("This would invite {$count} people, more than the session's capacity of {$session->capacity}.", 'over_capacity', 422, [
                'errors' => ['participants' => ["The session holds {$session->capacity} people; these choices invite {$count}."]],
                'invited' => $count, 'capacity' => $session->capacity,
            ]);
        }
    }

    /** An active team member, the owner, a linked provider, an applicant to one of the organization's programs */
    public function relatedPerson(int $organizationId, int $userId): bool
    {
        if (! User::whereKey($userId)->exists()) {
            return false;
        }
        if ((int) Organization::whereKey($organizationId)->value('owner_user_id') === $userId) {
            return true;
        }
        if (OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $userId)->where('status', 'active')->exists()) {
            return true;
        }
        if (OrganizationProvider::has($organizationId, $userId)) {
            return true;
        }
        if (CohortDirectory::cohortIdsOf($userId, $organizationId) !== []) {
            return true;
        }

        return ProgramApplication::where('user_id', $userId)->pluck('program_id')->unique()
            ->contains(fn ($programId) => $this->programInOrganization($programId, $organizationId));
    }

    public function programInOrganization($programId, int $organizationId): bool
    {
        if (! $programId) {
            return false;
        }
        $program = Program::find($programId);

        return $program !== null && $program->organizationId() === $organizationId;
    }

    private function personFromUser(int $userId, string $source, ?int $cohortId): array
    {
        $user = User::find($userId);

        return [
            'user_id' => $userId,
            'application_id' => null,
            'email' => $user?->email,
            'name' => $user ? self::nameOf($user) : null,
            'source' => $source,
            'cohort_id' => $cohortId,
        ];
    }

    private function personFromApplication(ProgramApplication $application, string $source): ?array
    {
        if ($application->user_id) {
            $person = $this->personFromUser((int) $application->user_id, $source, null);
            $person['application_id'] = (int) $application->id;

            return $person;
        }
        $email = strtolower(trim((string) $application->email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return [
            'user_id' => null,
            'application_id' => (int) $application->id,
            'email' => $email,
            'name' => $application->contact_person_name ?: $application->startup_name,
            'source' => $source,
            'cohort_id' => null,
        ];
    }

    public static function nameOf(User $user): string
    {
        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->display_name ?: (string) $user->email);
    }

    private function invalid(string $field, string $message, string $code = 'invalid'): never
    {
        throw new AccessRefused($message, $code, 422, ['errors' => [$field => [$message]]]);
    }
}
