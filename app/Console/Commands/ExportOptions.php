<?php

namespace App\Console\Commands;

use App\Support\Options;
use Illuminate\Console\Command;

/**
 * Writes the shared option lists exactly as GET /api/v1/options serves them. The web app keeps this file as its safety
 * net (src/data/optionsFallback.json): used when the request fails and for any list an older server does not send yet.
 * Run it after changing config/options.php (the web app's `npm run options:snapshot` does this).
 *
 *   php artisan options:export ../tujitume-frontend/src/data/optionsFallback.json
 *   php artisan options:export            prints to the console
 */
class ExportOptions extends Command
{
    protected $signature = 'options:export {path? : File to write (prints when omitted)}';

    protected $description = 'Export the shared option lists (config/options.php) as JSON for the web app fallback';

    public function handle(): int
    {
        $json = json_encode(Options::forClients(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        $path = $this->argument('path');
        if (! $path) {
            $this->line($json);

            return self::SUCCESS;
        }
        if (@file_put_contents($path, $json) === false) {
            $this->error("Could not write {$path}");

            return self::FAILURE;
        }
        $this->info(count(Options::lists())." lists written to {$path}");

        return self::SUCCESS;
    }
}
