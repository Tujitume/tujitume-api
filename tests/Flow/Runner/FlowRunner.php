<?php

namespace Tests\Flow\Runner;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Flow\Support\FlowClock;
use Tests\Flow\Support\LiprSimulator;
use Tests\Flow\Support\LiprStub;
use Tests\Flow\Support\MailRecorder;
use Tests\Flow\Support\Refs;
use Tests\Flow\Support\SandboxConfig;
use Tests\Flow\Support\Snapshots;
use Throwable;

/**
 * Executes the flow spec step by step through the real HTTP endpoints and reports PASS / FAIL / BLOCKED /
 * NOT-APPLICABLE with expected-vs-actual for every failure.
 */
final class FlowRunner
{
    public RunReport $report;

    private Placeholders $ph;

    public function __construct(public Spec $spec, public Context $ctx)
    {
        $this->ph = new Placeholders($ctx);
        $this->report = new RunReport($ctx->runId, $ctx->options);
    }

    public function run(): RunReport
    {
        $opts = $this->ctx->options;
        $from = isset($opts['from']) ? $this->spec->position($opts['from']) : 0;
        $to = isset($opts['to']) ? $this->spec->position($opts['to']) : count($this->spec->stages) - 1;

        foreach ($this->spec->stages as $i => $stage) {
            if ($i < $from || $i > $to) {
                continue;
            }
            if (! $this->appliesToVariant($stage)) {
                continue;
            }
            $this->ctx->say('');
            $this->ctx->say("== {$stage['stage']} · {$stage['title']}");
            $started = microtime(true);
            foreach ($stage['steps'] as $step) {
                $this->runStep($step, $stage['stage']);
                if (($opts['fail_fast'] ?? false) && $this->report->hasUnexpectedFailure()) {
                    $this->report->stageTime($stage['stage'], microtime(true) - $started);
                    $this->ctx->say('Stopped (--fail-fast).');

                    return $this->report->finish();
                }
            }
            $this->report->stageTime($stage['stage'], microtime(true) - $started);
            if ($opts['snapshot'] ?? false) {
                $t = microtime(true);
                Snapshots::save($stage['stage']);
                $this->ctx->say(sprintf('   snapshot %s saved (%.1fs)', $stage['stage'], microtime(true) - $t));
            }
        }

        return $this->report->finish();
    }

    private function appliesToVariant(array $node): bool
    {
        if (empty($node['variants'])) {
            return true;
        }

        return in_array($this->ctx->options['variant'] ?? 'ai_assisted', (array) $node['variants'], true);
    }

