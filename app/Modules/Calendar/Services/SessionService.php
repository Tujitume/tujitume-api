<?php

namespace App\Modules\Calendar\Services;

use App\Models\Auth\OrganizationUserRole;
use App\Models\Auth\User;
use App\Models\Organizations\Organization;
use App\Models\Organizations\OrganizationProvider;
use App\Models\Programs\Program;
use App\Models\Programs\Rounds\ProgramRound;
use App\Modules\Access\AccessAudit;
use App\Modules\Access\AccessRefused;
use App\Modules\Calendar\Contracts\CalendarSync;
use App\Modules\Calendar\Contracts\LibraryLookup;
use App\Modules\Calendar\Contracts\SurveyLookup;
use App\Modules\Calendar\Events\SessionCompleted;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionAttendee;
use App\Modules\Calendar\Models\SessionMaterial;
use App\Modules\Calendar\Models\SessionParticipant;
use App\Modules\Calendar\Support\ActivityTypes;
use App\Modules\Calendar\Support\CheckinToken;
use App\Modules\Calendar\Support\CheckinWindow;
use App\Service\Misc\ErrorLogService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Sessions: create, change, publish (invitations), reschedule, cancel, complete, delete; who is invited; attendance
 * (the register, QR and guest check-in). Every change is audited with old and new values and tells the people it
 * concerns (SessionNotifier). Times are typed as a date, a start time and a duration in the session's own zone, and
 * stored in UTC.
 */
class SessionService
{
    /** Fields whose change is news for the people invited (an update with a new SEQUENCE) */
    private const NEWS_FIELDS = ['title', 'instructions', 'format', 'venue_name', 'venue_address', 'map_url', 'latitude', 'longitude', 'virtual_url', 'virtual_notes'];

    /** Fields audited on create and update (never the check-in nonce) */
    private const AUDITED = ['title', 'activity_type', 'program_id', 'round_id', 'instructions', 'starts_at', 'ends_at', 'duration_minutes', 'timezone',
        'format', 'venue_name', 'venue_address', 'map_url', 'latitude', 'longitude', 'virtual_url', 'virtual_notes', 'facilitator_user_id', 'facilitator_kind',
        'capacity', 'attendance_required', 'checkin_method', 'completion_rule', 'completion_notes', 'reminders', 'feedback_survey_id', 'status'];

    public function __construct(
        private AttendeeService $attendees,
        private ConflictFinder $conflicts,
        private SessionNotifier $notifier,
    ) {
    }

    /** Validation rules for create (all) or update (sometimes) */
    public static function rules(bool $partial): array
    {
        $req = $partial ? ['sometimes', 'required'] : ['required'];
        $opt = $partial ? ['sometimes', 'nullable'] : ['nullable'];

        return [
            'title' => [...$req, 'string', 'max:200'],
            'activity_type' => [...$req, Rule::in(ActivityTypes::SESSION)],
            'instructions' => [...$opt, 'string', 'max:5000'],
            'program_id' => [...$opt, 'integer'],
            'round_id' => [...$opt, 'integer'],
            'date' => [...$req, 'date_format:Y-m-d'],
            'start_time' => [...$req, 'date_format:H:i'],
            'duration_minutes' => [...$req, 'integer', 'min:5', 'max:1440'],
            'timezone' => [...$req, 'string', 'timezone'],
            'format' => [...$req, Rule::in(CalendarSession::FORMATS)],
            'venue_name' => [...$opt, 'string', 'max:200'],
            'venue_address' => [...$opt, 'string', 'max:500'],
            'map_url' => [...$opt, 'url', 'max:500', 'starts_with:https://,http://'],
            'latitude' => [...$opt, 'numeric', 'between:-90,90'],
            'longitude' => [...$opt, 'numeric', 'between:-180,180'],
            'virtual_url' => [...$opt, 'url', 'max:500', 'starts_with:https://'],
            'virtual_notes' => [...$opt, 'string', 'max:500'],
            'facilitator_user_id' => [...$opt, 'integer'],
            'capacity' => [...$opt, 'integer', 'min:1', 'max:'.(int) config('calendar_module.max_attendees', 1000)],
            'attendance_required' => ['sometimes', 'boolean'],
            'checkin_method' => ['sometimes', Rule::in(CalendarSession::CHECKIN_METHODS)],
            'completion_rule' => ['sometimes', Rule::in(CalendarSession::COMPLETION_RULES)],
            'completion_notes' => [...$opt, 'string', 'max:1000'],
            'reminders' => [...$opt, 'array', 'max:5'],
            'reminders.*' => ['integer', 'min:5', 'max:20160', 'distinct'],
            'feedback_survey_id' => [...$opt, 'integer'],
            'materials' => [...$opt, 'array', 'max:30'],
            'materials.*.phase' => ['required', Rule::in(SessionMaterial::PHASES)],
            'materials.*.kind' => ['required', Rule::in(SessionMaterial::KINDS)],
            'materials.*.title' => ['nullable', 'string', 'max:200'],
            'materials.*.url' => ['nullable', 'url', 'max:500', 'starts_with:https://,http://'],
            'materials.*.id' => ['nullable', 'integer'],
            'participants' => [...$opt, 'array', 'max:200'],
            'participants.*.type' => ['required', Rule::in(SessionParticipant::KINDS)],
            'participants.*.id' => ['nullable', 'integer'],
            'participants.*.name' => ['nullable', 'string', 'max:120'],
            'participants.*.email' => ['nullable', 'string', 'max:190'],
            'override_conflicts' => ['sometimes', 'boolean'],
            'override_reason' => ['nullable', 'string', 'max:500'],
            'publish' => ['sometimes', 'boolean'],
        ];
    }

