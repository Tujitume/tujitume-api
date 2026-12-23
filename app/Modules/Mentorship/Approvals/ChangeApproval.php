<?php

namespace App\Modules\Mentorship\Approvals;

use App\Models\Auth\User;
use App\Models\Programs\ProgramMilestone;
use App\Modules\Access\AccessEngine;
use App\Modules\Access\Features;
use App\Modules\Approvals\ActionFailed;
use App\Modules\Approvals\Contracts\ApprovalHandler;
use App\Modules\Approvals\Models\ApprovalRequest;
use App\Modules\Mentorship\Services\MentorshipService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Changing the coach or the number of sessions of an active mentorship milestone (mentorship.edit) through an approval
 * template (Phase 10C, guide section 13 decision 4). After the last approval the change runs as the person who asked
 * for it, with every rule checked again (the new coach is still a coach of the program, no fewer sessions than were
 * attended). Rejected or returned: nothing changes.
 */
final class ChangeApproval implements ApprovalHandler
{
    public const PERMISSION = 'mentorship.edit';

    public function approved(ApprovalRequest $request): void
    {
        $milestone = ProgramMilestone::find($request->subject_id);
        if (! $milestone || ! $milestone->isMentorship()) {
            throw new ActionFailed('The mentorship milestone no longer exists.');
        }
        $submitter = User::find($request->submitted_by);
        if (! $submitter) {
            throw new ActionFailed('The person who asked for this change no longer has an account.');
        }
        if (Features::onFor($submitter) && ! AccessEngine::can($submitter, self::PERMISSION, $milestone)) {
            throw new ActionFailed('The person who asked for this change may no longer edit mentorship.');
        }
        $payload = (array) $request->payload;
        $service = app(MentorshipService::class);
        try {
            $changes = $service->validateChange($milestone, array_filter([
                'coach_user_id' => $payload['coach_user_id'] ?? null,
                'sessions_required' => $payload['sessions_required'] ?? null,
            ], fn ($v) => $v !== null));
        } catch (ValidationException $e) {
            throw new ActionFailed(collect($e->errors())->flatten()->first() ?: 'The change is no longer possible.');
        } catch (\App\Modules\Access\AccessRefused $e) {
            throw new ActionFailed($e->getMessage());
        }
        $service->applyChange($milestone, $submitter, $changes, isset($payload['reason']) ? (string) $payload['reason'] : null);
    }

    public function rejected(ApprovalRequest $request): void
    {
        // Nothing changed
    }

    public function returned(ApprovalRequest $request): void
    {
        // Nothing changed: the person who asked can change the request and send it again
    }

    public function label(Model $subject): string
    {
        /** @var ProgramMilestone $subject */
        return app(MentorshipService::class)->label($subject).': change of coach or sessions';
    }

    /** The coach, the number of sessions and where the milestone stands: a change voids the approval */
    public function snapshot(Model $subject): array
    {
        /** @var ProgramMilestone $subject */
        return [
            'milestone_id' => (int) $subject->id,
            'coach_user_id' => $subject->coach_user_id ? (int) $subject->coach_user_id : null,
            'sessions_required' => (int) $subject->sessions_required,
            'status' => (string) $subject->status,
        ];
    }
}
