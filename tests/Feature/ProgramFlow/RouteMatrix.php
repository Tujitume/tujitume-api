<?php

namespace Tests\Feature\ProgramFlow;

use Illuminate\Routing\Route;
use Tests\Flow\Runner\AppFactory;
use Tests\Flow\Runner\HttpClient;

/**
 * The routes of the program, milestone-verification and commercial modules, read from the router, and what each one
 * must answer a caller who is not signed in. Used by PermissionMatrixTest (and the route coverage table).
 */
final class RouteMatrix
{
    /**
     * Routes that answer without a login, and why that is safe. A new public route fails PermissionMatrixTest until it
     * is reviewed and listed here.
     */
    public const PUBLIC = [
        'GET api/v1/home/programs' => 'public program listing (discover page): published, visible programs only',
        'GET api/v1/program/get_program/{id}' => 'program page for applicants: drafts answer 404 (see F-002 for what else it returns)',
        'GET api/v1/program/disbursements/{disbursement}/supplier-confirm' => 'supplier receipt link: needs the sha256 token mailed to the supplier',
        'GET api/v1/program/reject-invitation/{email}' => 'reviewer invitation decline link: signed URL (ValidateSignature)',
        'POST api/v1/programs/{program}/applications' => 'guest application form: open programs only, throttled',
        'GET api/v1/public/applications/track/{uid}' => 'application tracking by unguessable uid, throttled',
        'GET api/v1/public/commercial/files/{type}/{id}' => 'proposal / invoice PDF: the controller checks the URL signature',
        'GET api/v1/public/commercial/intake-config' => 'public request-a-proposal form settings',
        'GET api/v1/public/commercial/proposals/{token}' => 'proposal shared by a 32+ character token',
        'POST api/v1/public/commercial/proposals/{token}/accept' => 'proposal acceptance by share token, throttled',
        'GET api/v1/public/commercial/invoices/{token}' => 'emailed invoice link: 48-character pay token (shorter is 404), issued / overdue / paid invoices only, throttled',
        'POST api/v1/public/commercial/invoices/{token}/mpesa' => 'pay the emailed invoice with M-Pesa: pay token, one pending STK per invoice per 2 minutes, throttled 6/min',
        'POST api/v1/public/commercial/invoices/{token}/account' => 'account link after the first invoice is paid: pay token, paid first invoice only (else 409), throttled',
        'GET api/v1/public/commercial/expired-demo/requests/{type}' => 'request form for a request-only or ended-demo account: needs its encrypted, expiring request key (else 401), throttled',
        'PUT api/v1/public/commercial/expired-demo/requests/{type}/draft' => 'request draft: same encrypted, expiring request key (else 401), throttled',
        'DELETE api/v1/public/commercial/expired-demo/requests/{type}/draft' => 'request draft cleared: same encrypted, expiring request key (else 401), throttled',
        'POST api/v1/public/commercial/expired-demo/requests/{type}' => 'request sent: same encrypted, expiring request key (else 401), throttled',
        'GET api/v1/public/programs/{publicId}' => 'public program preview by public id',
        'GET program-preview/{publicId}' => 'public program preview page (link previews)',
    ];

    /** @return array<int, array{key:string, method:string, uri:string, action:string, kind:string}> */
    public static function routes(): array
    {
        $out = [];
        /** @var Route $route */
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $action = (string) $route->getActionName();
            if (! self::inScope($action)) {
                continue;
            }
            $middleware = implode(',', $route->gatherMiddleware());
            $kind = match (true) {
                str_contains($middleware, 'auth:sanctum') || str_contains($middleware, 'Authenticate:sanctum') => 'user',
                str_contains($middleware, 'commercial.staff') || str_contains($middleware, 'EnsureStaffPermission') => 'staff',
                str_contains($middleware, 'lipr.callback') || str_contains($middleware, 'VerifyLiprCallback') => 'callback',
                default => 'public',
            };
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $out[] = ['key' => "{$method} {$route->uri()}", 'method' => $method, 'uri' => $route->uri(), 'action' => $action, 'kind' => $kind, 'route' => $route];
            }
        }

        return $out;
    }

    public static function inScope(string $action): bool
    {
        $a = str_replace('\\', '/', $action);
        foreach (['App/Http/Controllers/Program/', 'App/Modules/Commercial/', 'App/Http/Controllers/Mpesa/MpesaCallbackController@callbackProgram',
            'App/Http/Controllers/Mpesa/MpesaCallbackController@callbackForProgram', 'App/Http/Controllers/ProjectManagerAuditController@program',
            'App/Http/Controllers/TestData/'] as $prefix) {
            if (str_starts_with($a, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** What a caller without a login must get. */
    public static function expectedForGuest(array $r): array
    {
        return match ($r['kind']) {
            'user' => [401],
            // Staff console (web session): GET → 401 from the staff check, writes → 419 (no CSRF token) or 401
            'staff' => $r['method'] === 'GET' ? [401] : [401, 419],
            'callback' => [403],
            default => [],
        };
    }

    /** A concrete URI for the route: every {param} filled with a value its constraint accepts. */
    public static function uri(Route $route): string
    {
        $wheres = $route->wheres;

        return '/'.preg_replace_callback('/\{(\w+)(\?)?\}/', function ($m) use ($wheres) {
            if (($m[2] ?? '') === '?') {
                return '';
            }
            $re = $wheres[$m[1]] ?? null;
            if ($re === null || preg_match('~^(?:'.$re.')$~', '1')) {
                return '1';
            }
            if (preg_match('/^[\w-]+(\|[\w-]+)*$/', $re)) {
                return explode('|', $re)[0];
            }
            foreach (['a', 'abc', 'a1', '1a', 'x', '00000000-0000-4000-8000-000000000001'] as $try) {
                if (preg_match('~^(?:'.$re.')$~', $try)) {
                    return $try;
                }
            }

            return '1';
        }, ltrim($route->uri(), '/'));
    }

    /**
     * Calls every protected route as a guest. Returns one line per route that answered anything else than expected
     * (a 2xx is a hole, a 5xx a crash).
     */
    public static function guestViolations(?string $kind = null): array
    {
        $http = new HttpClient();
        $shared = AppFactory::$shared;
        AppFactory::$shared = true; // nothing is written by a refused guest: one application is enough (and quick)
        $bad = [];
        $i = 0;
        try {
            foreach (self::routes() as $r) {
                if ($r['kind'] === 'public' || ($kind !== null && $r['kind'] !== $kind)) {
                    continue;
                }
                $i++;
                $uri = self::uri($r['route']);
                $options = ['ip' => '10.88.'.intdiv($i, 250).'.'.($i % 250 + 1)];
                if ($r['method'] !== 'GET') {
                    $options['json'] = [];
                }
                $res = $http->send($r['method'], $uri, $options);
                $want = self::expectedForGuest($r);
                if (! in_array($res->status, $want, true)) {
                    $bad[] = "{$r['key']} ({$r['action']}): expected ".implode('|', $want).", got {$res->status} — ".$res->summary(160);
                }
            }
        } finally {
            AppFactory::$shared = $shared;
        }

        return $bad;
    }

    /** Public routes in scope that are not reviewed in PUBLIC. */
    public static function unreviewedPublicRoutes(): array
    {
        $public = array_filter(self::routes(), fn ($r) => $r['kind'] === 'public');
        $keys = array_values(array_unique(array_map(fn ($r) => $r['key'], $public)));

        return array_values(array_diff($keys, array_keys(self::PUBLIC)));
    }
}
