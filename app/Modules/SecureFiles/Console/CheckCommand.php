<?php

namespace App\Modules\SecureFiles\Console;

use App\Modules\SecureFiles\Scanners\ClamdScanner;
use App\Modules\SecureFiles\Scanners\FakeScanner;
use App\Modules\SecureFiles\SecureFiles;
use Illuminate\Console\Command;

/** Server setup check (docs/program-expansion/SECURE_FILES.md): is the scanner reachable, and does it catch EICAR? */
class CheckCommand extends Command
{
    protected $signature = 'secure-files:check';

    protected $description = 'Check the virus scanner for secure files: reachable, and catches the EICAR test string';

    public function handle(): int
    {
        $scanner = SecureFiles::scanner();
        $this->line('Scanner: '.$scanner->name());
        if (! $scanner->ready()) {
            $this->warn('Uploads are OFF: set FILE_SCANNER=clamd once ClamAV is installed.');

            return self::FAILURE;
        }
        if ($scanner instanceof ClamdScanner) {
            $this->line('Address: '.$scanner->uri());
            if (! $scanner->ping()) {
                $this->error('clamd did not answer PING.');

                return self::FAILURE;
            }
            $this->info('clamd answered PING.');
        }

        $probe = fopen('php://temp', 'r+');
        fwrite($probe, FakeScanner::eicar());
        rewind($probe);
        $result = $scanner->scan($probe, strlen(FakeScanner::eicar()));
        fclose($probe);
        if (! $result->isInfected()) {
            $this->error('The EICAR test string was not caught ('.$result->verdict.': '.$result->detail.').');

            return self::FAILURE;
        }
        $this->info('The EICAR test string was caught ('.$result->detail.'). Uploads are ON.');

        return self::SUCCESS;
    }
}
