<?php

namespace Tests\Flow\Runner;

use Illuminate\Http\UploadedFile;
use Tests\Flow\Support\FlowClock;
use Tests\Flow\Support\Refs;

/**
 * Resolves {{...}} placeholders in spec values.
 *
 *   {{D+7}}  {{D-3}}  {{D0}}           date (Y-m-d) on the flow timeline
 *   {{D+7 14:30}}                      date-time (Y-m-d H:i:s)
 *   {{D+7|iso}} {{D+7|datetime}} {{D+7|date}} {{D+7|time}} {{D+7|dmy}} {{D+7|long}}
 *   {{now}} {{now|date}}               the flow clock
 *   {{ref:program.id}}                 a captured value (missing → the step is BLOCKED)
 *   {{ref?:program.id}}                a captured value or null
 *   {{data:applicants.APP-001.business}}  the dataset (tests/Flow/spec/dataset.yaml)
 *   {{item}} {{item.ref}}              the current loop item
 *   {{var:name}}                       a value set earlier in the same step/loop
 *   {{actor:po.id}} {{actor:po.email}} {{actor:po.token}}
 *   {{file:pitch_deck_APP-001}}        a fixture file (an uploaded file in multipart bodies)
 *   {{env:KEY}}  {{run}}  {{uniq}}
 *
 * When a value is exactly one placeholder its type is kept (ints, lists, objects, files).
 */
final class Placeholders
{
    public array $item = [];

    public array $vars = [];

    public function __construct(private Context $context)
    {
    }

    public function resolve(mixed $value): mixed
    {
        // {$merge: [base, overrides…]}: the golden payload with a few fields changed (array_replace_recursive)
        if (is_array($value) && array_keys($value) === ['$merge']) {
            $parts = array_map(fn ($p) => (array) $this->resolve($p), (array) $value['$merge']);

            return array_replace_recursive(...$parts);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[is_string($k) ? $this->resolveString($k) : $k] = $this->resolve($v);
            }

            return $out;
        }
        if (! is_string($value) || ! str_contains($value, '{{')) {
            return $value;
        }

        return $this->resolveString($value);
    }

    private function resolveString(string $value): mixed
    {
        if (! str_contains($value, '{{')) {
            return $value;
        }
        if (preg_match('/^\{\{\s*([^{}]+?)\s*\}\}$/', $value, $m)) {
            return $this->value($m[1]);
        }

        return preg_replace_callback('/\{\{\s*([^{}]+?)\s*\}\}/', function ($m) {
            $v = $this->value($m[1]);
            if ($v instanceof UploadedFile) {
                return $v->getPathname();
            }

            return is_array($v) ? json_encode($v) : (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v);
        }, $value);
    }

    public function value(string $expr): mixed
    {
        $filter = null;
        if (str_contains($expr, '|')) {
            [$expr, $filter] = array_map('trim', explode('|', $expr, 2));
        }

        if (preg_match('/^D\s*[+-]?\s*\d*(\s+\d{1,2}:\d{2}(:\d{2})?)?$/i', $expr)) {
            $at = FlowClock::resolve($expr);

            return $this->formatDate($at, $filter ?? (preg_match('/\d{1,2}:\d{2}/', $expr) ? 'datetime' : 'date'));
        }
        if ($expr === 'now') {
            return $this->formatDate(now(), $filter ?? 'iso');
        }
        if ($expr === 'run') {
            return $this->context->runId;
        }
        if ($expr === 'uniq') {
            return substr(md5($this->context->runId.microtime()), 0, 8);
        }
        if ($expr === 'item') {
            return $this->filter($this->item, $filter);
        }
        if (str_starts_with($expr, 'item.')) {
            [$found, $v] = JsonPath::get($this->item, substr($expr, 5));
            if (! $found) {
                throw new MissingValue("loop item has no '".substr($expr, 5)."'");
            }

            return $this->filter($v, $filter);
        }
        if (! str_contains($expr, ':')) {
            throw new MissingValue("unknown placeholder {{{$expr}}}");
        }
        [$kind, $arg] = array_map('trim', explode(':', $expr, 2));
        $arg = $this->resolveString($arg); // nested: {{ref:app.{{item.ref}}.id}} is written as {{ref:app.[item.ref].id}}
        $arg = preg_replace_callback('/\[(item(?:\.[\w.-]+)?|var:[\w.-]+)\]/', fn ($m) => (string) $this->value($m[1]), (string) $arg);

        $v = match ($kind) {
            'ref' => Refs::has($arg) ? Refs::get($arg) : throw new MissingValue("ref '{$arg}' was never captured (an earlier step failed or did not run)"),
            'ref?' => Refs::get($arg),
            'data' => $this->data($arg),
            'var' => array_key_exists($arg, $this->vars) ? $this->vars[$arg] : throw new MissingValue("var '{$arg}' not set"),
            'actor' => $this->actor($arg),
            'file' => $this->context->files->upload($arg),
            'filepath' => $this->context->files->path($arg),
            'env' => env($arg),
            default => throw new MissingValue("unknown placeholder kind '{$kind}'"),
        };

        return $this->filter($v, $filter);
    }

    private function data(string $path): mixed
    {
        [$found, $v] = JsonPath::get($this->context->dataset, $path);
        if (! $found) {
            throw new MissingValue("dataset has no '{$path}'");
        }

        return $this->resolve($v);
    }

    private function actor(string $arg): mixed
    {
        [$key, $field] = array_pad(explode('.', $arg, 2), 2, 'id');

        return $this->context->actors->field($key, $field);
    }

    private function filter(mixed $v, ?string $filter): mixed
    {
        return match ($filter) {
            null, '' => $v,
            'int' => (int) $v,
            'float' => (float) $v,
            'string' => (string) $v,
            'json' => json_encode($v),
            'upper' => strtoupper((string) $v),
            'lower' => strtolower((string) $v),
            'count' => is_countable($v) ? count($v) : 0,
            'keys' => is_array($v) ? array_keys($v) : [],
            'yesno' => $v ? 'yes' : 'no',
            default => throw new MissingValue("unknown filter |{$filter}"),
        };
    }

    private function formatDate(\DateTimeInterface $at, string $format): string|int
    {
        $c = \Illuminate\Support\Carbon::instance($at);

        return match ($format) {
            'date' => $c->format('Y-m-d'),
            'datetime' => $c->format('Y-m-d H:i:s'),
            'iso' => $c->toIso8601String(),
            'time' => $c->format('H:i'),
            'dmy' => $c->format('d/m/Y'),
            'long' => $c->format('j M Y'),
            'ts' => $c->getTimestamp(),
            default => $c->format($format),
        };
    }
}
