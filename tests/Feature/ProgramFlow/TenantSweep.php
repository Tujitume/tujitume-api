<?php

namespace Tests\Feature\ProgramFlow;

use Illuminate\Support\Facades\Cache;
use Tests\Flow\Runner\Context;
use Tests\Flow\Runner\FlowResponse;
use Tests\Flow\Support\Refs;

/**
 * Calls every signed-in route of the program and commercial modules as the second organization's PO (po_other) with the
 * ids of the first organization's data (from the golden path's refs). Nothing may succeed and nothing may crash: a
 * 2xx is a tenant hole unless the route is reviewed in CROSS_TENANT_OK, a 5xx is a crash. Every 2xx body is also searched
 * for the first organization's applicants (emails, business names): those may never reach another organization.
 * Reads run first, then writes, then deletes, so a hole in a write cannot hide the reads.
 * A route listed in KNOWN is a logged finding: it is reported but does not fail the suite (like a KNOWN step).
 */
final class TenantSweep
{
    /** Routes any signed-in user may read with another organization's ids, and why. A new 2xx fails until reviewed here. */
    public const CROSS_TENANT_OK = [
        'GET api/v1/programs/rounds/{round}/my-applications' => 'the caller\'s own assigned applications in that round (empty for po_other)',
    ];

    /** Holes and crashes already logged in docs/qa/findings/S14_cross_cutting.md. Remove a line once its finding is fixed. */
    public const KNOWN = [
        'GET api/v1/programs/rounds/{round}/applications/active' => 'F-1402',
        'GET api/v1/programs/rounds/{round}/applications/advanced' => 'F-1402',
        'GET api/v1/programs/rounds/{round}/applications/not_selected' => 'F-1402',
        'GET api/v1/programs/visibility/{program_id}' => 'F-001',
        'GET api/v1/programs/milestones/{milestone}/suppliers' => 'F-1404',
        // empty methods that answer 200 and do nothing, or methods that do not exist / bind the wrong parameter (500)
        'GET api/v1/programs/milestones/{milestone}/disbursements' => 'F-1405',
        'POST api/v1/programs/milestones/{milestone}/disbursements' => 'F-1405',
        'GET api/v1/programs/milestones/{milestone}/disbursements/{disbursement}' => 'F-1405',
        'PUT api/v1/programs/milestones/{milestone}/disbursements/{disbursement}' => 'F-1405',
        'PATCH api/v1/programs/milestones/{milestone}/disbursements/{disbursement}' => 'F-1405',
        'DELETE api/v1/programs/milestones/{milestone}/disbursements/{disbursement}' => 'F-1405',
        'GET api/v1/programs/milestones/{milestone}/verifications/{verification}' => 'F-1405',
        'PUT api/v1/programs/milestones/{milestone}/verifications/{verification}' => 'F-1405',
        'PATCH api/v1/programs/milestones/{milestone}/verifications/{verification}' => 'F-1405',
        'DELETE api/v1/programs/milestones/{milestone}/verifications/{verification}' => 'F-1405',
        'GET api/v1/programs/milestones/{milestone}/deal-room/{deal_room}' => 'F-1405',
        'PUT api/v1/programs/milestones/{milestone}/deal-room/{deal_room}' => 'F-1405',
        'PATCH api/v1/programs/milestones/{milestone}/deal-room/{deal_room}' => 'F-1405',
        'DELETE api/v1/programs/milestones/{milestone}/deal-room/{deal_room}' => 'F-1405',
        'GET api/v1/programs/rounds/{round}/questions/{question}' => 'F-1405',
        'PUT api/v1/programs/rounds/{round}/questions/{question}' => 'F-1405',
        'PATCH api/v1/programs/rounds/{round}/questions/{question}' => 'F-1405',
        'DELETE api/v1/programs/rounds/{round}/questions/{question}' => 'F-1405',
        'GET api/v1/programs/rounds/{round}/reviewers/{reviewer}' => 'F-1405',
        'PUT api/v1/programs/rounds/{round}/reviewers/{reviewer}' => 'F-1405',
        'PATCH api/v1/programs/rounds/{round}/reviewers/{reviewer}' => 'F-1405',
        'PUT api/v1/programs/{program}/rounds/{round}' => 'F-1405',
        'PATCH api/v1/programs/{program}/rounds/{round}' => 'F-1405',
        'DELETE api/v1/programs/{program}/rounds/{round}' => 'F-1405',
        // a refused request answered as a crash
        'POST api/v1/programs/applications/{application}/planning-mode' => 'F-1406',
        'PATCH api/v1/programs/milestones/templates/{milestone_id}' => 'F-1406',
    ];

    /** Route parameter → the ref of the first organization's record to put there. */
    private const PARAM_REFS = [
        'program' => 'program.id', 'program_id' => 'program.id', 'id' => 'program.id',
        'app' => 'app.APP-001.id', 'application' => 'app.APP-001.id', 'application_id' => 'app.APP-001.id',
        'uid' => 'app.APP-001.uid',
        'round' => 'round.R2.id', 'round_id' => 'round.R2.id',
        'milestone' => 'ms.APP-001.M1.id', 'milestone_id' => 'ms.APP-001.M1.id',
        'checkpoint' => 'cp.CP1.id', 'submission' => 'sub.CP1.id', 'visit' => 'visit.id',
        'completion' => 'completion.M1.id', 'verification' => 'ver.M1.mprv.id', 'disbursement' => 'disb.M1.id',
        'document' => 'doc.APP-001.pitch_deck.id', 'document_id' => 'doc.APP-001.pitch_deck.id',
        'finding' => 'finding.traction.id', 'order' => 'order.rev_c.id', 'payment' => 'pay.revc.ref1',
        'question' => 'question.R2.Q-R2-01.id', 'question_id' => 'question.R2.Q-R2-01.id',
        'supplier' => 'supplier.S1.id', 'supplierId' => 'supplier.S1.id',
        'wallet' => 'program.wallet.id', 'invoice' => 'invoice.first.id',
    ];

