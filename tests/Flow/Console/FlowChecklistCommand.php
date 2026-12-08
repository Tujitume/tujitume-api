<?php

namespace Tests\Flow\Console;

use Illuminate\Console\Command;
use Tests\Flow\Runner\Spec;

/**
 * Generates the manual UI checklist (docs/qa/UI_MANUAL_CHECKLIST.md) from the `ui:` hints of the flow spec: per stage,
 * the snapshot to restore, then one checkbox per screen with the actor, what to do and what the tester should see.
 */
class FlowChecklistCommand extends Command
{
    protected $signature = 'flow:checklist {--out=docs/qa/UI_MANUAL_CHECKLIST.md}';

    protected $description = 'Generate the manual UI checklist (docs/qa/UI_MANUAL_CHECKLIST.md) from the ui: hints in tests/Flow/spec';

    public function handle(): int
    {
        $spec = Spec::load();
        $accounts = (array) ($spec->dataset['accounts'] ?? []);
        $md = ['# Manual UI checklist', '',
            '> Generated from the `ui:` hints in `tests/Flow/spec/*.yaml` by `php artisan flow:checklist --env=flow`. Do not edit by hand.',
            '> Budget: about 90 minutes for the whole list. Full expected results per step: `docs/qa/FLOW_TEST_PLAN.md`.',
            '',
            '**How to use it.** For each stage: restore the snapshot named in its heading (`php artisan flow:snapshot restore Sx --env=flow`),',
            'set the clock shown (`php artisan flow:clock set "D+…" --env=flow`), start the LIPR stub (`php artisan flow:sandbox --stub --env=flow`),',
            'sign in to the frontend as the actor (password `Test#Pass123!`) and tick each line when the screen shows what it says.',
            'Payments only complete when you answer them: `php artisan flow:sim-lipr success --env=flow`. Emails: `php artisan flow:mail --env=flow --links`.',
            '',
            'On every screen also check: no error toast or console error, no "undefined"/"null" text, dates as DD/MM/YYYY, amounts with the',
            'currency, statuses with their colour, user and AI text shown as plain text (no HTML runs).',
            'A line marked **known issue** shows what the design expects; today the screen will differ as the finding says (docs/qa/FINDINGS.md).',
        ];
        $total = 0;
        $ids = $spec->stageIds();
        foreach ($spec->stages as $i => $stage) {
            $lines = [];
            $this->collect($stage['steps'], '', $lines, $accounts);
            if ($lines === []) {
                continue;
            }
            $total += count($lines);
            $restore = $i > 0 ? 'restore '.$ids[$i - 1] : 'after `flow:reset`';
            $clock = $this->firstAt($stage['steps']);
            $md[] = '';
            $md[] = "## {$stage['stage']} {$stage['title']}";
            $md[] = '';
            $md[] = '_Start: '.$restore.($clock ? ', clock '.$clock : '').'._';
            $md[] = '';
            array_push($md, ...$lines);
        }
        $md[] = '';
        $md[] = "_{$total} screens._";
        $md[] = '';
        file_put_contents(base_path((string) $this->option('out')), implode("\n", $md));
        $this->info("Written {$this->option('out')} ({$total} screens).");

        return self::SUCCESS;
    }

    private function collect(array $steps, string $prefix, array &$lines, array $accounts): void
    {
        foreach ($steps as $step) {
            if (! is_array($step) || ($step['status'] ?? null) === 'NOT-APPLICABLE') {
                continue;
            }
            $id = $prefix.($step['id'] ?? '');
            if (isset($step['steps'])) {
                $this->collect((array) $step['steps'], $id.'.', $lines, $accounts);
            }
            if (empty($step['ui'])) {
                continue;
            }
            $actor = (string) ($step['actor'] ?? '');
            $who = isset($accounts[$actor]['email']) ? "{$actor} ({$accounts[$actor]['email']})" : ($actor ?: 'anyone');
            $see = $this->visible($step['expect'] ?? []);
            $known = ! empty($step['finding']) ? ' — **known issue '.$step['finding'].'**' : '';
            $each = isset($step['each']) ? ' _(repeat for each item)_' : '';
            $lines[] = "- [ ] **{$id}** · {$step['ui']} · as {$who}: ".$this->clean((string) ($step['title'] ?? '')).$each.($see ? " → see: {$see}" : '').$known;
        }
    }

    /** What a tester can see on screen or in the mailbox (no database details). */
    private function visible(array $e): string
    {
        $parts = [];
        foreach ((array) ($e['json'] ?? []) as $path => $exp) {
            // only what reads naturally on a screen: plain values, counts, "contains", approximate numbers, status badges
            if (is_array($exp) && array_diff(array_keys($exp), ['contains', 'count', 'approx', 'tol', 'value', 'label', 'color'])) {
                continue;
            }
            $field = preg_replace('/^(data\.)+/', '', (string) $path);
            $value = is_array($exp) ? (isset($exp['contains']) ? 'contains "'.(is_scalar($exp['contains']) ? $exp['contains'] : json_encode($exp['contains'])).'"' : (isset($exp['count']) ? $exp['count'].' items' : (isset($exp['approx']) ? '≈ '.$exp['approx'] : (isset($exp['value']) ? (string) $exp['value'] : json_encode($exp, JSON_UNESCAPED_UNICODE))))) : json_encode($exp, JSON_UNESCAPED_UNICODE);
            if (str_contains($value, '{{')) {
                continue;
            }
            $parts[] = "{$field} {$value}";
        }
        foreach ((array) ($e['mail'] ?? []) as $m) {
            $to = is_string($m['to'] ?? null) && ! str_contains($m['to'], '{{') ? $m['to'] : '';
            $subject = is_string($m['subject'] ?? null) && ! str_contains($m['subject'], '{{') ? '"'.$m['subject'].'"' : '';
            if ($to === '' && $subject === '') {
                continue;
            }
            $parts[] = 'email'.($to !== '' ? ' to '.$to : '').($subject !== '' ? ' '.$subject : '');
        }

        return $this->clean(implode('; ', array_slice($parts, 0, 5)));
    }

    private function firstAt(array $steps): ?string
    {
        foreach ($steps as $step) {
            if (isset($step['at'])) {
                return '"'.$step['at'].'"';
            }
        }

        return null;
    }

    private function clean(string $s): string
    {
        return trim(preg_replace('/\s+/', ' ', str_replace(['{{', '}}'], ['‹', '›'], $s)));
    }
}
