<?php

namespace App\Modules\Meetings\Console;

use App\Models\Auth\User;
use App\Models\Communication\Meeting;
use App\Modules\Meetings\Services\MeetingNotifier;
use App\Modules\Meetings\Support\MeetingsModule;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sends each meeting's two reminders, once each: a day before (within two hours of that moment) and an hour before
 * (within 30 minutes of it), to the host and every invited person who has not declined. A row is claimed before
 * sending (reminders_sent flag set with a guarded update), so a second run, or a run on another server, skips it.
 * A changed meeting (its reminders reset) reminds again. Nothing runs while the meetings switch is off.
 */
class SendMeetingReminders extends Command
{
    protected $signature = 'meetings:send-reminders';

    protected $description = 'Send the 24-hour and 1-hour meeting reminders that are due (idempotent).';

    public function handle(MeetingNotifier $notifier): int
    {
        if (! MeetingsModule::active()) {
            return self::SUCCESS;
        }
        $now = now()->utc();
        $sent = 0;

        $rows = Meeting::query()
            ->whereNotIn('status', ['cancelled', 'declined'])
            ->where('starts_at', '>', $now->toDateTimeString())
            ->where('starts_at', '<=', $now->copy()->addHours(24)->toDateTimeString())
            ->orderBy('starts_at')
            ->get();

        foreach ($rows->groupBy(fn (Meeting $row) => $row->group_key ?: 'row:'.$row->id) as $group) {
            $start = MeetingsModule::startsAt($group->first());
            if (! $start) {
                continue;
            }
            foreach ([['day', MeetingsModule::REMINDER_DAY, 1440, 120], ['hour', MeetingsModule::REMINDER_HOUR, 60, 30]] as [$which, $flag, $before, $grace]) {
                $due = $start->copy()->subMinutes($before);
                if ($now->lessThan($due) || $now->diffInMinutes($due) > $grace) {
                    continue;
                }
                if ($which === 'day' && $start->diffInMinutes($now) <= 60) {
                    continue;
                }
                $claimed = $this->claim($group->pluck('id')->all(), $flag);
                if (! $claimed) {
                    continue;
                }
                $mine = $group->whereIn('id', $claimed);
                $host = User::find($group->first()->host_id);
                if ($host) {
                    $notifier->reminder($mine->first(), $host, $which);
                    $sent++;
                }
                foreach ($mine as $row) {
                    $client = User::find($row->client_id);
                    if ($client) {
                        $notifier->reminder($row, $client, $which);
                        $sent++;
                    }
                }
            }
        }

        $this->info("Meeting reminders sent: {$sent}");

        return self::SUCCESS;
    }

    /** @return list<int> the rows this run claimed for the flag (rows already flagged are skipped) */
    private function claim(array $ids, int $flag): array
    {
        $open = Meeting::whereIn('id', $ids)->whereRaw('(reminders_sent & ?) = 0', [$flag])->pluck('id')->all();
        $claimed = [];
        foreach ($open as $id) {
            $updated = DB::table('meetings')->where('id', $id)->whereRaw('(reminders_sent & ?) = 0', [$flag])
                ->update(['reminders_sent' => DB::raw('reminders_sent | '.(int) $flag)]);
            if ($updated) {
                $claimed[] = (int) $id;
            }
        }

        return $claimed;
    }
}