    // ── Create and change ──────────────────────────────────────────────────────────────────────────────

    public function create(User $actor, int $organizationId, array $data): CalendarSession
    {
        [$programId, $roundId] = $this->placement($organizationId, $data['program_id'] ?? null, $data['round_id'] ?? null);
        [$startsAt, $endsAt] = $this->times($data['date'], $data['start_time'], (int) $data['duration_minutes'], $data['timezone']);
        $this->assertFuture($startsAt);
        [$facilitatorKind, $facilitatorId] = $this->facilitator($organizationId, $data['facilitator_user_id'] ?? null);
        $attributes = [
            'organization_id' => $organizationId,
            'program_id' => $programId,
            'round_id' => $roundId,
            'activity_type' => $data['activity_type'],
            'title' => trim($data['title']),
            'instructions' => $this->clean($data['instructions'] ?? null),
            'starts_at' => $startsAt->copy()->utc(),
            'ends_at' => $endsAt->copy()->utc(),
            'duration_minutes' => (int) $data['duration_minutes'],
            'timezone' => $data['timezone'],
            'format' => $data['format'],
            'venue_name' => $this->clean($data['venue_name'] ?? null),
            'venue_address' => $this->clean($data['venue_address'] ?? null),
            'map_url' => $data['map_url'] ?? null,
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'virtual_url' => $data['virtual_url'] ?? null,
            'virtual_notes' => $this->clean($data['virtual_notes'] ?? null),
            'facilitator_kind' => $facilitatorKind,
            'facilitator_user_id' => $facilitatorId,
            'capacity' => $data['capacity'] ?? null,
            'attendance_required' => (bool) ($data['attendance_required'] ?? true),
            'checkin_method' => $data['checkin_method'] ?? 'both',
            'completion_rule' => $data['completion_rule'] ?? 'attended',
            'completion_notes' => $this->clean($data['completion_notes'] ?? null),
            'reminders' => $this->reminders($data['reminders'] ?? null),
            'feedback_survey_id' => $this->survey($organizationId, $data['feedback_survey_id'] ?? null),
            'status' => 'draft',
            'uid' => (string) Str::uuid().'@tujitume',
            'sequence' => 0,
            'checkin_nonce' => CheckinToken::newNonce(),
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ];
        $this->assertPlace($attributes);
        $materials = array_key_exists('materials', $data) ? $this->materials($organizationId, (array) ($data['materials'] ?? [])) : [];
        $choices = isset($data['participants']) ? $this->attendees->validateChoices($organizationId, $programId, (array) $data['participants']) : [];
        $conflicts = $this->conflictsOrRefuse($organizationId, $attributes, $this->cohortIdsOf($choices), null, $data);

        $session = DB::transaction(function () use ($attributes, $materials, $choices, $actor, $organizationId, $conflicts, $data) {
            $session = CalendarSession::create($attributes);
            $this->storeMaterials($session, $materials);
            if ($choices) {
                $this->attendees->sync($session, $choices, (int) $actor->id);
            }
            AccessAudit::log($organizationId, $actor, 'session_created', 'calendar_session', (int) $session->id, $session->title,
                $this->auditValues([], $this->audited($session)) + ($choices ? ['participants' => ['old' => null, 'new' => count($choices)]] : []));
            $this->auditOverride($organizationId, $actor, $session, $conflicts, $data);

            return $session;
        });

        if (! empty($data['publish'])) {
            $session = $this->publish($actor, $session);
        }

        return $session->fresh();
    }

