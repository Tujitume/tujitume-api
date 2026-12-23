<?php

namespace App\Service\Pending\Scenarios\Library;

use App\Modules\Access\Modules;
use App\Modules\Library\Models\LibraryItem;
use App\Modules\Library\Services\ReaderService;
use App\Modules\Library\Support\LibraryNotifier;
use App\Service\Pending\Scenario;
use Illuminate\Support\Facades\Schema;

/**
 * Program Library (Phase 6, A7): required reading shared with the person that they have not opened yet, or that
 * asks for an acknowledgement they have not given. Only while the library module is on.
 */
class RequiredReading extends Scenario
{
    public function key(): string
    {
        return 'library.required_reading';
    }

    public function userTypes(): ?array
    {
        return [1, 3, 4, 6];
    }

    public function collect(): array
    {
        if (! Modules::platformOn('library') || ! Schema::hasTable('library_items')) {
            return [];
        }
        $route = LibraryNotifier::routeFor($this->user);
        if (! $route) {
            return [];
        }
        $items = app(ReaderService::class)->outstanding($this->user);
        if ($items->isEmpty()) {
            return [];
        }

        return [[
            'group' => 'programs',
            'count' => $items->count(),
            'items' => $items->take(self::MAX_ITEMS)->map(fn (LibraryItem $item) => $this->item(
                'library.required_reading',
                $item->title,
                $item->requires_acknowledgement ? 'Read it and confirm you have read it.' : 'Required reading in your library.',
                $route.'?item='.$item->id,
                $item->id,
                $this->date($item->expires_at),
                null,
                $item->published_at ?? $item->publish_at,
            ))->values()->all(),
        ]];
    }
}
