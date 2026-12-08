<?php

namespace Tests\Flow\Support;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The flow's controlled clock (Carbon test-now), shared by HTTP requests, artisan commands and queue workers through
 * storage/flow/clock.json.
 *
 *  - frozen: every process sees exactly the stored instant (the runner and Pest use this; each step nudges it forward)
 *  - flowing: the stored instant plus the real seconds since it was set (QA clicking through the UI)
 *
 * Timeline expressions: "D+7", "D-3", "D+7 14:30", "D0", absolute dates ("2027-03-08 09:00").
 */
final class FlowClock
{
    private static ?array $cache = null;

    public static function path(): string
    {
        return rtrim((string) config('flow_test.paths.state', storage_path('flow')), '/\\').'/clock.json';
    }

    public static function state(): ?array
    {
        $file = self::path();
        if (! is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    public static function d0(): CarbonImmutable
    {
        $state = self::state();

        return CarbonImmutable::parse($state['d0'] ?? config('flow_test.d0', '2027-03-01 09:00:00'), config('app.timezone', 'UTC'));
    }

    /** The flow instant now (without touching the process clock). */
    public static function current(): ?Carbon
    {
        $state = self::state();
        if (! $state || empty($state['now'])) {
            return null;
        }
        $at = Carbon::parse($state['now']);
        if (empty($state['frozen'])) {
            $at = $at->addSeconds(max(0, time() - (int) ($state['set_at_real'] ?? time())));
        }

        return $at;
    }

    /** Apply the stored clock to this process (boot of every sandbox request, command and worker). */
    public static function applyFromState(): void
    {
        if (! config('flow_test.enabled') && ! app()->runningUnitTests()) {
            return;
        }
        $now = self::current();
        if ($now) {
            self::setProcessNow($now);
        }
    }

    public static function set(\DateTimeInterface|string $at, bool $frozen = true, ?\DateTimeInterface $d0 = null): Carbon
    {
        $at = $at instanceof \DateTimeInterface ? Carbon::instance($at) : self::resolve($at);
        $state = self::state() ?? [];
        $state['d0'] = ($d0 ? CarbonImmutable::instance($d0) : self::d0())->format('Y-m-d H:i:s');
        $state['now'] = $at->toIso8601String();
        $state['frozen'] = $frozen;
        $state['set_at_real'] = time();
        self::write($state);
        self::setProcessNow($at);

        return $at;
    }

    /** "+37d", "+2h", "+30m", "+90s", "+1w", "-1d" */
    public static function advance(string $by, ?bool $frozen = null): Carbon
    {
        if (! preg_match('/^([+-]?)(\d+)\s*([smhdw])$/i', trim($by), $m)) {
            throw new InvalidArgumentException("Clock advance must look like +37d, +2h, +30m, +90s or +1w (got '{$by}')");
        }
        $seconds = (int) $m[2] * ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800][strtolower($m[3])];
        $from = self::current() ?? Carbon::now();
        $state = self::state();

        return self::set($m[1] === '-' ? $from->copy()->subSeconds($seconds) : $from->copy()->addSeconds($seconds), $frozen ?? (bool) ($state['frozen'] ?? true));
    }

    /** Nudge a frozen clock forward a little (keeps created_at ordering between steps). */
    public static function tick(int $seconds = 1): void
    {
        $now = self::current();
        if ($now) {
            $state = self::state();
            $state['now'] = $now->addSeconds($seconds)->toIso8601String();
            $state['set_at_real'] = time();
            self::write($state);
            self::setProcessNow(Carbon::parse($state['now']));
        }
    }

    public static function reset(): void
    {
        @unlink(self::path());
        self::$cache = null;
        self::setProcessNow(null);
    }

    /** "D+7", "D-3 14:30", "D0", "2027-03-08", "2027-03-08 10:00" → instant (D offsets keep D0's time unless given). */
    public static function resolve(string $expr): Carbon
    {
        $expr = trim($expr);
        if (preg_match('/^D\s*([+-]\s*\d+)?(?:\s+(\d{1,2}:\d{2}(?::\d{2})?))?$/i', $expr, $m)) {
            $days = isset($m[1]) && $m[1] !== '' ? (int) str_replace(' ', '', $m[1]) : 0;
            $at = Carbon::instance(self::d0()->toMutable())->addDays($days);
            if (! empty($m[2])) {
                [$h, $i, $s] = array_map('intval', explode(':', $m[2].(substr_count($m[2], ':') === 1 ? ':00' : '')));
                $at->setTime($h, $i, $s);
            }

            return $at;
        }

        return Carbon::parse($expr, config('app.timezone', 'UTC'));
    }

    private static function write(array $state): void
    {
        $dir = dirname(self::path());
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        file_put_contents(self::path(), json_encode($state, JSON_PRETTY_PRINT));
        self::$cache = $state;
    }

    private static function setProcessNow(?\DateTimeInterface $at): void
    {
        Carbon::setTestNow($at ? Carbon::instance($at) : null);
        CarbonImmutable::setTestNow($at ? CarbonImmutable::instance($at) : null);
    }
}