    public function update(User $actor, CalendarSession $session, array $data): CalendarSession
    {
        $organizationId = (int) $session->organization_id;
        $timeFields = array_intersect(array_keys($data), ['date', 'start_time', 'duration_minutes', 'timezone']);

        if ($session->status === 'cancelled') {
            throw new AccessRefused('A cancelled session cannot be changed.', 'session_closed', 422);
        }
        if ($session->status === 'completed') {
            $allowed = ['materials', 'completion_notes'];
            $other = array_diff(array_keys(array_diff_key($data, array_flip(['override_conflicts', 'override_reason', 'publish']))), $allowed);
            if ($other) {
                throw new AccessRefused('A completed session only takes post-session materials and completion notes.', 'session_closed', 422, ['fields' => array_values($other)]);
            }
        }
        if ($timeFields && $session->status === 'scheduled') {
            throw new AccessRefused('Use reschedule to change the time of a published session (everyone is told).', 'use_reschedule', 422, [
                'errors' => ['date' => ['Use reschedule to change the time of a published session.']],
            ]);
        }

        $old = $this->audited($session);
        $oldFacilitator = $session->facilitator_user_id ? (int) $session->facilitator_user_id : null;
        $changes = [];
        foreach (['title', 'activity_type', 'instructions', 'format', 'venue_name', 'venue_address', 'map_url', 'latitude', 'longitude', 'virtual_url',
            'virtual_notes', 'capacity', 'attendance_required', 'checkin_method', 'completion_rule', 'completion_notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field];
                $changes[$field] = is_string($value) && ! in_array($field, ['map_url', 'virtual_url'], true) ? $this->clean($value) : $value;
            }
        }
        if (isset($changes['title'])) {
            $changes['title'] = trim((string) $changes['title']);
        }
        if (array_key_exists('reminders', $data)) {
            $changes['reminders'] = $this->reminders($data['reminders']);
        }
        if (array_key_exists('feedback_survey_id', $data)) {
            $changes['feedback_survey_id'] = $this->survey($organizationId, $data['feedback_survey_id']);
        }
        if (array_key_exists('program_id', $data) || array_key_exists('round_id', $data)) {
            [$changes['program_id'], $changes['round_id']] = $this->placement($organizationId,
                array_key_exists('program_id', $data) ? $data['program_id'] : $session->program_id,
                array_key_exists('round_id', $data) ? $data['round_id'] : $session->round_id);
        }
        if (array_key_exists('facilitator_user_id', $data)) {
            [$changes['facilitator_kind'], $changes['facilitator_user_id']] = $this->facilitator($organizationId, $data['facilitator_user_id']);
        }
        if ($timeFields) {
            $zone = $data['timezone'] ?? $session->timezone;
            $local = $session->starts_at->copy()->setTimezone($session->timezone);
            [$startsAt, $endsAt] = $this->times($data['date'] ?? $local->format('Y-m-d'), $data['start_time'] ?? $local->format('H:i'),
                (int) ($data['duration_minutes'] ?? $session->duration_minutes), $zone);
            $this->assertFuture($startsAt);
            $changes += ['starts_at' => $startsAt->copy()->utc(), 'ends_at' => $endsAt->copy()->utc(),
                'duration_minutes' => (int) ($data['duration_minutes'] ?? $session->duration_minutes), 'timezone' => $zone];
        }
        $this->assertPlace(array_merge($session->only(['format', 'venue_name', 'venue_address', 'virtual_url']), $changes));
        if (isset($changes['capacity']) && $changes['capacity']) {
            $this->attendees->assertCapacity($session->fill(['capacity' => $changes['capacity']]), SessionAttendee::where('session_id', $session->id)->count());
        }

        $materials = array_key_exists('materials', $data) ? $this->materials($organizationId, (array) ($data['materials'] ?? [])) : null;
        $choices = array_key_exists('participants', $data)
            ? $this->attendees->validateChoices($organizationId, $changes['program_id'] ?? ($session->program_id ? (int) $session->program_id : null), (array) ($data['participants'] ?? []))
            : null;

        $conflicts = [];
        if ($session->isOpen() && ($timeFields || array_intersect(array_keys($changes), ['facilitator_user_id', 'venue_name', 'format']) || $choices !== null)) {
            $plan = array_merge($session->only(['starts_at', 'ends_at', 'facilitator_user_id', 'format', 'venue_name']), $changes);
            $conflicts = $this->conflictsOrRefuse($organizationId, $plan, $choices !== null ? $this->cohortIdsOf($choices) : $session->cohortIds(), (int) $session->id, $data);
        }

        $result = DB::transaction(function () use ($session, $changes, $materials, $choices, $actor, $organizationId, $old, $conflicts, $data) {
            $session->fill($changes + ['updated_by' => $actor->id]);
            $news = $session->status === 'scheduled' && array_intersect(array_keys($session->getDirty()), self::NEWS_FIELDS);
            if ($news) {
                $session->sequence = (int) $session->sequence + 1;
            }
            $session->save();
            $materialChange = false;
            if ($materials !== null) {
                $before = SessionMaterial::where('session_id', $session->id)->count();
                SessionMaterial::where('session_id', $session->id)->delete();
                $this->storeMaterials($session, $materials);
                $materialChange = ['old' => $before, 'new' => count($materials)];
            }
            $sync = $choices !== null ? $this->attendees->sync($session, $choices, (int) $actor->id) : null;

            $audit = $this->auditValues($old, $this->audited($session));
            if ($materialChange) {
                $audit['materials'] = $materialChange;
            }
            if ($audit) {
                AccessAudit::log($organizationId, $actor, 'session_updated', 'calendar_session', (int) $session->id, $session->title, $audit);
            }
            if ($sync && ($sync['added'] || $sync['removed'])) {
                AccessAudit::log($organizationId, $actor, 'participants_changed', 'calendar_session', (int) $session->id, $session->title, [
                    'attendees' => ['old' => $sync['count'] - count($sync['added']) + count($sync['removed']), 'new' => $sync['count']],
                ]);
            }
            $this->auditOverride($organizationId, $actor, $session, $conflicts, $data);

            return ['news' => (bool) $news, 'sync' => $sync];
        });

        if ($session->status === 'scheduled') {
            $this->tellAboutChanges($session, $result['news'], $result['sync'], $oldFacilitator);
        }

        return $session->fresh();
    }

