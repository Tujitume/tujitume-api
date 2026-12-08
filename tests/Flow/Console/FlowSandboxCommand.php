<?php

namespace Tests\Flow\Console;

use Illuminate\Console\Command;
use Tests\Flow\Support\LiprStub;
use Tests\Flow\Support\Sandbox;

class FlowSandboxCommand extends Command
{
    protected $signature = 'flow:sandbox {--stub : start the LIPR stub and keep it running (for manual QA)}';

    protected $description = 'Show what the sandbox replaces (mail, AI, LIPR, storage…) and check that nothing real is reachable';

    public function handle(): int
    {
        $rows = [
            ['Environment', app()->environment(), 'never production (refuses to start)'],
            ['Database', Sandbox::databaseName(), 'only allow-listed sandbox databases'],
            ['Mail', config('mail.default').' → '.config('mail.mailers.'.config('mail.default').'.transport'), 'recorded in storage/flow/mail.jsonl; only @flow.test, @hff.test, @othercorp.test'],
            ['LIPR', (string) config('services.lipr.base_path'), 'local stub; callbacks by flow:sim-lipr'],
            ['AI providers', 'FakeLlm', 'fixture answers (A.7), no network'],
            ['File storage (s3)', config('filesystems.disks.s3.driver').' '.config('filesystems.disks.s3.root'), 'signed links through /api/__flow/files'],
            ['Broadcasting', (string) config('broadcasting.default'), 'no Pusher'],
            ['Queue', (string) config('queue.default'), ''],
            ['Captcha', (string) config('commercial.intake.captcha.provider'), ''],
            ['Image moderation', config('services.sightengine.enabled') ? 'ON' : 'off', ''],
            ['Other outgoing HTTP', (string) (Sandbox::$strayPolicy ?? config('flow_test.stray_http')), 'refused and logged in storage/flow/stray-http.jsonl'],
        ];
        $this->table(['Service', 'Sandbox uses', 'Notes'], $rows);

        if ($this->option('stub')) {
            LiprStub::ensureRunning();
            $this->info('LIPR stub running at '.LiprStub::url().'. Keep this window open; in another one: php artisan flow:sim-lipr --watch');
            while (LiprStub::healthy()) {
                sleep(5);
            }
        }

        return self::SUCCESS;
    }
}
