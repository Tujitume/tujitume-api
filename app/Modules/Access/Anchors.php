<?php

namespace App\Modules\Access;

use App\Models\Auth\User;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramApplication;
use App\Models\Programs\ProgramMilestone;
use App\Models\Programs\Rounds\ProgramRound;
use App\Models\Programs\Rounds\ReviewerApplicationAssignment;
use App\Models\Programs\Rounds\RoundReviewer;
use App\Modules\Cohorts\Models\Cohort;
use App\Modules\Cohorts\Models\CohortMember;
use App\Modules\Cohorts\Support\CohortDirectory;
use Illuminate\Database\Eloquent\Model;

/**
 * Where a record sits, so a scope can be checked on the record itself: its organization (tenant), its program, who
 * created it, and whether it was assigned to a person. An application belongs to a program; a milestone to an
 * application; a round to a program.
 */
final class Anchors
{
    public static function organizationOf(Model $record): ?int
    {
        if ($record instanceof Program) {
            return $record->organizationId();
        }
        $program = self::program($record);
        if ($program) {
            return $program->organizationId();
        }
        if (isset($record->organization_id)) {
            return (int) $record->organization_id;
        }

        return null;
    }

    public static function programIdOf(Model $record): ?int
    {
        $program = self::program($record);

        return $program?->id ? (int) $program->id : null;
    }

    public static function program(Model $record): ?Program
    {
        return match (true) {
            $record instanceof Program => $record,
            $record instanceof ProgramRound => $record->program,
            $record instanceof ProgramApplication => $record->program,
            $record instanceof ProgramMilestone => $record->application?->program,
            isset($record->program_id) && $record->program_id => Program::find($record->program_id),
            default => null,
        };
    }

    /** The person who created the record (a program's creator, an import's uploader...) */
    public static function creatorOf(Model $record): ?int
    {
        $creator = match (true) {
            $record instanceof Program => $record->user_id,
            $record instanceof CohortMember => $record->added_by, // user_id is the participant, not the staff member
            $record instanceof ProgramApplication => null, // the applicant made it; staff never "own" an application
            isset($record->created_by) => $record->created_by,
            isset($record->user_id) => $record->user_id,
            default => null,
        };

        return $creator ? (int) $creator : null;
    }

    /**
     * Was this work given to the person by name, and did they accept it? A Business Coach: an application assigned to
     * them in a round whose invitation they accepted (Q-14: accepted coaches only); a round or program where they
     * have such work.
     */
    public static function isAssigned(Model $record, User $user): bool
    {
        $uid = (int) $user->id;

        if ($record instanceof ProgramApplication) {
            $acceptedRounds = RoundReviewer::where('user_id', $uid)->where('acceptance_status', 'accepted')->select('round_id');
            if ($record->assigned_reviewer_id && (int) $record->assigned_reviewer_id === $uid
                && RoundReviewer::where('user_id', $uid)->where('acceptance_status', 'accepted')
                    ->whereIn('round_id', ProgramRound::where('program_id', $record->program_id)->select('id'))->exists()) {
                return true;
            }

            return ReviewerApplicationAssignment::where('application_id', $record->id)->where('reviewer_id', $uid)
                ->where('status', '!=', 'unassigned')->whereIn('round_id', $acceptedRounds)->exists();
        }

        if ($record instanceof ProgramRound) {
            return RoundReviewer::where('round_id', $record->id)->where('user_id', $uid)->where('acceptance_status', 'accepted')->exists();
        }

        if ($record instanceof Program) {
            return RoundReviewer::where('user_id', $uid)->where('acceptance_status', 'accepted')
                ->whereIn('round_id', ProgramRound::where('program_id', $record->id)->select('id'))->exists();
        }

        if ($record instanceof ProgramMilestone) {
            return $record->application ? self::isAssigned($record->application, $user) : false;
        }

        return false;
    }

    /** The cohort a record sits in: a cohort itself, or a record with a cohort_id (a member row, a session...) */
    public static function cohortIdOf(Model $record): ?int
    {
        if ($record instanceof Cohort) {
            return $record->id ? (int) $record->id : null;
        }
        $id = $record->getAttribute('cohort_id');

        return $id ? (int) $id : null;
    }

    /**
     * Every cohort a record belongs to, for a cohort scope (Phase 3): its own cohort (cohortIdOf), or for an
     * application (and its milestones, and records with an application_id) the cohorts it is a current member of.
     *
     * @return list<int>
     */
    public static function cohortIdsOf(Model $record): array
    {
        $own = self::cohortIdOf($record);
        if ($own) {
            return [$own];
        }
        $applicationId = match (true) {
            $record instanceof ProgramApplication => $record->id,
            $record instanceof ProgramMilestone => $record->app_id,
            default => $record->getAttribute('application_id'),
        };

        return $applicationId ? CohortDirectory::cohortIdsOfApplication((int) $applicationId) : [];
    }
}