    /** Replace who is invited (PUT participants) */
    public function setParticipants(User $actor, CalendarSession $session, array $participants): CalendarSession
    {
        return $this->update($actor, $session, ['participants' => $participants]);
    }

    // ── Life cycle ─────────────────────────────────────────────────────────────────────────────────────

    public function publish(User $actor, CalendarSession $session): CalendarSession
    {
        if ($session->status !== 'draft') {
            throw new AccessRefused('Only a draft session can be published.', 'invalid_status', 422);
        }
        $this->assertFuture($session->starts_at);
        $session->fill(['status' => 'scheduled', 'published_at' => now(), 'updated_by' => $actor->id])->save();
        AccessAudit::log((int) $session->organization_id, $actor, 'session_published', 'calendar_session', (int) $session->id, $session->title, [
            'status' => ['old' => 'draft', 'new' => 'scheduled'],
        ]);
        $this->notifier->send($session, 'invite', $this->notifier->recipients($session));
        $this->sync()->push($session);

        return $session->fresh();
    }

    public function reschedule(User $actor, CalendarSession $session, array $data): CalendarSession
    {
        if (! $session->isOpen()) {
            throw new AccessRefused('Only a draft or scheduled session can be rescheduled.', 'invalid_status', 422);
        }
        $zone = $data['timezone'] ?? $session->timezone;
        $duration = (int) ($data['duration_minutes'] ?? $session->duration_minutes);
        [$startsAt, $endsAt] = $this->times($data['date'], $data['start_time'], $duration, $zone);
        $this->assertFuture($startsAt);
        $plan = ['starts_at' => $startsAt, 'ends_at' => $endsAt, 'facilitator_user_id' => $session->facilitator_user_id, 'format' => $session->format, 'venue_name' => $session->venue_name];
        $conflicts = $this->conflictsOrRefuse((int) $session->organization_id, $plan, $session->cohortIds(), (int) $session->id, $data);

        $old = ['starts_at' => $session->starts_at->copy()->utc()->toIso8601String(), 'ends_at' => $session->ends_at->copy()->utc()->toIso8601String(), 'timezone' => $session->timezone];
        $scheduled = $session->status === 'scheduled';
        DB::transaction(function () use ($session, $startsAt, $endsAt, $duration, $zone, $actor, $old, $data, $conflicts, $scheduled) {
            $session->fill(['starts_at' => $startsAt->copy()->utc(), 'ends_at' => $endsAt->copy()->utc(), 'duration_minutes' => $duration, 'timezone' => $zone,
                'updated_by' => $actor->id]);
            if ($scheduled) {
                $session->sequence = (int) $session->sequence + 1;
            }
            $session->save();
            AccessAudit::log((int) $session->organization_id, $actor, 'session_rescheduled', 'calendar_session', (int) $session->id, $session->title, [
                'starts_at' => ['old' => $old['starts_at'], 'new' => $session->starts_at->copy()->utc()->toIso8601String()],
                'ends_at' => ['old' => $old['ends_at'], 'new' => $session->ends_at->copy()->utc()->toIso8601String()],
                'timezone' => ['old' => $old['timezone'], 'new' => $zone],
                'reason' => ['old' => null, 'new' => $this->clean($data['reason'] ?? null)],
            ]);
            $this->auditOverride((int) $session->organization_id, $actor, $session, $conflicts, $data);
        });

        if ($scheduled) {
            $this->notifier->send($session, 'update', $this->notifier->recipients($session), ['rescheduled' => true, 'reason' => $this->clean($data['reason'] ?? null)]);
            $this->sync()->push($session);
        }

        return $session->fresh();
    }

    public function cancel(User $actor, CalendarSession $session, ?string $reason): CalendarSession
    {
        if (! $session->isOpen()) {
            throw new AccessRefused('Only a draft or scheduled session can be cancelled.', 'invalid_status', 422);
        }
        $was = $session->status;
        $reason = $this->clean($reason);
        $session->fill(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason, 'updated_by' => $actor->id]);
        if ($was === 'scheduled') {
            $session->sequence = (int) $session->sequence + 1;
        }
        $session->save();
        AccessAudit::log((int) $session->organization_id, $actor, 'session_cancelled', 'calendar_session', (int) $session->id, $session->title, [
            'status' => ['old' => $was, 'new' => 'cancelled'],
            'reason' => ['old' => null, 'new' => $reason],
        ]);
        if ($was === 'scheduled') {
            $this->notifier->send($session, 'cancel', $this->notifier->recipients($session), ['reason' => $reason]);
            $this->sync()->remove($session);
        }

