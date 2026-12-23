<?php

namespace App\Modules\Meetings\Support;

use App\Models\Auth\User;
use App\Models\Communication\Meeting;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Features;
use App\Modules\Access\Modules;
use App\Modules\Meetings\Exceptions\MeetingException;
use App\Service\Organization\OrganizationPermission;
use Illuminate\Support\Collection;

/**
 * Who may see and act on a meeting.
 *
 * Participants: the host changes and cancels the whole meeting and marks attendance; an invitee accepts, declines or
 * cancels their own row. People allowed to see the linked record (its module's resolver) may open the meeting.
 *
 * Team access levels (Gate 3, only while the meetings switch is on): for a meeting of an organization (linked to its
 * record, or booked from its dashboard, i.e. organization_id is set or named by the request), a team member of that
 * organization who is not its owner needs meetings.create to book and meetings.edit to change or cancel when the
 * meetings module is on for the organization (the access engine decides, on the meeting's program). Otherwise the
 * legacy Viewer level (and an ended membership) cannot book, change or cancel there. Applicants, coaches and service
 * providers outside the team are not affected.
 */
final class MeetingAccess
{
    /** Is the person on this organization's team (owner or member of a program organization)? */
    public static function onTeam(User $user, int $organizationId): bool
    {
        return Features::organizationOf($user) === $organizationId;
    }

    /**
     * Refuses (403 not_allowed) a team member without the level for this organization's meeting.
     * $permission: meetings.create (book) or meetings.edit (change or cancel).
     */
    public static function checkTeamLevel(User $user, ?int $organizationId, string $permission, ?int $programId = null): void
    {
        if (! $organizationId || ! MeetingsModule::active() || ! self::onTeam($user, $organizationId)) {
            return;
        }
        $role = OrganizationPermission::roleOf($user);
        if ($role === null || $role === OrganizationPermission::OWNER) {
            return;
        }
        if (Modules::on(MeetingsModule::KEY, $organizationId)) {
            $probe = new Meeting(['organization_id' => $organizationId, 'program_id' => $programId]);
            if (AccessEngine::can($user, $permission, $probe)) {
                return;
            }
        } elseif (! in_array($role, ['viewer', OrganizationPermission::NONE], true)) {
            return;
        }

        throw new MeetingException('not_allowed', $permission === 'meetings.create'
            ? 'Your access level does not allow booking meetings for this organization.'
            : 'Your access level does not allow changing or cancelling this organization\'s meetings.');
    }

    /** May the person know this meeting exists (a participant, the person who booked it, or someone who may see its record)? */
    public static function canView(User $user, Collection $rows): bool
    {
        if (self::isParticipant($user, $rows)) {
            return true;
        }
        $first = $rows->first();
        if (! $first) {
            return false;
        }
        $attributes = $first->getAttributes();
        $type = $attributes['linkable_type'] ?? null;
        $id = isset($attributes['linkable_id']) ? (int) $attributes['linkable_id'] : null;
        if (! $type || ! $id || ! MeetingsModule::onFor(isset($attributes['organization_id']) ? (int) $attributes['organization_id'] : null)) {
            return false;
        }

        return Linkables::canView($user, $type, $id);
    }

    public static function isParticipant(User $user, Collection $rows): bool
    {
        $id = (int) $user->id;
        foreach ($rows as $row) {
            if ((int) $row->host_id === $id || (int) $row->client_id === $id || (int) ($row->getAttributes()['booked_by'] ?? 0) === $id) {
                return true;
            }
        }

        return false;
    }

    public static function isHost(User $user, Collection $rows): bool
    {
        $first = $rows->first();

        return $first && (int) $first->host_id === (int) $user->id;
    }

    /** The person's own row in the group (as an invitee), or null */
    public static function rowOf(User $user, Collection $rows): ?Meeting
    {
        return $rows->first(fn (Meeting $row) => (int) $row->client_id === (int) $user->id);
    }
}
