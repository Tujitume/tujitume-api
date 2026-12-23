<?php

namespace App\Modules\Access\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * "Your access changed" to the person's open browser, on their private notifications channel (routes/channels.php):
 * sign_out true when their access ended (the browser signs out), else it reloads their permissions.
 */
class AccessChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $userId, public int $version, public bool $signOut)
    {
    }

    public function broadcastAs(): string
    {
        return 'AccessChanged';
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('notifications.'.$this->userId);
    }

    public function broadcastWith(): array
    {
        return ['version' => $this->version, 'sign_out' => $this->signOut];
    }
}
