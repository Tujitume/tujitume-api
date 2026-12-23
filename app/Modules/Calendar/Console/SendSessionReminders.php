<?php

namespace App\Modules\Calendar\Console;

use App\Modules\Access\Modules;
use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Models\SessionReminder;
use App\Modules\Calendar\Services\SessionNotifier;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

/**
 * Sends each scheduled session's reminders (its own offsets, else the defaults: a day and an hour before). A reminder
 * goes once: a row per (session, offset, sequence) is written before sending, so a second run, or a run on another
 * server, finds it and skips. A rescheduled session (new sequence) reminds again. Reminders whose moment passed more
 * than 30 minutes ago are not sent late.
 */
class SendSessionReminders extends Command
{
    protected $signature = 'calendar:send-reminders';

    protected $description = 'Send the calendar module\'s session reminders that are due (idempotent).';

    public function handle(SessionNotifier $notifier): int
    {
        if (! Modules::platformOn('calendar')) {
            return self::SUCCESS;
        }
        $now = now()->utc();
        $defaults = array_map('intval', (array) config('calendar_module.default_reminders', [1440, 60]));
        $horizon = max(array_merge([1440], $defaults, [20160]));
        $sent = 0;

        CalendarSession::where('status', 'scheduled')->whereNotNull('published_at')
            ->where('starts_at', '>', $now)->where('starts_at', '<=', $now->copy()->addMinutes($horizon))
            ->orderBy('starts_at')->each(function (CalendarSession $session) use ($now, $defaults, $notifier, &$sent) {
                if (! Modules::on('calendar', (int) $session->organization_id)) {
                    return;
                }
                $offsets = $session->reminders === null ? $defaults : array_map('intval', (array) $session->reminders);
                foreach ($offsets as $offset) {
                    $due = $session->starts_at->copy()->utc()->subMinutes($offset);
                    if ($now->lessThan($due) || $now->diffInMinutes($due) > 30) {
                        continue;
                    }
                    try {
                        $log = SessionReminder::create(['session_id' => $session->id, 'offset_minutes' => $offset, 'sequence' => (int) $session->sequence]);
                    } catch (QueryException) {
                        continue; // already sent (unique session, offset, sequence)
                    }
                    $recipients = $notifier->recipients($session);
                    $notifier->deliver($session, 'reminder', $recipients);
                    $log->fill(['recipients' => count($recipients), 'sent_at' => now()])->save();
                    $sent++;
                }
            });

        $this->info("Reminders sent: {$sent}");

        return self::SUCCESS;
    }
}