        return $session->fresh();
    }

    /** After its start: unmarked people become absent, then SessionCompleted goes to the other modules */
    public function complete(User $actor, CalendarSession $session): CalendarSession
    {
        if ($session->status !== 'scheduled') {
            throw new AccessRefused('Only a scheduled session can be completed.', 'invalid_status', 422);
        }
        if ($session->starts_at->copy()->utc()->isFuture()) {
            throw new AccessRefused('A session can be completed once it has started.', 'not_started', 422);
        }
        $absent = DB::transaction(function () use ($session, $actor) {
            $absent = SessionAttendee::where('session_id', $session->id)->where('status', 'expected')
                ->update(['status' => 'absent', 'marked_by' => $actor->id, 'marked_at' => now(), 'updated_at' => now()]);
            $session->fill(['status' => 'completed', 'completed_at' => now(), 'updated_by' => $actor->id])->save();
            AccessAudit::log((int) $session->organization_id, $actor, 'session_completed', 'calendar_session', (int) $session->id, $session->title, [
                'status' => ['old' => 'scheduled', 'new' => 'completed'],
                'marked_absent' => ['old' => 0, 'new' => $absent],
            ]);

            return $absent;
        });

        $attended = SessionAttendee::where('session_id', $session->id)->whereNotNull('user_id')->get()
            ->filter(fn (SessionAttendee $a) => $a->attended((string) $session->completion_rule))->pluck('user_id')->map(fn ($id) => (int) $id)->values()->all();
        try {
            event(new SessionCompleted((int) $session->organization_id, $session->program_id ? (int) $session->program_id : null, (int) $session->id,
                $session->cohortIds(), $attended));
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['calendar' => 'session_completed', 'session' => $session->id]);
        }

        return $session->fresh();
    }

    public function delete(User $actor, CalendarSession $session): void
    {
        if (! in_array($session->status, ['draft', 'cancelled'], true)) {
            throw new AccessRefused('Cancel the session first; a scheduled or completed session keeps its record.', 'invalid_status', 422);
        }
        $session->delete();
        AccessAudit::log((int) $session->organization_id, $actor, 'session_deleted', 'calendar_session', (int) $session->id, $session->title, [
            'status' => ['old' => $session->status, 'new' => 'deleted'],
        ]);
    }

    /** Send the invitations again (to everyone, or to the attendees given) */
    public function resendInvitations(User $actor, CalendarSession $session, ?array $attendeeIds): int
    {
        if ($session->status !== 'scheduled') {
            throw new AccessRefused('Invitations go out for a scheduled session only.', 'invalid_status', 422);
        }
        $attendees = SessionAttendee::where('session_id', $session->id)->when($attendeeIds, fn ($q) => $q->whereIn('id', $attendeeIds))->get();
        $recipients = $this->notifier->recipients($session, $attendees, ! $attendeeIds);
        $this->notifier->send($session, 'invite', $recipients);
        AccessAudit::log((int) $session->organization_id, $actor, 'invitations_sent', 'calendar_session', (int) $session->id, $session->title, [
            'recipients' => ['old' => null, 'new' => count($recipients)],
        ]);

        return count($recipients);
    }

    public function rotateCheckinCode(User $actor, CalendarSession $session): CalendarSession
    {
        $session->forceFill(['checkin_nonce' => CheckinToken::newNonce()])->save();
        AccessAudit::log((int) $session->organization_id, $actor, 'checkin_code_rotated', 'calendar_session', (int) $session->id, $session->title, null);

        return $session->fresh();
    }

    // ── Attendance ─────────────────────────────────────────────────────────────────────────────────────

    /**
     * The register by hand (staff or the facilitator): [{attendee_id, status, note?}]
     *
     * @return int how many changed
     */
    public function mark(User $actor, CalendarSession $session, array $marks): int
    {
        if (! in_array($session->status, ['scheduled', 'completed'], true)) {
            throw new AccessRefused('Attendance is taken for a scheduled or completed session.', 'invalid_status', 422);
        }
        if (! CheckinWindow::hasOpened($session)) {
            throw new AccessRefused('Attendance can be taken from one hour before the start.', 'too_early', 422);
        }
        $ids = array_map(fn ($m) => (int) $m['attendee_id'], $marks);
        $attendees = SessionAttendee::where('session_id', $session->id)->whereIn('id', $ids)->get()->keyBy('id');
        $missing = array_values(array_diff($ids, $attendees->keys()->map(fn ($id) => (int) $id)->all()));
        if ($missing) {
            throw new AccessRefused('These people are not on this session\'s list.', 'invalid', 422, ['errors' => ['marks' => ['Unknown attendee: '.implode(', ', $missing)]], 'attendee_ids' => $missing]);
        }

        return DB::transaction(function () use ($actor, $session, $marks, $attendees) {
            $changes = [];
            foreach ($marks as $mark) {
                $attendee = $attendees[(int) $mark['attendee_id']];
                $old = $attendee->status;
                $new = (string) $mark['status'];
                $note = array_key_exists('note', $mark) ? $this->clean($mark['note']) : $attendee->note;
                if ($old === $new && $note === $attendee->note) {
                    continue;
                }
                $attendee->fill([
                    'status' => $new,
                    'note' => $note,
                    'marked_by' => $actor->id,
                    'marked_at' => now(),
                    'checkin_method' => in_array($new, ['present', 'late'], true) ? ($attendee->checkin_method ?: 'manual') : $attendee->checkin_method,
                    'checked_in_at' => in_array($new, ['present', 'late'], true) ? ($attendee->checked_in_at ?: now()) : ($new === 'expected' ? null : $attendee->checked_in_at),
                ])->save();
                if ($old !== $new) {
                    $changes['attendee:'.$attendee->id] = ['old' => $old, 'new' => $new];
                }
            }
            if ($changes) {
                AccessAudit::log((int) $session->organization_id, $actor, 'attendance_marked', 'calendar_session', (int) $session->id, $session->title, $changes);
            }

            return count($changes);
        });
    }

    /** A signed-in invitee scans the session's QR */
    public function checkInWithCode(User $user, string $token): array
    {
        $sessionId = CheckinToken::sessionIdOf($token);
        $session = $sessionId ? CalendarSession::find($sessionId) : null;
        if (! $session || ! CheckinToken::verifySession($session, $token) || ! \App\Modules\Access\Modules::on('calendar', (int) $session->organization_id)) {
            throw new AccessRefused('This check-in code is not valid.', 'invalid_code', 404);
        }
        if (! in_array($session->checkin_method, ['qr', 'both'], true)) {
            throw new AccessRefused('This session takes attendance by hand.', 'manual_only', 422);
        }
        $attendee = SessionAttendee::where('session_id', $session->id)->where('user_id', $user->id)->first();
        if (! $attendee) {
            throw new AccessRefused('You are not on this session\'s list. Ask the facilitator to add you.', 'not_invited', 403);
        }

        return [$session, $this->recordCheckin($session, $attendee, 'qr', $user)];
    }

    /** A guest invitee (no account) opens their personal link: check-in only (Q-03) */
    public function checkInGuest(string $token): array
    {
        [$session, $attendee] = $this->guestFromToken($token);

        return [$session, $this->recordCheckin($session, $attendee, 'guest_link', null)];
    }

    /** @return array{0: CalendarSession, 1: SessionAttendee} */
    public function guestFromToken(string $token): array
    {
        $attendeeId = CheckinToken::attendeeIdOf($token);
        $attendee = $attendeeId ? SessionAttendee::find($attendeeId) : null;
        $session = $attendee ? CalendarSession::find($attendee->session_id) : null;
        if (! $attendee || ! $session || $attendee->user_id || ! CheckinToken::verifyGuest($session, $attendee, $token)
            || ! \App\Modules\Access\Modules::on('calendar', (int) $session->organization_id)) {
            throw new AccessRefused('This check-in link is not valid.', 'invalid_code', 404);
        }

        return [$session, $attendee];
    }

    private function recordCheckin(CalendarSession $session, SessionAttendee $attendee, string $method, ?User $user): SessionAttendee
    {
        if ($session->status !== 'scheduled') {
            throw new AccessRefused('Check-in is closed for this session.', 'checkin_closed', 422);
        }
        if (! CheckinWindow::isOpen($session)) {
            $w = CheckinWindow::for($session);
            throw new AccessRefused('Check-in is open from one hour before the start until 30 minutes after the end.', 'checkin_closed', 422, [
                'opens_at' => $w['opens']->toIso8601String(), 'closes_at' => $w['closes']->toIso8601String(),
            ]);
        }
        if (in_array($attendee->status, ['present', 'late'], true)) {
            return $attendee; // already checked in: nothing changes
        }
        $old = $attendee->status;
        $attendee->fill(['status' => CheckinWindow::statusNow($session), 'checked_in_at' => now(), 'checkin_method' => $method])->save();
        AccessAudit::log((int) $session->organization_id, $user, 'checkin_recorded', 'calendar_session', (int) $session->id, $session->title, [
            'attendee:'.$attendee->id => ['old' => $old, 'new' => $attendee->status],
            'method' => ['old' => null, 'new' => $method],
        ]);

        return $attendee;
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{0: ?int, 1: ?int} the program and round, inside the organization */
    private function placement(int $organizationId, $programId, $roundId): array
    {
        $programId = $programId ? (int) $programId : null;
        $roundId = $roundId ? (int) $roundId : null;
        if ($roundId) {
            $round = ProgramRound::find($roundId);
            if (! $round || ! $this->attendees->programInOrganization($round->program_id, $organizationId)) {
                $this->invalid('round_id', 'This round was not found in your organization.');
            }
            if ($programId && (int) $round->program_id !== $programId) {
                $this->invalid('round_id', 'This round belongs to another program.');
            }
            $programId = (int) $round->program_id;
        }
        if ($programId && ! $this->attendees->programInOrganization($programId, $organizationId)) {
            $this->invalid('program_id', 'This program was not found in your organization.');
        }

        return [$programId, $roundId];
    }

    /** @return array{0: CarbonInterface, 1: CarbonInterface} */
    private function times(string $date, string $start, int $duration, string $zone): array
    {
        try {
            $startsAt = Carbon::createFromFormat('Y-m-d H:i', $date.' '.$start, $zone);
        } catch (\Throwable) {
            $this->invalid('date', 'Enter a valid date and start time.');
        }
        if (! $startsAt) {
            $this->invalid('date', 'Enter a valid date and start time.');
        }
        $startsAt->second(0);

        return [$startsAt, $startsAt->copy()->addMinutes($duration)];
    }

    private function assertFuture(CarbonInterface $startsAt): void
    {
        if ($startsAt->copy()->utc()->lessThanOrEqualTo(now()->utc())) {
            $this->invalid('date', 'The session must start in the future.');
        }
    }

    /** A physical session needs a venue, a virtual one a link, a hybrid one both */
    private function assertPlace(array $a): void
    {
        $format = $a['format'] ?? 'physical';
        if (in_array($format, ['physical', 'hybrid'], true) && trim((string) ($a['venue_name'] ?? '')) === '' && trim((string) ($a['venue_address'] ?? '')) === '') {
            $this->invalid('venue_name', 'Enter the venue for a physical or hybrid session.');
        }
        if (in_array($format, ['virtual', 'hybrid'], true) && trim((string) ($a['virtual_url'] ?? '')) === '') {
            $this->invalid('virtual_url', 'Enter the meeting link for a virtual or hybrid session.');
        }
    }

    /** @return array{0: ?string, 1: ?int} the facilitator's kind and id: a team member (or the owner) or a linked provider */
    private function facilitator(int $organizationId, $userId): array
    {
        $userId = $userId ? (int) $userId : null;
        if (! $userId) {
            return [null, null];
        }
        $owner = (int) Organization::whereKey($organizationId)->value('owner_user_id') === $userId;
        if ($owner || OrganizationUserRole::where('organization_id', $organizationId)->where('user_id', $userId)->where('status', 'active')->exists()) {
            return ['team', $userId];
        }
        if (OrganizationProvider::has($organizationId, $userId) || self::isTrainer($userId, $organizationId)) {
            return ['provider', $userId]; // an external trainer or service provider (Q-03)
        }
        $this->invalid('facilitator_user_id', 'Choose an active team member or a service provider linked to your organization.');
    }

    /** An active trainer of the organization (the Trainers module, Phase 5, when installed) */
    public static function isTrainer(int $userId, int $organizationId): bool
    {
        $directory = 'App\\Modules\\Trainers\\Support\\TrainerDirectory';
        try {
            return class_exists($directory) && $directory::isTrainer($userId, $organizationId);
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<int>|null minutes before the start, largest first */
    private function reminders($reminders): ?array
    {
        if ($reminders === null) {
            return null;
        }
        $list = array_values(array_unique(array_map('intval', (array) $reminders)));
        rsort($list);

        return $list;
    }

    private function survey(int $organizationId, $surveyId): ?int
    {
        if (! $surveyId) {
            return null;
        }
        $lookup = app(SurveyLookup::class);
        if (! $lookup->available($organizationId)) {
            throw new AccessRefused('Surveys are not available yet.', 'not_available', 422, ['errors' => ['feedback_survey_id' => ['Surveys are not available yet.']]]);
        }
        if ($lookup->titleOf($organizationId, (int) $surveyId) === null) {
            $this->invalid('feedback_survey_id', 'This survey was not found in your organization.');
        }

        return (int) $surveyId;
    }

    /** @return list<array<string,mixed>> */
    private function materials(int $organizationId, array $items): array
    {
        $rows = [];
        foreach (array_values($items) as $i => $item) {
            $kind = $item['kind'];
            if ($kind === 'library_item') {
                $lookup = app(LibraryLookup::class);
                if (! $lookup->available($organizationId)) {
                    throw new AccessRefused('The Library is not available yet.', 'not_available', 422, ['errors' => ["materials.{$i}.id" => ['The Library is not available yet.']]]);
                }
                $title = empty($item['id']) ? null : $lookup->titleOf($organizationId, (int) $item['id']);
                if ($title === null) {
                    $this->invalid("materials.{$i}.id", 'This library item was not found in your organization.');
                }
                $rows[] = ['phase' => $item['phase'], 'kind' => $kind, 'title' => trim((string) ($item['title'] ?? '')) ?: Str::limit($title, 200, ''), 'url' => null,
                    'library_item_id' => (int) $item['id'], 'position' => $i];
                continue;
            }
            if (empty($item['url'])) {
                $this->invalid("materials.{$i}.url", 'Enter the link.');
            }
            if (trim((string) ($item['title'] ?? '')) === '') {
                $this->invalid("materials.{$i}.title", 'Enter a title.');
            }
            $rows[] = ['phase' => $item['phase'], 'kind' => $kind, 'title' => trim($item['title']), 'url' => $item['url'], 'library_item_id' => null, 'position' => $i];
        }

        return $rows;
    }

    private function storeMaterials(CalendarSession $session, array $rows): void
    {
        foreach ($rows as $row) {
            SessionMaterial::create($row + ['session_id' => $session->id]);
        }
    }

    /** @return list<int> */
    private function cohortIdsOf(array $choices): array
    {
        return array_values(array_unique(array_map(fn ($c) => (int) $c['cohort_id'], array_filter($choices, fn ($c) => $c['kind'] === 'cohort'))));
    }

    /** Conflicts warn: 409 with the list, unless the person overrides with a reason */
    private function conflictsOrRefuse(int $organizationId, array $plan, array $cohortIds, ?int $ignoreId, array $data): array
    {
        $moment = fn ($v) => $v instanceof \DateTimeInterface ? Carbon::instance($v) : Carbon::parse((string) $v, 'UTC');
        $found = $this->conflicts->find($organizationId, [
            'starts_at' => $moment($plan['starts_at']), 'ends_at' => $moment($plan['ends_at']),
            'facilitator_user_id' => $plan['facilitator_user_id'] ?? null, 'format' => $plan['format'] ?? 'physical',
            'venue_name' => $plan['venue_name'] ?? null, 'cohort_ids' => $cohortIds,
        ], $ignoreId);
        if (! $found) {
            return [];
        }
        if (empty($data['override_conflicts'])) {
            throw new AccessRefused('This time clashes with other sessions.', 'conflicts', 409, ['conflicts' => $found]);
        }
        if (trim((string) ($data['override_reason'] ?? '')) === '') {
            $this->invalid('override_reason', 'Say why the session goes ahead despite the clash.');
        }

        return $found;
    }

    private function auditOverride(int $organizationId, User $actor, CalendarSession $session, array $conflicts, array $data): void
    {
        if (! $conflicts) {
            return;
        }
        AccessAudit::log($organizationId, $actor, 'conflict_overridden', 'calendar_session', (int) $session->id, $session->title, [
            'conflicts' => ['old' => null, 'new' => array_values(array_unique(array_map(fn ($c) => $c['type'].':'.$c['session_id'], $conflicts)))],
            'reason' => ['old' => null, 'new' => $this->clean($data['override_reason'] ?? null)],
        ]);
    }

    /** Tell people about a change to a scheduled session */
    private function tellAboutChanges(CalendarSession $session, bool $news, ?array $sync, ?int $oldFacilitator): void
    {
        $added = $sync['added'] ?? [];
        $removed = $sync['removed'] ?? [];
        $addedIds = array_map(fn ($a) => (int) $a->id, $added);
        if ($news) {
            $everyone = SessionAttendee::where('session_id', $session->id)->whereNotIn('id', $addedIds ?: [0])->get();
            $this->notifier->send($session, 'update', $this->notifier->recipients($session, $everyone, $oldFacilitator === ($session->facilitator_user_id ? (int) $session->facilitator_user_id : null)));
        }
        if ($added) {
            $this->notifier->send($session, 'invite', $this->notifier->recipients($session, $added, false));
        }
        if ($removed) {
            $this->notifier->send($session, 'removed', $this->notifier->recipients($session, $removed, false));
        }
        $newFacilitator = $session->facilitator_user_id ? (int) $session->facilitator_user_id : null;
        if ($newFacilitator !== $oldFacilitator) {
            if ($newFacilitator) {
                $this->notifier->send($session, 'facilitator', $this->notifier->recipients($session, [], true));
            }
            if ($oldFacilitator && ($old = User::find($oldFacilitator))) {
                $this->notifier->send($session, 'removed', [['user_id' => (int) $old->id, 'email' => $old->email, 'name' => AttendeeService::nameOf($old), 'attendee_id' => null, 'role' => 'facilitator']]);
            }
        }
        if ($news || $added || $removed || $newFacilitator !== $oldFacilitator) {
            $this->sync()->push($session);
        }
    }

    private function audited(CalendarSession $session): array
    {
        $values = [];
        foreach (self::AUDITED as $field) {
            $value = $session->getAttribute($field);
            if ($value instanceof CarbonInterface) {
                $value = $value->copy()->utc()->toIso8601String();
            }
            $values[$field] = $value;
        }

        return $values;
    }

    private function auditValues(array $old, array $new): array
    {
        $changes = [];
        foreach ($new as $field => $value) {
            $before = $old[$field] ?? null;
            if ($old === [] ? $value !== null : $before != $value) {
                $changes[$field] = ['old' => $before, 'new' => $value];
            }
        }

        return $changes;
    }

    private function sync(): CalendarSync
    {
        return app(CalendarSync::class);
    }

    private function clean($value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value === '' ? null : $value;
    }

    private function invalid(string $field, string $message): never
    {
        throw new AccessRefused($message, 'invalid', 422, ['errors' => [$field => [$message]]]);
    }
}
