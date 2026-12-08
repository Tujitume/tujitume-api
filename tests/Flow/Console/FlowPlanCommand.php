<?php

namespace Tests\Flow\Console;

use Illuminate\Console\Command;
use Tests\Flow\Runner\Spec;

class FlowPlanCommand extends Command
{
    protected $signature = 'flow:plan {--out=docs/qa/FLOW_TEST_PLAN.md}';

    protected $description = 'Generate the human-readable test plan (docs/qa/FLOW_TEST_PLAN.md) from tests/Flow/spec';

    public function handle(): int
    {
        $spec = Spec::load();
        $md = [];
        $md[] = '# Program flow test plan';
        $md[] = '';
        $md[] = '> Generated from `tests/Flow/spec/*.yaml` by `php artisan flow:plan --env=flow`. Do not edit by hand: change the spec and regenerate.';
        $md[] = '> Dates are on the flow timeline: D0 = '.config('flow_test.d0').' (program setup day). Accounts and data: `tests/Flow/spec/dataset.yaml` (spec Appendix A).';
        $md[] = '';
        $md[] = '| Stage | Title | Steps |';
        $md[] = '|---|---|---|';
        foreach ($spec->stages as $stage) {
            $md[] = "| [{$stage['stage']}](#".strtolower(preg_replace('/[^a-z0-9]+/i', '-', $stage['stage'].'-'.$stage['title'])).") | {$stage['title']} | ".$this->countSteps($stage['steps']).' |';
        }
        $md[] = '';
        $md[] = 'Legend: **Actor** is the account (dataset `accounts`); **UI** is the screen a tester uses for the same step; **Finding** links to docs/qa/FINDINGS.md.';
        foreach ($spec->stages as $stage) {
            $md[] = '';
            $md[] = "## {$stage['stage']} {$stage['title']}";
            if (! empty($stage['summary'])) {
                $md[] = '';
                $md[] = trim((string) $stage['summary']);
            }
            if (! empty($stage['variants'])) {
                $md[] = '';
                $md[] = '_Variants: '.implode(', ', (array) $stage['variants']).'_';
            }
            $md[] = '';
            $md[] = '| Step | Actor | Action | Expected | UI | Notes |';
            $md[] = '|---|---|---|---|---|---|';
            foreach ($stage['steps'] as $step) {
                $this->rows($md, $step, '');
            }
        }
        $md[] = '';
        $path = base_path((string) $this->option('out'));
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, implode("\n", $md));
        $this->info('Written '.$this->option('out'));

        return self::SUCCESS;
    }

    private function countSteps(array $steps): int
    {
        $n = 0;
        foreach ($steps as $s) {
            $n += isset($s['steps']) ? $this->countSteps($s['steps']) : 1;
        }

        return $n;
    }

    private function rows(array &$md, array $step, string $prefix): void
    {
        $id = $prefix.($step['id'] ?? '');
        if (isset($step['each']) && isset($step['steps'])) {
            $md[] = '| **'.$id.'** | | _for each '.$this->cell(is_string($step['each']) ? $step['each'] : json_encode($step['each'])).(isset($step['where']) ? ' where '.$this->cell(json_encode($step['where'])) : '').'_ | '.$this->cell($step['title'] ?? '').' | | |';
            foreach ($step['steps'] as $i => $sub) {
                $sub['id'] ??= (string) ($i + 1);
                $this->rows($md, $sub, $id.'.');
            }

            return;
        }
        $action = '';
        if (isset($step['at'])) {
            $action .= 'at '.$step['at'].'<br>';
        }
        if (isset($step['advance'])) {
            $action .= 'advance '.$step['advance'].'<br>';
        }
        if (isset($step['request'])) {
            $action .= '`'.strtoupper($step['request']['method'] ?? 'GET').' '.$step['request']['uri'].'`';
        }
        if (isset($step['do'])) {
            $args = array_diff_key($step, array_flip(['id', 'title', 'ui', 'doc', 'expect', 'capture', 'do', 'actor', 'finding', 'vars', 'at', 'advance', 'variants', 'each', 'where', 'status', 'reason']));
            $action .= 'do `'.$step['do'].'`'.($args ? ' '.$this->cell(json_encode($args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) : '');
        }
        if (isset($step['each'])) {
            $action = '_for each '.$this->cell(is_string($step['each']) ? $step['each'] : 'item').'_: '.$action;
        }
        $notes = [];
        if (($step['status'] ?? null) === 'NOT-APPLICABLE') {
            $notes[] = 'NOT-APPLICABLE: '.($step['reason'] ?? '');
        }
        if (! empty($step['finding'])) {
            $notes[] = 'Finding '.$step['finding'];
        }
        if (! empty($step['variants'])) {
            $notes[] = 'variants: '.implode(', ', (array) $step['variants']);
        }
        if (! empty($step['doc'])) {
            $notes[] = $step['doc'];
        }
        $md[] = '| '.$id.' | '.($step['actor'] ?? '').' | '.$action.' | **'.$this->cell($step['title'] ?? '').'**<br>'.$this->cell($this->expected($step['expect'] ?? [])).' | '.$this->cell($step['ui'] ?? '').' | '.$this->cell(implode('; ', $notes)).' |';
    }

    private function expected(array $e): string
    {
        $parts = [];
        if (isset($e['status'])) {
            $parts[] = 'HTTP '.implode('|', (array) $e['status']);
        }
        foreach ((array) ($e['json'] ?? []) as $path => $exp) {
            $parts[] = $path.' '.$this->describe($exp);
        }
        foreach ((array) ($e['json_absent'] ?? []) as $path) {
            $parts[] = $path.' absent';
        }
        if (! empty($e['lacks_keys'])) {
            $parts[] = 'no keys '.implode(', ', (array) $e['lacks_keys']).' anywhere';
        }
        foreach ((array) ($e['body_not_contains'] ?? []) as $n) {
            $parts[] = 'body without "'.$n.'"';
        }
        foreach ((array) ($e['out'] ?? []) as $path => $exp) {
            $parts[] = $path.' '.$this->describe($exp);
        }
        foreach ((array) ($e['db'] ?? []) as $check) {
            $d = 'DB '.$check['table'];
            if (isset($check['where'])) {
                $d .= ' where '.json_encode($check['where'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            if (isset($check['count'])) {
                $d .= ' count '.$this->describe($check['count']);
            }
            if (isset($check['has'])) {
                $d .= ' has '.json_encode($check['has'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            $parts[] = $d;
        }
        foreach ((array) ($e['mail'] ?? []) as $m) {
            $parts[] = 'mail to '.($m['to'] ?? 'someone').(isset($m['subject']) ? ' "'.(is_array($m['subject']) ? json_encode($m['subject']) : $m['subject']).'"' : '');
        }
        if (isset($e['mail_count'])) {
            $parts[] = 'mails: '.$this->describe($e['mail_count']);
        }
        foreach ((array) ($e['no_mail_to'] ?? []) as $to) {
            $parts[] = 'no mail to '.$to;
        }

        return implode('; ', $parts);
    }

    private function describe(mixed $exp): string
    {
        if (! is_array($exp)) {
            return '= '.json_encode($exp, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $ops = [];
        foreach ($exp as $op => $v) {
            $ops[] = $op.' '.json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return implode(', ', $ops);
    }

    private function cell(string $s): string
    {
        return str_replace(['|', "\n"], ['\\|', ' '], $s);
    }
}
