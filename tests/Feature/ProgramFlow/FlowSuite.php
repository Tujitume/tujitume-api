<?php

namespace Tests\Feature\ProgramFlow;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use RuntimeException;
use Tests\Flow\FlowTestServiceProvider;
use Tests\Flow\Runner\Context;
use Tests\Flow\Runner\FlowRunner;
use Tests\Flow\Runner\RunReport;
use Tests\Flow\Runner\Spec;
use Tests\Flow\Runner\StepResult;
use Tests\Flow\Support\IntegrityChecks;
use Tests\Flow\Support\LiprStub;
use Tests\Flow\Support\SandboxState;
use Tests\Flow\Support\Snapshots;

/**
 * Shared by the ProgramFlow Pest files. Boots one sandbox application for the PHP process, runs the flow spec
 * (tests/Flow/spec) once through the real API and keeps the report; every test then checks its own part of it
 * (a stage, an applicant, a NEG case, a permission row…). Run with: php artisan test -c phpunit.flow.xml
 *
 *   FLOW_FROM=S5   start at S5 from the Pest snapshot of the stage before it (saved by an earlier full Pest run)
 *   FLOW_TO=S9     stop after S9
 *   FLOW_QUIET=1   no progress lines while the flow runs
 *   FLOW_ONLY=S14,NEG-3   only steps whose id starts with one of these (with FLOW_FROM / FLOW_TO)
 */
final class FlowSuite
{
    private static ?Application $app = null;

    private static ?Spec $spec = null;

    /** @var array<string, RunReport> */
    private static array $reports = [];

    private static ?array $integrity = null;

    public static function specDir(): string
    {
        return dirname(__DIR__, 2).'/Flow/spec';
    }

    /** The spec, readable without an application (Pest datasets are built before any test runs). */
    public static function spec(): Spec
    {
        return self::$spec ??= Spec::load(self::specDir());
    }

    public static function app(): Application
    {
        if (self::$app) {
            return self::$app;
        }
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        if (! $app->providerIsLoaded(FlowTestServiceProvider::class)) {
            throw new RuntimeException('The flow sandbox did not start. Run this suite with its own config: php artisan test -c phpunit.flow.xml');
        }

        return self::$app = $app;
    }

    /** The golden path (ai_assisted), run once per process. */
    public static function golden(): RunReport
    {
        $only = array_values(array_filter(array_map('trim', explode(',', (string) self::env('FLOW_ONLY')))));
        $report = self::run('ai_assisted', self::env('FLOW_FROM'), self::env('FLOW_TO'), $only);
        // The invariants are read right after the golden path, before any variant run changes the sandbox
        self::$integrity ??= IntegrityChecks::run();

        return $report;
    }

    /** Integrity checks of the sandbox as the golden path left it. */
    public static function integrity(): array
    {
        self::golden();

        return self::$integrity;
    }

    /**
     * One flow run. Without $from: a fresh sandbox. With $from: the Pest snapshot of the stage before it.
     * Every run writes storage/flow-reports/pest/<run>.md and .json.
     */
    public static function run(string $variant, ?string $from = null, ?string $to = null, array $only = []): RunReport
    {
        $key = implode('|', [$variant, $from, $to, implode(',', $only)]);
        if (isset(self::$reports[$key])) {
            return self::$reports[$key];
        }
        self::app();
        $spec = self::spec();

        if ($from !== null && $spec->position($from) > 0) {
            $previous = $spec->stageIds()[$spec->position($from) - 1];
            if (! Snapshots::exists($previous)) {
                throw new RuntimeException("Starting at {$from} needs the Pest snapshot of {$previous}: run the whole suite once first (php artisan test -c phpunit.flow.xml).");
            }
            Snapshots::restore($previous);
        } else {
            SandboxState::fresh();
        }
        LiprStub::ensureRunning();

        $ctx = new Context($spec->dataset, array_filter([
            'run_id' => 'pest-'.date('Ymd-His'),
            'variant' => $variant,
            'from' => $from,
            'to' => $to,
            'only' => $only ?: null,
            // Snapshots after every stage of the golden path, so one suite (or one stage) can be re-run from there
            'snapshot' => $variant === 'ai_assisted' && $only === [],
        ], fn ($v) => $v !== null && $v !== false));
        if (! self::env('FLOW_QUIET')) {
            $ctx->out = function (string $line) {
                if (str_starts_with($line, '== ')) {
                    fwrite(STDERR, '  flow '.substr($line, 3).PHP_EOL);
                }
            };
        }

        $report = (new FlowRunner($spec, $ctx))->run();
        $report->write();
        if (! self::env('FLOW_QUIET')) {
            $c = $report->counts();
            fwrite(STDERR, sprintf("  flow %s: %d PASS · %d FAIL · %d KNOWN · %d BLOCKED · %d N/A in %.1fs · %s\n",
                $variant, $c['PASS'], $c['FAIL'], $c['KNOWN'], $c['BLOCKED'], $c['NOT-APPLICABLE'], $report->seconds, $report->mdPath));
        }

        return self::$reports[$key] = $report;
    }

