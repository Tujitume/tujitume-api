<?php

namespace App\Modules\Groups\Services;

use App\Modules\Access\AccessAudit;
use App\Modules\Cohorts\Support\CohortDirectory;
use App\Modules\Groups\Models\MessageGroup;
use App\Modules\Groups\Models\MessageGroupAttachment;
use App\Modules\Groups\Models\MessageGroupMember;
use App\Modules\Groups\Models\MessageGroupMessage;
use App\Modules\Groups\Models\MessageGroupSettings;
use App\Modules\Groups\Support\Attachments;
use Illuminate\Support\Carbon;

/**
 * The retention policy (Q-06), run daily by groups:purge. Idempotent: running it twice deletes nothing more.
 *   1. A message (with its files) is deleted retention_months (6 to 60, default 24) after the later of its posting
 *      and the end of its program. A program's end is the last end date of its cohorts (a cohort channel: its
 *      cohort's); without one, the posting date counts.
 *   2. A removed message's hidden body is wiped removed_body_days (30) after removal.
 *   3. A deleted group (with its messages, files and members) is purged deleted_group_days (30) after deletion.
 *   4. Files uploaded but never sent are deleted after a day.
 * Each organization gets one group_purged audit entry per group with counts, never contents.
 */
class RetentionPurge
{
    /** @return array{messages:int, attachments:int, bodies_wiped:int, groups:int} */
    public function run(?Carbon $now = null): array
    {
        $now ??= now();
        $totals = ['messages' => 0, 'attachments' => 0, 'bodies_wiped' => 0, 'groups' => 0];

        // 1. Retention
        MessageGroup::query()->orderBy('id')->chunkById(200, function ($groups) use ($now, &$totals) {
            foreach ($groups as $group) {
                $months = MessageGroupSettings::for((int) $group->organization_id)->retention_months;
                $months = max((int) config('groups_module.retention.min', 6), min((int) config('groups_module.retention.max', 60), (int) $months));
                $cutoff = $now->copy()->subMonths($months);
                $end = $this->programEnd($group);
                if ($end && $end->greaterThan($cutoff)) {
                    continue; // the program ended less than the retention period ago (or has not ended): keep everything
                }
                $ids = MessageGroupMessage::where('group_id', $group->id)->where('created_at', '<', $cutoff)->pluck('id')->all();
                if ($ids === []) {
                    continue;
                }
                [$messages, $files] = $this->deleteMessages($group, $ids);
                $totals['messages'] += $messages;
                $totals['attachments'] += $files;
                $this->audit($group, ['messages' => $messages, 'attachments' => $files, 'reason' => 'retention', 'retention_months' => $months]);
            }
        });

        // 2. Removed messages lose their hidden body
        $wipeBefore = $now->copy()->subDays((int) config('groups_module.removed_body_days', 30));
        $totals['bodies_wiped'] = MessageGroupMessage::whereNotNull('removed_at')->where('removed_at', '<', $wipeBefore)->whereNull('body_wiped_at')
            ->update(['body' => null, 'body_wiped_at' => $now]);
        MessageGroupAttachment::whereIn('message_id', MessageGroupMessage::whereNotNull('body_wiped_at')->select('id'))->get()
            ->each(function ($a) use (&$totals) {
                Attachments::destroy($a);
                $totals['attachments']++;
            });

        // 3. Deleted groups
        $deletedBefore = $now->copy()->subDays((int) config('groups_module.deleted_group_days', 30));
        MessageGroup::onlyTrashed()->where('deleted_at', '<', $deletedBefore)->get()->each(function (MessageGroup $group) use (&$totals) {
            $ids = MessageGroupMessage::where('group_id', $group->id)->pluck('id')->all();
            [$messages, $files] = $this->deleteMessages($group, $ids);
            foreach (MessageGroupAttachment::where('group_id', $group->id)->get() as $a) {
                Attachments::destroy($a);
                $files++;
            }
            MessageGroupMember::where('group_id', $group->id)->delete();
            $this->audit($group, ['messages' => $messages, 'attachments' => $files, 'reason' => 'group_deleted']);
            $group->forceDelete();
            $totals['messages'] += $messages;
            $totals['attachments'] += $files;
            $totals['groups']++;
        });

        // 4. Files never sent
        MessageGroupAttachment::whereNull('message_id')->where('created_at', '<', $now->copy()->subDay())->get()->each(function ($a) use (&$totals) {
            Attachments::destroy($a);
            $totals['attachments']++;
        });

        return $totals;
    }

    /** The end of the group's program: the last end date of the cohort (cohort channel) or of the program's cohorts */
    public function programEnd(MessageGroup $group): ?Carbon
    {
        $organizationId = (int) $group->organization_id;
        $cohortIds = $group->cohort_id ? [(int) $group->cohort_id] : ($group->program_id ? CohortDirectory::cohortIdsOfProgram((int) $group->program_id) : []);
        $end = null;
        foreach ($cohortIds as $id) {
            $cohort = CohortDirectory::find($organizationId, $id);
            if (! $cohort) {
                continue;
            }
            if (! $cohort->ends_on) {
                return Carbon::now()->addCentury(); // a cohort without an end: the program has not ended
            }
            $date = Carbon::parse($cohort->ends_on)->endOfDay();
            $end = $end && $end->greaterThan($date) ? $end : $date;
        }

        return $end;
    }

    /** @return array{0:int, 1:int} messages and files deleted */
    private function deleteMessages(MessageGroup $group, array $ids): array
    {
        $files = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (MessageGroupAttachment::whereIn('message_id', $chunk)->get() as $a) {
                Attachments::destroy($a);
                $files++;
            }
        }
        $messages = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            // A reply kept by its own (later) date stays, as a message of its own
            MessageGroupMessage::whereIn('parent_id', $chunk)->whereNotIn('id', $chunk)->update(['parent_id' => null]);
            $messages += MessageGroupMessage::whereIn('id', $chunk)->delete();
        }
        // Read pointers may name a deleted message: harmless (they only compare ids)
        return [$messages, $files];
    }

    private function audit(MessageGroup $group, array $counts): void
    {
        $changes = [];
        foreach ($counts as $key => $value) {
            $changes[$key] = ['old' => null, 'new' => $value];
        }
        AccessAudit::log((int) $group->organization_id, null, 'group_purged', 'message_group', (int) $group->id, $group->name, $changes);
    }
}
