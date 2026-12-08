<?php

namespace Tests\Flow\Console;

use Illuminate\Console\Command;
use Tests\Flow\Support\MailRecorder;

class FlowMailCommand extends Command
{
    protected $signature = 'flow:mail {--to= : only mail to this address} {--last=25 : how many} {--links : show the links in each mail}';

    protected $description = 'List the emails the sandbox "sent" (nothing leaves the machine)';

    public function handle(): int
    {
        $mail = MailRecorder::all();
        if ($to = $this->option('to')) {
            $mail = array_filter($mail, fn ($m) => in_array(strtolower($to), $m['to'] ?? [], true) || ($m['to'] ?? null) === strtolower($to));
        }
        $mail = array_slice(array_values($mail), -1 * (int) $this->option('last'));
        foreach ($mail as $m) {
            $to = is_array($m['to']) ? implode(', ', $m['to']) : $m['to'];
            $this->line(($m['blocked'] ?? false ? '<fg=red>BLOCKED</> ' : '').'<info>'.($m['at'] ?? '').'</info> → '.$to.' · '.($m['subject'] ?? ''));
            if ($this->option('links')) {
                foreach ($m['links'] ?? [] as $link) {
                    $this->line('     '.$link);
                }
            }
        }
        if (! $mail) {
            $this->line('No mail yet.');
        }

        return self::SUCCESS;
    }
}
