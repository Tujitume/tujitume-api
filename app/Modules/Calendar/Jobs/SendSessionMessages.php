<?php

namespace App\Modules\Calendar\Jobs;

use App\Modules\Calendar\Models\CalendarSession;
use App\Modules\Calendar\Services\SessionNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** In-app notices and emails (with the .ics) for one change of one session. Recipients are plain arrays. */
class SendSessionMessages implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 300;

    public function __construct(public int $sessionId, public string $kind, public array $recipients, public array $extra = [])
    {
    }

    public function handle(SessionNotifier $notifier): void
    {
        $session = CalendarSession::withTrashed()->find($this->sessionId);
        if ($session) {
            $notifier->deliver($session, $this->kind, $this->recipients, $this->extra);
        }
    }
}
