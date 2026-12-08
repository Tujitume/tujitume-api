<?php

namespace Tests\Flow\Console;

use Illuminate\Console\Command;
use Tests\Flow\Support\FixtureFiles;

class FlowFilesCommand extends Command
{
    protected $signature = 'flow:files';

    protected $description = 'Generate the flow document fixtures (tests/Fixtures/ProgramFlow/files)';

    public function handle(): int
    {
        $made = FixtureFiles::generate(base_path('tests/Fixtures/ProgramFlow/files'));
        $this->info(count($made).' files in tests/Fixtures/ProgramFlow/files');

        return self::SUCCESS;
    }
}