    public function runStep(array $step, string $stage, string $prefix = ''): void
    {
        $id = $prefix.($step['id'] ?? '?');
        if (! empty($this->ctx->options['only']) && ! $this->selected($id)) {
            return;
        }
        if (! $this->appliesToVariant($step)) {
            return;
        }

        if (isset($step['each'])) {
            $this->runLoop($step, $stage, $id);

            return;
        }

        $result = new StepResult($id, $step['title'] ?? '', $stage);
        $result->actor = isset($step['actor']) ? (string) $step['actor'] : null;
        $result->finding = $step['finding'] ?? null;
        $result->ui = $step['ui'] ?? null;

        if (($step['status'] ?? null) === 'NOT-APPLICABLE') {
            $result->result = 'NOT-APPLICABLE';
            $result->notes[] = $step['reason'] ?? '';
            $this->report->add($result);
            $this->ctx->say($result->line());

            return;
        }

        $started = microtime(true);
        try {
            $this->prepare($step);
            $actor = isset($step['actor']) ? (string) $this->ph->resolve($step['actor']) : null;
            $result->actor = $actor;
            $response = null;
            $out = [];

            if (isset($step['request'])) {
                $response = $this->request($step['request'], $actor);
                $result->request = strtoupper($step['request']['method'] ?? 'GET').' '.$this->shortUri($response->uri);
                $result->status = $response->status;
                $result->responseSummary = $response->summary();
            }
            if (isset($step['do'])) {
                $out = $this->action($step, $actor);
                $result->request ??= 'do: '.$step['do'];
            }

            $failures = $this->evaluate($step['expect'] ?? [], $response, $out);
            if ($failures === []) {
                $failures = $this->capture($step['capture'] ?? [], $response, $out);
            } else {
                // still capture what we can, so later steps are not all BLOCKED by one wrong assertion
                $this->capture($step['capture'] ?? [], $response, $out, true);
            }
            foreach ((array) ($step['vars'] ?? []) as $name => $path) {
                $this->ph->vars[$name] = $this->pick($path, $response, $out);
            }
            $result->failures = $failures;
            $result->result = $failures === [] ? 'PASS' : 'FAIL';
            if ($response && $result->result === 'FAIL') {
                $result->responseBody = mb_substr($response->body, 0, 4000);
            }
        } catch (MissingValue $e) {
            $result->result = 'BLOCKED';
            $result->failures = [$e->getMessage()];
        } catch (Throwable $e) {
            $result->result = 'FAIL';
            $result->failures = ['runner error: '.get_class($e).': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine()];
        }
        $result->ms = (int) round((microtime(true) - $started) * 1000);
        if ($result->finding && $result->result === 'PASS') {
            $result->notes[] = "known finding {$result->finding} did not reproduce: check whether it was fixed";
        }
        $this->report->add($result);
        $this->ctx->say($result->line());
        if (getenv('FLOW_MEM')) {
            $this->ctx->say(sprintf('        mem %.1f MB (peak %.1f MB)', memory_get_usage() / 1048576, memory_get_peak_usage() / 1048576));
        }
        if (($this->ctx->options['verbose'] ?? false) && $result->result !== 'PASS') {
            foreach ($result->failures as $f) {
                $this->ctx->say('        - '.$f);
            }
            if ($result->responseSummary) {
                $this->ctx->say('        response: '.$result->responseSummary);
            }
        }

        // A frozen clock still moves a little between steps, so created_at keeps the real order
        FlowClock::tick(2);
    }

    private function runLoop(array $step, string $stage, string $id): void
    {
        $source = $this->ph->resolve(is_string($step['each']) && ! str_contains($step['each'], '{{') ? '{{'.$step['each'].'}}' : $step['each']);
        $items = [];
        foreach ((array) $source as $key => $item) {
            $item = is_array($item) ? $item : ['value' => $item];
            if (is_string($key)) {
                $item['key'] ??= $key;
            }
            if (isset($step['where']) && Matcher::check($item, $step['where']) !== null) {
                continue;
            }
            $items[] = $item;
        }
        $saved = $this->ph->item;
        foreach ($items as $n => $item) {
            $this->ph->item = $item;
            $label = (string) ($item['ref'] ?? $item['key'] ?? $item['value'] ?? $item['id'] ?? $item['n'] ?? $item['name'] ?? ($n + 1));
            $templateSteps = $step['steps'] ?? [array_diff_key($step, array_flip(['each', 'where', 'steps']))];
            foreach ($templateSteps as $i => $sub) {
                $sub['id'] = isset($step['steps']) ? ($sub['id'] ?? (string) ($i + 1)) : '';
                $sub['title'] = $this->ph->resolve($sub['title'] ?? $step['title'] ?? '');
                $subPrefix = $id.'['.$label.']'.($sub['id'] !== '' ? '.' : '');
                $this->runStep($sub, $stage, $subPrefix);
            }
        }
        $this->ph->item = $saved;
    }

    private function selected(string $id): bool
    {
        foreach ((array) $this->ctx->options['only'] as $prefix) {
            if (str_starts_with($id, $prefix) || str_starts_with($prefix, explode('[', $id)[0])) {
                return true;
            }
        }

        return false;
    }

    /** Clock, rate limits and per-step marks. */
    private function prepare(array $step): void
    {
        if (isset($step['at'])) {
            $before = FlowClock::current();
            $at = FlowClock::resolve((string) $this->ph->resolve($step['at']));
            if (! $before || $at->greaterThan($before) || ($step['clock_back'] ?? false)) {
                FlowClock::set($at);
                $this->ctx->actors->clockMoved();
            }
        }
        if (isset($step['advance'])) {
            FlowClock::advance((string) $step['advance']);
            $this->ctx->actors->clockMoved();
        }
        if (! ($step['keep_rate_limits'] ?? false)) {
            try {
                Cache::store('flow_limiter')->flush();
            } catch (Throwable) {
            }
        }
        $this->ctx->mailMark = count(MailRecorder::$sent);
        $this->ctx->liprMark = LiprStub::count();
    }

    private function request(array $req, ?string $actor): FlowResponse
    {
        $req = $this->ph->resolve($req);
        $options = array_intersect_key($req, array_flip(['json', 'multipart', 'form', 'query', 'headers', 'raw_multipart', 'accept', 'ip']));
        $jar = null;
        if ($actor !== null && $actor !== 'guest') {
            if ($this->ctx->actors->isStaff($actor)) {
                $this->ctx->actors->staffSession($actor);
                $jar = $actor;
            } elseif (! ($req['no_auth'] ?? false)) {
                $options['token'] = $req['token'] ?? $this->ctx->actors->token($actor);
            }
        }
        $response = $this->ctx->http->send($req['method'] ?? 'GET', (string) $req['uri'], $options, $jar);
        if ($response->status === 401 && $actor && $actor !== 'guest' && ! $this->ctx->actors->isStaff($actor) && ! isset($req['token']) && ! ($req['no_auth'] ?? false)) {
            // token idled out: sign in again once
            $this->ctx->actors->forget($actor);
            $options['token'] = $this->ctx->actors->token($actor);
            $response = $this->ctx->http->send($req['method'] ?? 'GET', (string) $req['uri'], $options, $jar);
        }

        return $response;
    }

    /** Non-HTTP actions: clock, artisan, LIPR callbacks, PHP hooks, config, snapshots. */
    private function action(array $step, ?string $actor): array
    {
        $args = $this->ph->resolve(array_diff_key($step, array_flip(['id', 'title', 'ui', 'doc', 'expect', 'capture', 'do', 'actor', 'finding', 'vars', 'at', 'advance', 'variants'])));

        switch ($step['do']) {
            case 'clock.set':
                $at = FlowClock::set(FlowClock::resolve((string) $args['to']));
                $this->ctx->actors->clockMoved();

                return ['now' => $at->toIso8601String()];
            case 'clock.advance':
                $at = FlowClock::advance((string) $args['by']);
                $this->ctx->actors->clockMoved();

                return ['now' => $at->toIso8601String()];
            case 'artisan':
                $code = Artisan::call((string) $args['command'], (array) ($args['args'] ?? []));

                return ['exit_code' => $code, 'output' => Artisan::output()];
            case 'lipr.callback':
                return app(LiprSimulator::class)->fromStep($args, $this->ctx);
            case 'php':
                [$class, $method] = explode('::', (string) $args['call']);

                return (array) app($class)->{$method}($this->ctx, (array) ($args['args'] ?? []), $this->ph);
            case 'login':
                $this->ctx->actors->forget($actor);

                return ['token' => $this->ctx->actors->token((string) $actor)];
            case 'config':
                SandboxConfig::merge((array) $args['set']);

                return ['config' => SandboxConfig::all()];
            case 'mail.clear':
                MailRecorder::clear();

                return [];
            case 'snapshot':
                Snapshots::save((string) $args['name']);

                return ['snapshot' => $args['name']];
            case 'assert':
                return [];
            default:
                throw new \InvalidArgumentException("unknown action do: {$step['do']}");
        }
    }

    private function evaluate(array $expect, ?FlowResponse $res, array $out): array
    {
        $expect = $this->ph->resolve($expect);
        $f = [];
        if (array_key_exists('status', $expect)) {
            if (! $res) {
                $f[] = 'status expected but no request was made';
            } elseif (! collect((array) $expect['status'])->contains(fn ($s) => (int) $s === $res->status)) {
                $f[] = 'HTTP status: expected '.implode('|', (array) $expect['status']).", got {$res->status} — ".$res->summary(300);
            }
        }
        foreach ((array) ($expect['json'] ?? []) as $path => $exp) {
            [$found, $value] = JsonPath::get($res?->json, (string) $path);
            if ($reason = Matcher::check($value, $exp, $found)) {
                $f[] = "json {$path}: {$reason}";
            }
        }
        foreach ((array) ($expect['json_absent'] ?? []) as $path) {
            [$found, $value] = JsonPath::get($res?->json, (string) $path);
            if ($found) {
                $f[] = "json {$path}: should be absent, got ".Matcher::show($value);
            }
        }
        if (! empty($expect['lacks_keys'])) {
            if ($reason = Matcher::check($res?->json, ['lacks_keys' => (array) $expect['lacks_keys']])) {
                $f[] = "response {$reason}";
            }
        }
        foreach ((array) ($expect['body_not_contains'] ?? []) as $needle) {
            if ($res && stripos($res->body, (string) $needle) !== false) {
                $f[] = 'response body must not contain "'.$needle.'"';
            }
        }
        foreach ((array) ($expect['body_contains'] ?? []) as $needle) {
            if (! $res || stripos($res->body, (string) $needle) === false) {
                $f[] = 'response body should contain "'.$needle.'"';
            }
        }
        foreach ((array) ($expect['headers'] ?? []) as $name => $exp) {
            if ($reason = Matcher::check($res?->header((string) $name), $exp, $res?->header((string) $name) !== null)) {
                $f[] = "header {$name}: {$reason}";
            }
        }
        foreach ((array) ($expect['out'] ?? []) as $path => $exp) {
            [$found, $value] = JsonPath::get($out, (string) $path);
            if ($reason = Matcher::check($value, $exp, $found)) {
                $f[] = "result {$path}: {$reason}";
            }
        }
        foreach ((array) ($expect['db'] ?? []) as $i => $check) {
            $f = array_merge($f, $this->checkDb($check, $i));
        }
        $f = array_merge($f, $this->checkMail($expect));

        return $f;
    }

    private function checkDb(array $check, int $i): array
    {
        $table = (string) $check['table'];
        $label = "db {$table}".(isset($check['label']) ? " ({$check['label']})" : '');
        try {
            $q = DB::table($table);
            foreach ((array) ($check['where'] ?? []) as $col => $val) {
                if (is_array($val) && Matcher::isOps($val)) {
                    if (isset($val['in'])) {
                        $q->whereIn($col, (array) $val['in']);
                    } elseif (array_key_exists('ne', $val)) {
                        $q->where($col, '!=', $val['ne']);
                    } elseif (isset($val['contains'])) {
                        $q->where($col, 'like', '%'.$val['contains'].'%');
                    } elseif (isset($val['gte'])) {
                        $q->where($col, '>=', $val['gte']);
                    } elseif (array_key_exists('exists', $val)) {
                        $val['exists'] ? $q->whereNotNull($col) : $q->whereNull($col);
                    }
                } elseif ($val === null) {
                    $q->whereNull($col);
                } else {
                    $q->where($col, $val);
                }
            }
            $rows = array_map(fn ($r) => (array) $r, $q->orderBy($check['order_by'] ?? 'id')->get()->all());
        } catch (Throwable $e) {
            return ["{$label}: query failed: ".$e->getMessage()];
        }
        $f = [];
        if (array_key_exists('count', $check) && ($reason = Matcher::check(count($rows), $check['count']))) {
            $f[] = "{$label} row count: {$reason}";
        }
        if (isset($check['has'])) {
            if ($rows === []) {
                $f[] = "{$label}: no row where ".json_encode($check['where'] ?? []);
            } elseif ($reason = Matcher::check($check['last'] ?? false ? end($rows) : $rows[0], $check['has'])) {
                $f[] = "{$label}: {$reason}";
            }
        }
        if (isset($check['each'])) {
            foreach ($rows as $n => $row) {
                if ($reason = Matcher::check($row, $check['each'])) {
                    $f[] = "{$label} row {$n}: {$reason}";
                    break;
                }
            }
        }
        if (isset($check['sum'])) {
            $sum = array_sum(array_map(fn ($r) => (float) ($r[$check['sum']['column']] ?? 0), $rows));
            if ($reason = Matcher::check($sum, array_diff_key($check['sum'], ['column' => 1]))) {
                $f[] = "{$label} sum({$check['sum']['column']}): {$reason}";
            }
        }
        if (isset($check['column_values'])) {
            $col = $check['column_values']['column'];
            $values = array_map(fn ($r) => $r[$col] ?? null, $rows);
            if ($reason = Matcher::check($values, array_diff_key($check['column_values'], ['column' => 1]))) {
                $f[] = "{$label} values of {$col}: {$reason}";
            }
        }

        return $f;
    }

    private function checkMail(array $expect): array
    {
        $sent = array_slice(MailRecorder::$sent, $this->ctx->mailMark);
        $f = [];
        foreach ((array) ($expect['mail'] ?? []) as $want) {
            // any: true → search every mail of the run (e.g. check an invitation sent by an earlier loop)
            $pool = ($want['any'] ?? false) ? MailRecorder::all() : $sent;
            $matching = array_values(array_filter($pool, function ($m) use ($want) {
                if (isset($want['to']) && ! in_array(strtolower((string) $want['to']), $m['to'], true)) {
                    return false;
                }
                foreach (['subject', 'text'] as $field) {
                    if (isset($want[$field]) && Matcher::check($m[$field], is_array($want[$field]) ? $want[$field] : ['contains_ci' => $want[$field]]) !== null) {
                        return false;
                    }
                }
                if (isset($want['link']) && ! collect($m['links'])->contains(fn ($l) => str_contains($l, (string) $want['link']))) {
                    return false;
                }

                return true;
            }));
            $count = $want['count'] ?? ['gte' => 1];
            if ($reason = Matcher::check(count($matching), is_array($count) ? $count : (int) $count)) {
                $f[] = 'mail '.json_encode(array_intersect_key($want, array_flip(['to', 'subject', 'text', 'link']))).": {$reason}; sent this step: "
                    .json_encode(array_map(fn ($m) => ['to' => $m['to'], 'subject' => $m['subject']], $sent));
            }
        }
        if (array_key_exists('mail_count', $expect) && ($reason = Matcher::check(count($sent), $expect['mail_count']))) {
            $f[] = "mail count: {$reason}";
        }
        foreach ((array) ($expect['no_mail_to'] ?? []) as $to) {
            if (collect($sent)->contains(fn ($m) => in_array(strtolower((string) $to), $m['to'], true))) {
                $f[] = "no mail expected to {$to}, but one was sent";
            }
        }

        return $f;
    }

    private function capture(array $capture, ?FlowResponse $res, array $out, bool $quiet = false): array
    {
        $f = [];
        foreach ($capture as $name => $source) {
            $name = (string) $this->ph->resolve($name);
            try {
                $value = $this->pick($source, $res, $out);
            } catch (MissingValue $e) {
                if (! $quiet) {
                    $f[] = "capture {$name}: ".$e->getMessage();
                }

                continue;
            }
            if ($value === null) {
                if (! $quiet) {
                    $f[] = "capture {$name}: nothing at ".json_encode($source);
                }

                continue;
            }
            Refs::set($name, $value);
        }

        return $f;
    }

    private function pick(mixed $source, ?FlowResponse $res, array $out): mixed
    {
        $source = $this->ph->resolve($source);
        if (is_string($source)) {
            [$found, $value] = JsonPath::get($res?->json, $source);

            return $found ? $value : throw new MissingValue("response has no {$source}");
        }
        // Any source can be narrowed with a regex: {path: data.share_url, regex: '~/proposal/(\w+)~'} → group 1
        if (isset($source['regex'])) {
            $regex = $source['regex'];
            unset($source['regex']);
            $value = $this->pick(isset($source['path']) && count($source) === 1 ? $source['path'] : $source, $res, $out);
            $subject = is_array($value) ? json_encode($value, JSON_UNESCAPED_SLASHES) : (string) $value;
            if (! preg_match($regex, $subject, $m)) {
                throw new MissingValue("nothing matches {$regex} in ".mb_strimwidth($subject, 0, 200, '…'));
            }

            return $m[1] ?? $m[0];
        }
        if (isset($source['path'])) {
            [$found, $value] = JsonPath::get($res?->json, (string) $source['path']);

            return $found ? $value : throw new MissingValue("response has no {$source['path']}");
        }
        if (isset($source['mail'])) {
            // {mail: {to: po@hff.test, subject: "Set your password", link: "organization-invitations", any: true}} → the link (or the text)
            $want = (array) $source['mail'];
            $pool = ($want['any'] ?? false) ? MailRecorder::all() : array_slice(MailRecorder::$sent, $this->ctx->mailMark);
            foreach (array_reverse($pool) as $m) {
                if (isset($want['to']) && ! in_array(strtolower((string) $want['to']), (array) ($m['to'] ?? []), true)) {
                    continue;
                }
                if (isset($want['subject']) && stripos((string) ($m['subject'] ?? ''), (string) $want['subject']) === false) {
                    continue;
                }
                if (isset($want['link'])) {
                    foreach ((array) ($m['links'] ?? []) as $link) {
                        if (str_contains($link, (string) $want['link'])) {
                            return $link;
                        }
                    }

                    continue;
                }

                return $m['text'] ?? '';
            }
            throw new MissingValue('no mail matching '.json_encode($want));
        }
        if (isset($source['value'])) {
            return $source['value'];
        }
        if (isset($source['out'])) {
            [$found, $value] = JsonPath::get($out, (string) $source['out']);

            return $found ? $value : throw new MissingValue("action result has no {$source['out']}");
        }
        if (isset($source['header'])) {
            return $res?->header((string) $source['header']);
        }
        if (isset($source['lipr'])) {
            $requests = array_slice(LiprStub::requests(), $this->ctx->liprMark);
            $last = end($requests);

            return $last ? ($last[$source['lipr'] === 'last' ? 'reference' : $source['lipr']] ?? null) : throw new MissingValue('no LIPR request in this step');
        }
        if (isset($source['db'])) {
            $db = $source['db'];
            $q = DB::table($db['table']);
            foreach ((array) ($db['where'] ?? []) as $col => $val) {
                $val === null ? $q->whereNull($col) : $q->where($col, $val);
            }
            $q->orderBy($db['order_by'] ?? 'id', $db['direction'] ?? 'desc');
            if (($db['all'] ?? false)) {
                return $q->pluck($db['column'])->all();
            }

            return $q->value($db['column']);
        }

        throw new MissingValue('unknown capture source '.json_encode($source));
    }

    private function shortUri(string $uri): string
    {
        $path = parse_url($uri, PHP_URL_PATH) ?: $uri;
        $query = parse_url($uri, PHP_URL_QUERY);

        return $path.($query ? '?'.mb_strimwidth($query, 0, 60, '…') : '');
    }
}
