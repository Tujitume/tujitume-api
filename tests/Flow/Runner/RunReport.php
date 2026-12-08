<?php

namespace Tests\Flow\Runner;

use Tests\Flow\Support\Sandbox;

/** Collects step results and writes storage/flow-reports/<run>.md and .json. */
final class RunReport
{
    /** @var StepResult[] */
    public array $results = [];

    public array $stageTimes = [];

    public float $started;

    public float $seconds = 0;

    public ?string $mdPath = null;

    public ?string $jsonPath = null;

    public function __construct(public string $runId, public array $options = [])
    {
        $this->started = microtime(true);
    }

    public function add(StepResult $r): void
    {
        $this->results[] = $r;
    }

    public function stageTime(string $stage, float $seconds): void
    {
        $this->stageTimes[$stage] = round(($this->stageTimes[$stage] ?? 0) + $seconds, 2);
    }

    public function counts(): array
    {
        $c = ['PASS' => 0, 'FAIL' => 0, 'KNOWN' => 0, 'BLOCKED' => 0, 'NOT-APPLICABLE' => 0];
        foreach ($this->results as $r) {
            $key = $r->result === 'FAIL' && $r->finding ? 'KNOWN' : $r->result;
            $c[$key] = ($c[$key] ?? 0) + 1;
        }

        return $c;
    }

    /** A failure without a logged finding (or a blocked step): the run is red. */
    public function hasUnexpectedFailure(): bool
    {
        foreach ($this->results as $r) {
            if (($r->result === 'FAIL' && ! $r->finding) || $r->result === 'BLOCKED') {
                return true;
            }
        }

        return false;
    }

    /** @return StepResult[] */
    public function unexpected(): array
    {
        return array_values(array_filter($this->results, fn ($r) => ($r->result === 'FAIL' && ! $r->finding) || $r->result === 'BLOCKED'));
    }

    public function finish(): self
    {
        $this->seconds = round(microtime(true) - $this->started, 1);

        return $this;
    }

    public function write(?string $dir = null): void
    {
        $dir ??= (string) config('flow_test.paths.reports', storage_path('flow-reports'));
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $base = $dir.'/'.$this->runId.(isset($this->options['variant']) ? '-'.$this->options['variant'] : '');
        $this->jsonPath = $base.'.json';
        $this->mdPath = $base.'.md';
        file_put_contents($this->jsonPath, json_encode([
            'run' => $this->runId, 'options' => $this->options, 'seconds' => $this->seconds, 'counts' => $this->counts(),
            'stage_seconds' => $this->stageTimes, 'stray_http' => Sandbox::$strays,
            'steps' => array_map(fn ($r) => $r->toArray(), $this->results),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        file_put_contents($this->mdPath, $this->markdown());
    }

    public function markdown(): string
    {
        $c = $this->counts();
        $md = "# Flow run {$this->runId}\n\n";
        $md .= '- Options: `'.json_encode(array_diff_key($this->options, ['run_id' => 1])).'`'."\n";
        $md .= "- Duration: **{$this->seconds} s**\n";
        $md .= "- Result: **{$c['PASS']} PASS · {$c['FAIL']} FAIL · {$c['KNOWN']} KNOWN (logged findings) · {$c['BLOCKED']} BLOCKED · {$c['NOT-APPLICABLE']} N/A**\n\n";
        if ($this->stageTimes) {
            $md .= "## Time per stage\n\n| Stage | Seconds |\n|---|---|\n";
            foreach ($this->stageTimes as $s => $t) {
                $md .= "| {$s} | {$t} |\n";
            }
            $md .= "\n";
        }
        $md .= "## Steps\n\n| Step | Result | HTTP | ms | Actor | Title | Finding |\n|---|---|---|---|---|---|---|\n";
        foreach ($this->results as $r) {
            $res = $r->result === 'FAIL' && $r->finding ? 'FAIL (known)' : $r->result;
            $md .= sprintf("| %s | %s | %s | %d | %s | %s | %s |\n", $r->id, $res, $r->status ?? '', $r->ms, $r->actor ?? '', str_replace('|', '/', $r->title), $r->finding ?? '');
        }
        $bad = array_filter($this->results, fn ($r) => $r->result !== 'PASS' && $r->result !== 'NOT-APPLICABLE');
        if ($bad) {
            $md .= "\n## Expected vs actual\n";
            foreach ($bad as $r) {
                $md .= "\n### {$r->id} — {$r->title}".($r->finding ? " ({$r->finding})" : '')."\n\n";
                if ($r->request) {
                    $md .= "- Request: `{$r->request}` → HTTP {$r->status}\n";
                }
                foreach ($r->failures as $f) {
                    $md .= '- '.str_replace("\n", ' ', $f)."\n";
                }
                foreach ($r->notes as $n) {
                    $md .= "- Note: {$n}\n";
                }
            }
        }
        if (Sandbox::$strays) {
            $md .= "\n## Outgoing HTTP calls the sandbox blocked\n\n";
            foreach (array_slice(Sandbox::$strays, 0, 50) as $s) {
                $md .= "- {$s['method']} {$s['url']}\n";
            }
        }

        return $md;
    }
}
