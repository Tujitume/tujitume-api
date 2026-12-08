<?php

namespace Tests\Flow\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Tests\Flow\Runner\JsonPath;
use Tests\Flow\Runner\Spec;
use Tests\Flow\Support\FlowClock;

/**
 * Generates a Postman collection + environment from the flow spec (docs/qa/postman/). Run it with Newman against a
 * sandbox server (see docs/qa/newman.md). Dataset values and flow dates are resolved now; captured values become
 * collection variables (ref_program_id…); sign-ins, clock moves and LIPR callbacks become extra requests (the sandbox's
 * /api/__flow routes). Steps the API cannot express (PHP hooks, loops over captured lists) are listed as skipped.
 */
class FlowPostmanCommand extends Command
{
    protected $signature = 'flow:postman {--out=docs/qa/postman} {--base-url=http://127.0.0.1:8001}';

    protected $description = 'Generate the Postman collection and environment for Newman from tests/Flow/spec';

    private array $dataset = [];

    private array $loggedIn = [];

    private ?string $staffSession = null;

    private array $skipped = [];

    private array $item = [];

    public function handle(): int
    {
        $spec = Spec::load();
        $this->dataset = $spec->dataset;
        $folders = [];
        foreach ($spec->stages as $stage) {
            if (! empty($stage['variants']) && ! in_array('ai_assisted', (array) $stage['variants'], true)) {
                continue;
            }
            $items = [];
            foreach ($stage['steps'] as $step) {
                foreach ($this->convert($step, '') as $it) {
                    $items[] = $it;
                }
            }
            $folders[] = ['name' => $stage['stage'].' · '.$stage['title'], 'item' => $items];
        }

        $collection = [
            'info' => [
                '_postman_id' => (string) Str::uuid(),
                'name' => 'Tujitume program flow (generated)',
                'description' => "Generated from tests/Flow/spec by `php artisan flow:postman --env=flow`. Do not edit: regenerate.\nRun against a sandbox server only (FLOW_TEST_MODE=true). See docs/qa/newman.md.",
                'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
            ],
            'event' => [['listen' => 'prerequest', 'script' => ['type' => 'text/javascript', 'exec' => [
                "pm.request.headers.upsert({key: 'Accept', value: 'application/json'});",
            ]]]],
            'item' => $folders,
            'variable' => [['key' => 'run_id', 'value' => 'newman']],
        ];
        $env = [
            'id' => (string) Str::uuid(),
            'name' => 'Tujitume flow sandbox',
            'values' => [
                ['key' => 'base_url', 'value' => rtrim((string) $this->option('base-url'), '/'), 'enabled' => true],
                ['key' => 'flow_key', 'value' => (string) config('flow_test.key'), 'enabled' => true],
                ['key' => 'password', 'value' => (string) ($this->dataset['password'] ?? ''), 'enabled' => true],
            ],
            '_postman_variable_scope' => 'environment',
        ];

        $dir = base_path((string) $this->option('out'));
        @mkdir($dir, 0775, true);
        file_put_contents("{$dir}/tujitume-flow.postman_collection.json", json_encode($collection, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        file_put_contents("{$dir}/tujitume-flow.postman_environment.json", json_encode($env, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $count = array_sum(array_map(fn ($f) => count($f['item']), $folders));
        $this->info("Written {$this->option('out')}/tujitume-flow.postman_collection.json ({$count} requests) and the environment.");
        if ($this->skipped) {
            $this->line(count($this->skipped).' steps have no HTTP form (run them with flow:run): '.implode(', ', array_slice($this->skipped, 0, 20)).(count($this->skipped) > 20 ? '…' : ''));
        }

        return self::SUCCESS;
    }

    /** @return array<int, array> Postman items for one spec step */
    private function convert(array $step, string $prefix): array
    {
        $id = $prefix.($step['id'] ?? '');
        if (($step['status'] ?? null) === 'NOT-APPLICABLE' || (! empty($step['variants']) && ! in_array('ai_assisted', (array) $step['variants'], true))) {
            return [];
        }
        if (isset($step['each'])) {
            $list = $this->staticList($step['each']);
            if ($list === null) {
                $this->skipped[] = $id;

                return [];
            }
            $out = [];
            foreach ($list as $key => $item) {
                $item = is_array($item) ? $item : ['value' => $item];
                if (is_string($key)) {
                    $item['key'] ??= $key;
                }
                if (isset($step['where']) && \Tests\Flow\Runner\Matcher::check($item, $step['where']) !== null) {
                    continue;
                }
                $saved = $this->item;
                $this->item = $item;
                $label = $item['ref'] ?? $item['key'] ?? $item['value'] ?? '';
                $subs = $step['steps'] ?? [array_diff_key($step, array_flip(['each', 'where', 'steps']))];
                foreach ($subs as $i => $sub) {
                    $sub['id'] = isset($step['steps']) ? ($sub['id'] ?? (string) ($i + 1)) : '';
                    $sub['title'] ??= $step['title'] ?? '';
                    foreach ($this->convert($sub, $id.'['.$label.']'.($sub['id'] !== '' ? '.' : '')) as $it) {
                        $out[] = $it;
                    }
                }
                $this->item = $saved;
            }

            return $out;
        }

        $items = [];
        // clock moves first (a sandbox route), then sign-in again: tokens idle out when the clock jumps
        $clock = $step['at'] ?? null;
        if ($clock !== null || isset($step['advance'])) {
            $body = $clock !== null ? ['set' => FlowClock::resolve((string) $this->static($clock))->toDateTimeString(), 'frozen' => true] : ['advance' => $step['advance'], 'frozen' => true];
            $items[] = $this->flowRequest("{$id} · clock", 'POST', '/api/__flow/clock', $body);
            $this->loggedIn = [];
            $this->staffSession = null;
        }

        $actor = isset($step['actor']) ? (string) $this->static($step['actor']) : null;
        if (isset($step['request'])) {
            if ($actor && $actor !== 'guest' && ! ($step['request']['no_auth'] ?? false)) {
                foreach ($this->signIn($actor) as $it) {
                    $items[] = $it;
                }
            }
            $items[] = $this->request($id, $step, $actor);
        } elseif (isset($step['do'])) {
            $converted = $this->action($id, $step, $actor);
            if ($converted === null) {
                $this->skipped[] = $id;
            } else {
                foreach ($converted as $it) {
                    $items[] = $it;
                }
            }
        }

        return $items;
    }

    private function signIn(string $actor): array
    {
        $def = $this->dataset['accounts'][$actor] ?? null;
        if (! $def) {
            return [];
        }
        $password = $def['password'] ?? $this->dataset['password'];
        if (($def['guard'] ?? null) === 'admin') {
            if ($this->staffSession === $actor) {
                return [];
            }
            $this->staffSession = $actor;

            return [
                ['name' => "sign in (staff) {$actor}: form", 'request' => ['method' => 'GET', 'header' => [['key' => 'Accept', 'value' => 'text/html']], 'url' => $this->url('/admin/login')],
                    'event' => [$this->test(["const m = pm.response.text().match(/name=\"_token\"\\s+value=\"([^\"]+)\"/);", "pm.collectionVariables.set('csrf', m ? m[1] : '');"])]],
                ['name' => "sign in (staff) {$actor}", 'request' => ['method' => 'POST', 'header' => [['key' => 'Accept', 'value' => 'text/html']], 'url' => $this->url('/admin/login'),
                    'body' => ['mode' => 'urlencoded', 'urlencoded' => [['key' => '_token', 'value' => '{{csrf}}'], ['key' => 'email', 'value' => $def['email']], ['key' => 'password', 'value' => $password]]]],
                    'event' => [$this->test(["pm.test('staff signed in', () => pm.expect(pm.response.code).to.be.oneOf([200, 302]));"])]],
            ];
        }
        if (isset($this->loggedIn[$actor])) {
            return [];
        }
        $this->loggedIn[$actor] = true;
        $var = $this->var($actor);

        return [[
            'name' => "sign in {$actor}",
            'request' => ['method' => 'POST', 'header' => [['key' => 'Content-Type', 'value' => 'application/json']], 'url' => $this->url('/api/v1/login'),
                'body' => ['mode' => 'raw', 'raw' => json_encode(['email' => $def['email'], 'password' => $password, 'browserLoginCheck' => true]), 'options' => ['raw' => ['language' => 'json']]]],
            'event' => [$this->test([
                'const j = pm.response.json();',
                "pm.test('signed in', () => pm.expect(j.token, 'token').to.be.a('string'));",
                "pm.collectionVariables.set('token_{$var}', j.token);",
                "if (j.user) pm.collectionVariables.set('actor_{$var}_id', j.user.id);",
            ])],
        ]];
    }

    private function request(string $id, array $step, ?string $actor): array
    {
        $req = $step['request'];
        $method = strtoupper($req['method'] ?? 'GET');
        $headers = [];
        if ($actor && $actor !== 'guest' && ! ($req['no_auth'] ?? false) && ($this->dataset['accounts'][$actor]['guard'] ?? 'sanctum') !== 'admin') {
            $headers[] = ['key' => 'Authorization', 'value' => 'Bearer '.(isset($req['token']) ? $this->convertString((string) $req['token']) : '{{token_'.$this->var($actor).'}}')];
        }
        foreach ((array) ($req['headers'] ?? []) as $k => $v) {
            $headers[] = ['key' => $k, 'value' => $this->convertString((string) $v)];
        }
        $uri = $this->convertString((string) $req['uri']);
        if (! empty($req['query'])) {
            $uri .= (str_contains($uri, '?') ? '&' : '?').http_build_query($this->convertValue($req['query']));
        }
        $postman = ['method' => $method, 'header' => $headers, 'url' => $this->url($uri)];
        if (isset($req['json'])) {
            $headers[] = ['key' => 'Content-Type', 'value' => 'application/json'];
            $postman['header'] = $headers;
            $postman['body'] = ['mode' => 'raw', 'raw' => $this->jsonBody($req['json']), 'options' => ['raw' => ['language' => 'json']]];
        } elseif (isset($req['multipart'])) {
            $postman['body'] = ['mode' => 'formdata', 'formdata' => $this->formData((array) $req['multipart'])];
        } elseif (isset($req['form'])) {
            $postman['body'] = ['mode' => 'urlencoded', 'urlencoded' => array_map(fn ($k, $v) => ['key' => $k, 'value' => (string) $this->convertValue($v)], array_keys($req['form']), $req['form'])];
        }

        return ['name' => trim($id.' '.($step['title'] ?? '')), 'request' => $postman, 'event' => [$this->test($this->assertions($step))]];
    }

    /** Runner actions that have an HTTP form on the sandbox routes. */
    private function action(string $id, array $step, ?string $actor): ?array
    {
        $name = trim($id.' '.($step['title'] ?? ''));
        switch ($step['do']) {
            case 'clock.set':
                $this->loggedIn = [];
                $this->staffSession = null;

                return [$this->flowRequest($name, 'POST', '/api/__flow/clock', ['set' => FlowClock::resolve((string) $this->static($step['to']))->toDateTimeString(), 'frozen' => true])];
            case 'clock.advance':
                $this->loggedIn = [];
                $this->staffSession = null;

                return [$this->flowRequest($name, 'POST', '/api/__flow/clock', ['advance' => $step['by'], 'frozen' => true])];
            case 'artisan':
                $command = trim($step['command'].' '.implode(' ', array_map(fn ($k, $v) => is_int($k) ? $v : (is_bool($v) ? ($v ? $k : '') : "{$k}={$v}"), array_keys((array) ($step['args'] ?? [])), (array) ($step['args'] ?? []))));

                return [$this->flowRequest($name, 'POST', '/api/__flow/command', ['command' => $command], $this->assertions($step, false))];
            case 'lipr.callback':
                $body = array_filter(['outcome' => $step['outcome'] ?? 'success', 'path' => $step['path'] ?? null, 'duplicate' => $step['duplicate'] ?? null, 'reference' => isset($step['reference']) ? $this->convertString((string) $step['reference']) : null], fn ($v) => $v !== null);

                return [$this->flowRequest($name, 'POST', '/api/__flow/lipr/callback', $body)];
            case 'login':
                unset($this->loggedIn[$actor]);

                return $this->signIn((string) $actor);
            default:
                return null; // php hooks, config, snapshots, mail.clear, assert: runner only
        }
    }

    private function flowRequest(string $name, string $method, string $uri, array $body, array $tests = []): array
    {
        return [
            'name' => $name,
            'request' => ['method' => $method, 'header' => [['key' => 'Content-Type', 'value' => 'application/json'], ['key' => 'X-Flow-Key', 'value' => '{{flow_key}}']],
                'url' => $this->url($uri), 'body' => ['mode' => 'raw', 'raw' => json_encode($body, JSON_UNESCAPED_SLASHES), 'options' => ['raw' => ['language' => 'json']]]],
            'event' => [$this->test($tests ?: ["pm.test('sandbox call ok', () => pm.expect(pm.response.code).to.be.below(300));"])],
        ];
    }

    private function assertions(array $step, bool $withStatus = true): array
    {
        $e = $step['expect'] ?? [];
        $js = ['let j = null; try { j = pm.response.json(); } catch (e) {}',
            'const at = (o, p) => p.split(".").reduce((v, k) => (v === undefined || v === null) ? undefined : v[k], o);'];
        if ($withStatus && isset($e['status'])) {
            $codes = implode(', ', array_map('intval', (array) $e['status']));
            $js[] = "pm.test('HTTP {$codes}', () => pm.expect(pm.response.code).to.be.oneOf([{$codes}]));";
        }
        foreach ((array) ($e['json'] ?? []) as $path => $exp) {
            if (str_contains((string) $path, '[') || str_contains((string) $path, '*')) {
                continue; // filters and wildcards: checked by flow:run
            }
            $p = json_encode((string) $path);
            if (! is_array($exp)) {
                $v = json_encode($this->convertValue($exp));
                $js[] = "pm.test({$p} + ' = ' + {$v}, () => pm.expect(String(at(j, {$p}))).to.eql(String({$v})));";
            } elseif (array_key_exists('exists', $exp)) {
                $js[] = 'pm.test('.$p." + ' exists', () => pm.expect(at(j, {$p})).to.".($exp['exists'] ? 'not.be.undefined' : 'be.undefined').');';
            } elseif (isset($exp['approx'])) {
                $js[] = "pm.test({$p} + ' ≈ {$exp['approx']}', () => pm.expect(Number(at(j, {$p}))).to.be.closeTo({$exp['approx']}, ".($exp['tol'] ?? 0.05).'));';
            } elseif (isset($exp['in'])) {
                $js[] = "pm.test({$p} + ' in list', () => pm.expect(".json_encode(array_map('strval', (array) $this->convertValue($exp['in']))).").to.include(String(at(j, {$p}))));";
            } elseif (isset($exp['count'])) {
                $js[] = "pm.test({$p} + ' count {$exp['count']}', () => pm.expect(at(j, {$p})).to.have.lengthOf({$exp['count']}));";
            }
        }
        foreach ((array) ($e['body_not_contains'] ?? []) as $needle) {
            $js[] = 'pm.test('.json_encode('body has no '.$needle).', () => pm.expect(pm.response.text().toLowerCase()).not.to.include('.json_encode(strtolower((string) $needle)).'));';
        }
        foreach ((array) ($step['capture'] ?? []) as $name => $source) {
            if (is_string($source) && ! str_contains($source, '[') && ! str_contains($source, '*')) {
                $js[] = "if (j) pm.collectionVariables.set('ref_".$this->var((string) $this->convertString((string) $name))."', at(j, ".json_encode($source).'));';
            } elseif (is_array($source) && isset($source['value'])) {
                $js[] = "pm.collectionVariables.set('ref_".$this->var((string) $name)."', ".json_encode($this->convertValue($source['value'])).');';
            }
        }

        return $js;
    }

    private function test(array $lines): array
    {
        return ['listen' => 'test', 'script' => ['type' => 'text/javascript', 'exec' => $lines]];
    }

    private function url(string $uri): array
    {
        $raw = '{{base_url}}/'.ltrim($uri, '/');
        $path = parse_url('http://x/'.ltrim($uri, '/'), PHP_URL_PATH) ?: '/';
        $query = parse_url('http://x/'.ltrim($uri, '/'), PHP_URL_QUERY);
        $url = ['raw' => $raw, 'host' => ['{{base_url}}'], 'path' => array_values(array_filter(explode('/', $path), fn ($p) => $p !== ''))];
        if ($query) {
            parse_str($query, $q);
            $url['query'] = array_map(fn ($k, $v) => ['key' => $k, 'value' => is_array($v) ? json_encode($v) : (string) $v], array_keys($q), $q);
        }

        return $url;
    }

    private function jsonBody(mixed $json): string
    {
        $encoded = json_encode($this->convertValue($json), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // whole-value variables keep their type in the request body ("{{ref_x}}" → {{ref_x}})
        return preg_replace('/"\{\{((?:ref|actor|var)_[a-z0-9_]+)\}\}"/', '{{$1}}', $encoded);
    }

    private function formData(array $fields, string $prefix = ''): array
    {
        $out = [];
        foreach ($fields as $k => $v) {
            $key = $prefix === '' ? (string) $k : "{$prefix}[{$k}]";
            if (is_string($v) && preg_match('/^\{\{\s*file:([^}|]+)\s*\}\}$/', $v, $m)) {
                $out[] = ['key' => $key, 'type' => 'file', 'src' => $this->filePath(trim($m[1]))];
            } elseif (is_array($v)) {
                $out = array_merge($out, $this->formData($v, $key));
            } else {
                $value = $this->convertValue($v);
                if (is_array($value)) {
                    // a dataset value that is a list or map ({{data:...}}): sent as form fields, as the runner does
                    $out = array_merge($out, $this->formData($value, $key));

                    continue;
                }
                $out[] = ['key' => $key, 'value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value, 'type' => 'text'];
            }
        }

        return $out;
    }

    private function filePath(string $name): string
    {
        $dir = base_path('tests/Fixtures/ProgramFlow/files');
        foreach (glob("{$dir}/{$name}.*") ?: [] as $f) {
            return 'tests/Fixtures/ProgramFlow/files/'.basename($f);
        }

        return "tests/Fixtures/ProgramFlow/files/{$name}.pdf";
    }

    /** A list to unroll now: a dataset path or a literal list (captured lists cannot be unrolled ahead of time). */
    private function staticList(mixed $each): ?array
    {
        if (is_array($each)) {
            return $each;
        }
        $expr = trim((string) $each, '{} ');
        if (str_starts_with($expr, 'data:')) {
            [$found, $v] = JsonPath::get($this->dataset, substr($expr, 5));

            return $found && is_array($v) ? $v : null;
        }

        return null;
    }

    private function convertValue(mixed $v): mixed
    {
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $x) {
                $out[is_string($k) ? $this->convertString($k) : $k] = $this->convertValue($x);
            }

            return $out;
        }

        return is_string($v) ? $this->convertString($v) : $v;
    }

    private function static(mixed $v): mixed
    {
        return $this->convertValue($v);
    }

    private function convertString(string $s): mixed
    {
        if (! str_contains($s, '{{')) {
            return $s;
        }
        if (preg_match('/^\{\{\s*([^{}]+?)\s*\}\}$/', $s, $m)) {
            $whole = $this->placeholder($m[1]);
            if (! is_string($whole)) {
                return $whole;
            }
        }

        return preg_replace_callback('/\{\{\s*([^{}]+?)\s*\}\}/', function ($m) {
            $v = $this->placeholder($m[1]);

            return is_array($v) ? json_encode($v) : (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v);
        }, $s);
    }

    private function placeholder(string $expr): mixed
    {
        $filter = null;
        if (str_contains($expr, '|')) {
            [$expr, $filter] = array_map('trim', explode('|', $expr, 2));
        }
        if (preg_match('/^D\s*[+-]?\s*\d*(\s+\d{1,2}:\d{2}(:\d{2})?)?$/i', $expr)) {
            $at = FlowClock::resolve($expr);
            $format = $filter ?? (preg_match('/\d{1,2}:\d{2}/', $expr) ? 'datetime' : 'date');

            return match ($format) {
                'date' => $at->format('Y-m-d'), 'datetime' => $at->format('Y-m-d H:i:s'), 'iso' => $at->toIso8601String(),
                'time' => $at->format('H:i'), 'dmy' => $at->format('d/m/Y'), 'long' => $at->format('j M Y'), 'ts' => $at->getTimestamp(),
                default => $at->format($format),
            };
        }
        if ($expr === 'now') {
            return '{{$isoTimestamp}}';
        }
        if ($expr === 'run') {
            return '{{run_id}}';
        }
        if ($expr === 'uniq') {
            return '{{$timestamp}}';
        }
        if ($expr === 'item' || str_starts_with($expr, 'item.')) {
            $v = $expr === 'item' ? $this->item : JsonPath::get($this->item, substr($expr, 5))[1];

            return $this->applyFilter($v, $filter);
        }
        [$kind, $arg] = array_pad(array_map('trim', explode(':', $expr, 2)), 2, '');
        $arg = preg_replace_callback('/\[(item(?:\.[\w.-]+)?)\]/', fn ($m) => (string) $this->placeholder($m[1]), $arg);

        return match ($kind) {
            'ref', 'ref?' => '{{ref_'.$this->var($arg).'}}',
            'var' => '{{var_'.$this->var($arg).'}}',
            'data' => $this->applyFilter($this->convertValue(JsonPath::get($this->dataset, $arg)[1]), $filter),
            'actor' => $this->actorValue($arg),
            'file', 'filepath' => $this->filePath($arg),
            'env' => (string) env($arg),
            default => '{{'.$expr.'}}',
        };
    }

    private function actorValue(string $arg): mixed
    {
        [$key, $field] = array_pad(explode('.', $arg, 2), 2, 'id');
        $def = $this->dataset['accounts'][$key] ?? [];
        if ($field === 'token') {
            return '{{token_'.$this->var($key).'}}';
        }
        if ($field !== 'id' && array_key_exists($field, $def)) {
            return $def[$field];
        }
        if ($field === 'password') {
            return $this->dataset['password'];
        }

        return '{{actor_'.$this->var($key).'_'.$field.'}}';
    }

    private function applyFilter(mixed $v, ?string $filter): mixed
    {
        return match ($filter) {
            'int' => (int) $v, 'float' => (float) $v, 'string' => (string) $v, 'json' => json_encode($v),
            'upper' => strtoupper((string) $v), 'lower' => strtolower((string) $v), 'count' => is_countable($v) ? count($v) : 0,
            default => $v,
        };
    }

    private function var(string $name): string
    {
        return strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '_', $name), '_'));
    }
}
