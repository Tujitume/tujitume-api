<?php

namespace App\Modules\Groups\Listeners;

use App\Modules\Access\Events\AccessChanged;
use App\Modules\Cohorts\Events\CohortMembershipChanged;
use App\Modules\Groups\Models\MessageGroupAttachment;
use App\Modules\Groups\Services\ChannelSync;
use App\Modules\Groups\Support\Attachments;
use App\Modules\SecureFiles\Events\FileScanned;
use App\Service\Misc\ErrorLogService;

/**
 * Access removal is automatic: leaving a cohort leaves its channel (and the program's, when in none of its cohorts);
 * a staff member whose team membership ended leaves their staff groups. A finished virus scan shows or blocks a file.
 * A listener never fails the change that fired it.
 */
class GroupListeners
{
    public function cohortMembershipChanged(CohortMembershipChanged $event): void
    {
        if (! $event->userId) {
            return; // a guest application has no account to message
        }
        try {
            $sync = app(ChannelSync::class);
            if ($event->change === CohortMembershipChanged::JOINED) {
                $sync->joined($event->organizationId, $event->programId, $event->cohortId, $event->userId);
            } else {
                $sync->left($event->organizationId, $event->programId, $event->cohortId, $event->userId);
            }
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['groups_cohort_change' => $event->cohortId]);
        }
    }

    public function accessChanged(AccessChanged $event): void
    {
        try {
            app(ChannelSync::class)->staffAccessChanged($event->userId);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['groups_access_change' => $event->userId]);
        }
    }

    public function fileScanned(FileScanned $event): void
    {
        if ($event->file->module !== 'groups') {
            return;
        }
        try {
            foreach (MessageGroupAttachment::where('stored_file_id', $event->file->id)->get() as $attachment) {
                Attachments::applyScan($attachment, (string) $event->file->status);
            }
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['groups_file_scanned' => $event->file->id]);
        }
    }
}
