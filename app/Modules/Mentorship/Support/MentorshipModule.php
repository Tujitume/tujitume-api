<?php

namespace App\Modules\Mentorship\Support;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\ProgramMilestone;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\AccessRefused;
use App\Modules\Access\Features;
use App\Modules\Access\Modules;
use App\Modules\Access\SystemRoles;

/**
 * The mentorship switch and the small shared rules (program expansion, Phase 10C; module key "mentorship").
 * Mentorship milestones exist only while the module is on for the program's organization; sessions are booked through
 * the shared Meetings (10B), so booking also needs the "meetings" module on.
 */
final class MentorshipModule
{
    public const KEY = 'mentorship';

    /** meetings.linkable_type of a mentorship session */
    public const LINKABLE = 'mentorship_milestone';

    public const MINUTES = [30, 60, 90, 120];

    public const FORMATS = ['one_to_one', 'group'];

    public const PLACES = ['online', 'in_person'];

    public const AWARD_OPTIONS = ['all', 'choice'];

    public const KINDS = ['funding', 'mentorship'];

    /** Completion question types (the same names the funding steps use) */
    public const QUESTION_TYPES = ['short_answer', 'long_answer'];

    public const MAX_SESSIONS = 50;

    public const MAX_QUESTIONS = 20;

    /** program id => organization id, per request */
    private static array $organizations = [];

    public static function organizationOfProgram(?Program $program): ?int
    {
        if (! $program) {
            return null;
        }
        $id = (int) $program->id;
        if (! array_key_exists($id, self::$organizations)) {
            self::$organizations[$id] = $program->organizationId();
        }

        return self::$organizations[$id];
    }

    public static function organizationOf(ProgramMilestone|ProgramApplication $record): ?int
    {
        $application = $record instanceof ProgramMilestone ? $record->application : $record;

        return self::organizationOfProgram($application?->program);
    }

    public static function onFor(?int $organizationId): bool
    {
        return $organizationId !== null && Modules::on(self::KEY, $organizationId);
    }

    public static function on(ProgramMilestone|ProgramApplication $record): bool
    {
        return self::onFor(self::organizationOf($record));
    }

    /** Sessions can be booked: the meetings module is on for the organization and its service is installed */
    public static function bookingOn(?int $organizationId): bool
    {
        return $organizationId !== null
            && class_exists(\App\Modules\Meetings\Services\MeetingService::class)
            && app()->bound(\App\Modules\Meetings\Services\MeetingService::class)
            && Modules::on('meetings', $organizationId);
    }

    /** The mentorship milestone of the person's organization, or 404 (another organization, not mentorship, module off) */
    public static function staffMilestone(User $user, $milestoneId): ProgramMilestone
    {
        $milestone = is_numeric($milestoneId) ? ProgramMilestone::with('application.program')->find((int) $milestoneId) : null;
        $organizationId = $milestone ? self::organizationOf($milestone) : null;
        if (! $milestone || ! $milestone->isMentorship() || ! $organizationId || Features::organizationOf($user) !== $organizationId
            || ! self::onFor($organizationId)) {
            throw new AccessRefused('Mentorship milestone not found.', 'not_found', 404);
        }

        return $milestone;
    }

    /** The application of the person's organization, or 404 */
    public static function staffApplication(User $user, $applicationId): ProgramApplication
    {
        $application = is_numeric($applicationId) ? ProgramApplication::with('program')->find((int) $applicationId) : null;
        $organizationId = $application ? self::organizationOf($application) : null;
        if (! $application || ! $organizationId || Features::organizationOf($user) !== $organizationId || ! self::onFor($organizationId)) {
            throw new AccessRefused('Application not found.', 'not_found', 404);
        }

        return $application;
    }

    /** Checks a permission on the record (the route gate checked it in general), or 403 */
    public static function need(User $user, string $permission, ProgramMilestone|ProgramApplication $record): void
    {
        if (! AccessEngine::can($user, $permission, $record)) {
            throw new AccessRefused('You do not have permission to do this.', 'forbidden', 403, ['permission' => $permission]);
        }
    }

    /**
     * The program's owner (Phase 10C "changes after activation"): the program's creator, the organization's owner or a
     * Super Admin of it.
     */
    public static function isProgramOwner(User $user, Program $program): bool
    {
        if ((int) $program->user_id === (int) $user->id) {
            return true;
        }
        if (! AccessEngine::sameOrganization($user, $program)) {
            return false;
        }
        $held = AccessEngine::entitlements($user);

        return ($held['__owner'] ?? false) || isset($held['__roles'][SystemRoles::SUPER_ADMIN]);
    }

    public static function personName(?User $user): ?string
    {
        if (! $user) {
            return null;
        }
        $name = trim(implode(' ', array_filter([$user->first_name ?? null, $user->last_name ?? null], fn ($v) => $v && $v !== 'null')));

        return $name !== '' ? $name : ((string) ($user->display_name ?? '') ?: (string) $user->email);
    }

    public static function forget(): void
    {
        self::$organizations = [];
    }
}
