<?php

namespace App\Modules\Library\Jobs;

use App\Modules\Access\Modules;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Support\Audiences;
use App\Modules\Library\Support\LibraryNotifier;
use App\Service\Misc\ErrorLogService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the people an item reaches that it is in their library (in-app; required reading also by email). Runs when
 * an item goes live, and for the people of a newly added audience while it is live. Who is reached is worked out
 * when the job runs, so nobody who lost access in the meantime is told.
 */
class NotifyLibraryAudience implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @param list<int>|null $onlyUserIds only these people (a newly added audience); null: everyone reached */
    public function __construct(public int $itemId, public ?array $onlyUserIds = null, public ?int $fromUserId = null)
    {
    }

    public function handle(): void
    {
        $item = LibraryItem::find($this->itemId);
        if (! $item || ! $item->isLive() || ! Modules::on('library', (int) $item->organization_id)) {
            return;
        }
        try {
            $reach = Audiences::reach($item);
            $ids = $this->onlyUserIds === null ? $reach : array_values(array_intersect($reach, $this->onlyUserIds));
            if ($this->fromUserId) {
                $ids = array_values(array_diff($ids, [$this->fromUserId])); // nobody is told about their own share
            }
            LibraryNotifier::shared($item, $ids, $this->fromUserId);
        } catch (\Throwable $e) {
            ErrorLogService::report($e, ['library_notify' => $this->itemId]);
        }
    }
}