    /**
     * @return array{violations: string[], leaks: string[], known: string[], calls: int, refused: array<int,int>}
     */
    public static function run(string $actor = 'po_other'): array
    {
        $ctx = new Context(FlowSuite::spec()->dataset);
        $token = $ctx->actors->token($actor);
        $markers = self::markers($ctx->dataset);

        $routes = array_values(array_filter(RouteMatrix::routes(), fn ($r) => $r['kind'] === 'user' && str_contains($r['uri'], '{')));
        $order = ['GET' => 0, 'POST' => 1, 'PUT' => 1, 'PATCH' => 1, 'DELETE' => 2];
        usort($routes, fn ($a, $b) => [$order[$a['method']] ?? 1, $a['uri']] <=> [$order[$b['method']] ?? 1, $b['uri']]);

        $violations = [];
        $leaks = [];
        $known = [];
        $refused = [];
        $i = 0;
        foreach ($routes as $r) {
            [$uri, $filled] = self::uri($r['route']);
            if (! $filled) {
                continue; // no parameter of this route points at the first organization's data
            }
            $i++;
            $options = ['token' => $token, 'ip' => '10.77.'.intdiv($i, 250).'.'.($i % 250 + 1)];
            if ($r['method'] !== 'GET') {
                $options['json'] = [];
            }
            Cache::store('flow_limiter')->flush(); // one account calls every route: without this most answers are 429
            $res = $ctx->http->send($r['method'], $uri, $options);
            $refused[$res->status] = ($refused[$res->status] ?? 0) + 1;

            $problems = [];
            if ($res->status >= 500) {
                $problems[] = "{$r['key']} → {$res->status} (crash) — ".$res->summary(160);
            } elseif ($res->status >= 200 && $res->status < 300 && ! isset(self::CROSS_TENANT_OK[$r['key']])) {
                $problems[] = "{$r['key']} → {$res->status} as {$actor} with the first organization's ids ({$uri}) — ".$res->summary(160);
            }
            if ($res->status < 300 && ($hit = self::leak($res, $markers))) {
                $problems[] = "{$r['key']} ({$uri}) shows {$hit}";
            }
            if (isset(self::KNOWN[$r['key']])) {
                foreach ($problems as $p) {
                    $known[] = self::KNOWN[$r['key']].': '.$p;
                }
            } else {
                foreach ($problems as $p) {
                    str_contains($p, ' shows "') ? $leaks[] = $p : $violations[] = $p;
                }
            }
        }

        return ['violations' => $violations, 'leaks' => $leaks, 'known' => $known, 'calls' => $i, 'refused' => $refused];
    }

    /** Routes without an id: the other organization's own lists must not contain the first organization's applicants. */
    public static function lists(string $actor = 'po_other'): array
    {
        $ctx = new Context(FlowSuite::spec()->dataset);
        $token = $ctx->actors->token($actor);
        $markers = self::markers($ctx->dataset);
        $leaks = [];
        $i = 0;
        foreach (RouteMatrix::routes() as $r) {
            if ($r['kind'] !== 'user' || $r['method'] !== 'GET' || str_contains($r['uri'], '{')) {
                continue;
            }
            $i++;
            Cache::store('flow_limiter')->flush();
            $res = $ctx->http->send('GET', '/'.ltrim($r['uri'], '/'), ['token' => $token, 'ip' => '10.78.'.intdiv($i, 250).'.'.($i % 250 + 1)]);
            if ($res->status >= 500) {
                $leaks[] = "{$r['key']} → {$res->status} (crash) — ".$res->summary(160);
            } elseif ($res->status < 300 && ($hit = self::leak($res, $markers))) {
                $leaks[] = "{$r['key']} shows {$hit}";
            }
        }

        return $leaks;
    }

    /** [uri, whether at least one parameter got a ref of the first organization] */
    private static function uri(\Illuminate\Routing\Route $route): array
    {
        $filled = false;
        $default = RouteMatrix::uri($route);
        $parts = explode('/', ltrim($default, '/'));
        $template = explode('/', ltrim($route->uri(), '/'));
        foreach ($template as $k => $segment) {
            if (preg_match('/^\{(\w+)\??\}$/', $segment, $m) && isset(self::PARAM_REFS[$m[1]]) && Refs::has(self::PARAM_REFS[$m[1]])) {
                $parts[$k] = rawurlencode((string) Refs::get(self::PARAM_REFS[$m[1]]));
                $filled = true;
            }
        }

        return ['/'.implode('/', $parts), $filled];
    }

    /** Applicant emails and business names of the first organization's program. */
    private static function markers(array $dataset): array
    {
        $m = [];
        foreach ((array) ($dataset['applicants'] ?? []) as $a) {
            if (! empty($a['business'])) {
                $m[] = (string) $a['business'];
            }
            if (! empty($a['account']) && ! empty($dataset['accounts'][$a['account']]['email'])) {
                $m[] = (string) $dataset['accounts'][$a['account']]['email'];
            }
        }

        return $m;
    }

    private static function leak(FlowResponse $res, array $markers): ?string
    {
        foreach ($markers as $marker) {
            if (stripos($res->body, $marker) !== false || stripos($res->body, json_encode($marker)) !== false) {
                return '"'.$marker.'"';
            }
        }

        return null;
    }
}