    /** @return StepResult[] */
    public static function results(RunReport $report, callable $filter): array
    {
        return array_values(array_filter($report->results, $filter));
    }

    /** @return StepResult[] the steps of one stage */
    public static function stage(RunReport $report, string $stage): array
    {
        return self::results($report, fn (StepResult $r) => strcasecmp($r->stage, $stage) === 0);
    }

    /** @return StepResult[] steps whose id (or title) carries a case id such as NEG-10, ISO-3, PERM-2, E-6 */
    public static function tagged(RunReport $report, string $tag): array
    {
        $re = '/(?<![A-Za-z0-9])'.preg_quote($tag, '/').'(?![0-9])/i';

        return self::results($report, fn (StepResult $r) => preg_match($re, $r->id) || preg_match($re, $r->title));
    }

    /** @return StepResult[] steps of one applicant (loop steps carry the ref in their id: S3.5[APP-001].submit) */
    public static function applicant(RunReport $report, string $ref): array
    {
        return self::results($report, fn (StepResult $r) => str_contains($r->id, '['.$ref.']') || str_contains($r->title, $ref));
    }

    /**
     * The steps that make a suite red: a FAIL without a logged finding, or BLOCKED. A FAIL with a finding is a KNOWN
     * issue (docs/qa/FINDINGS.md) and does not fail the suite.
     *
     * @param  StepResult[]  $results
     * @return string[] one readable line (with expected vs actual) per problem
     */
    public static function problems(array $results): array
    {
        $out = [];
        foreach ($results as $r) {
            if ($r->result === 'BLOCKED' || ($r->result === 'FAIL' && ! $r->finding)) {
                $line = "{$r->result} {$r->id} — {$r->title}".($r->request ? " [{$r->request} → {$r->status}]" : '');
                foreach (array_slice($r->failures, 0, 5) as $f) {
                    $line .= "\n      - ".mb_strimwidth(str_replace("\n", ' ', $f), 0, 500, '…');
                }
                $out[] = $line;
            }
        }

        return $out;
    }

    /** Known issues (FAIL with a finding id) in these results, for messages. */
    public static function known(array $results): array
    {
        return array_values(array_unique(array_filter(array_map(fn (StepResult $r) => $r->result === 'FAIL' ? $r->finding : null, $results))));
    }

    /** Ids of every step in the spec (loops not expanded), for coverage datasets. */
    public static function specStepIds(): array
    {
        $ids = [];
        $walk = function (array $steps) use (&$walk, &$ids) {
            foreach ($steps as $step) {
                $ids[] = ['id' => (string) ($step['id'] ?? ''), 'title' => (string) ($step['title'] ?? '')];
                if (isset($step['steps'])) {
                    $walk((array) $step['steps']);
                }
            }
        };
        foreach (self::spec()->stages as $stage) {
            $walk($stage['steps']);
        }

        return $ids;
    }

    /** Case ids (NEG-10, ISO-2…) that appear in step ids or titles of the spec. */
    public static function specTags(string $prefix): array
    {
        $tags = [];
        foreach (self::specStepIds() as $s) {
            if (preg_match_all('/(?<![A-Za-z0-9])('.preg_quote($prefix, '/').'-?[0-9]+)(?![0-9])/i', $s['id'].' '.$s['title'], $m)) {
                foreach ($m[1] as $tag) {
                    $tags[strtoupper($tag)] = true;
                }
            }
        }
        $tags = array_keys($tags);
        natsort($tags);

        return array_values($tags);
    }

    private static function env(string $name): ?string
    {
        $v = getenv($name);

        return $v === false || $v === '' ? null : $v;
    }
}
