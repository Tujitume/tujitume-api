<?php

namespace App\Modules\Library\Console;

use App\Modules\Library\Services\LibraryService;
use App\Modules\Library\Support\Audiences;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Every five minutes (app/Console/Kernel.php): publishes scheduled items whose date came, expires items whose date
 * passed, and deletes views and downloads older than the retention (24 months, Q-06). Safe to run twice at once: each
 * item moves with one conditional update.
 */
class LibraryTickCommand extends Command
{
    protected $signature = 'library:tick';

    protected $description = 'Program Library: publish scheduled items, expire items, prune old analytics';

    public function handle(LibraryService $library): int
    {
        if (! Schema::hasTable('library_items')) {
            return self::SUCCESS; // the migration has not run yet
        }
        Audiences::forget();
        $done = $library->tick();
        $this->info("Published {$done['published']}, expired {$done['expired']}, pruned {$done['pruned']} analytics rows.");

        return self::SUCCESS;
    }
}
