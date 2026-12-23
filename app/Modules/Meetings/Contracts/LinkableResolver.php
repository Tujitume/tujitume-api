<?php

namespace App\Modules\Meetings\Contracts;

use App\Models\Auth\User;

/**
 * What a module tells Meetings about one kind of record a meeting can be linked to (a mentorship milestone, a site
 * visit, a deal room). Registered with Linkables::register($type, $resolver) from the module's service provider.
 * Who may BOOK against the record is the owning module's rule (it calls MeetingService::book itself).
 */
interface LinkableResolver
{
    /**
     * Where the record sits, or null when it does not exist:
     * ['organization_id' => ?int, 'program_id' => ?int, 'application_id' => ?int]
     */
    public function anchors(int $id): ?array;

    /** May this person see the record's meetings (besides the meeting's own participants, who always can)? */
    public function canView(User $user, int $id): bool;

    /** A short summary for the meeting page and chat card: ['title' => string, 'subtitle' => ?string], or null */
    public function summary(int $id): ?array;

    /** The app route that opens the record for this viewer: ['name' => <a route name from the app's r.js>, 'params' => [...]], or null */
    public function route(int $id, ?User $viewer = null): ?array;
}
