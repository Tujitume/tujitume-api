<?php

namespace Tests\Flow\Runner;

use App\Models\Admin;
use App\Models\Auth\User;

/**
 * The flow's accounts (dataset `accounts`). Users sign in through the real API (POST /api/v1/login) and get a Sanctum
 * token; platform staff sign in through the real admin login form (session cookie + CSRF), like a browser.
 * Tokens are dropped whenever the clock jumps (Sanctum's idle timeout would end them anyway).
 */
final class Actors
{
    /** @var array<string, string> */
    private array $tokens = [];

    /** @var array<string, bool> */
    private array $staffSessions = [];

    public function __construct(private Context $context)
    {
    }

    public function definition(string $key): array
    {
        $def = $this->context->dataset['accounts'][$key] ?? null;
        if (! is_array($def)) {
            throw new MissingValue("unknown actor '{$key}' (add it to dataset.accounts)");
        }

        return $def + ['password' => $this->context->dataset['password'] ?? 'Test#Pass123!', 'guard' => 'sanctum'];
    }

    public function isStaff(string $key): bool
    {
        return ($this->definition($key)['guard'] ?? 'sanctum') === 'admin';
    }

    public function forget(?string $key = null): void
    {
        if ($key === null) {
            $this->tokens = [];
            $this->staffSessions = [];
            $this->context->http->forgetCookies();

            return;
        }
        unset($this->tokens[$key], $this->staffSessions[$key]);
        $this->context->http->forgetCookies($key);
    }

    /** Drop tokens and staff sessions after the clock moved (they would be idle-expired). */
    public function clockMoved(): void
    {
        $this->tokens = [];
        foreach (array_keys($this->staffSessions) as $key) {
            $this->context->http->forgetCookies($key);
        }
        $this->staffSessions = [];
    }

    public function setToken(string $key, string $token): void
    {
        $this->tokens[$key] = $token;
    }

    public function token(string $key): string
    {
        if (isset($this->tokens[$key])) {
            return $this->tokens[$key];
        }
        $def = $this->definition($key);
        $res = $this->context->http->send('POST', '/api/v1/login', ['json' => [
            'email' => $def['email'], 'password' => $def['password'], 'browserLoginCheck' => true,
        ]]);
        $token = is_array($res->json) ? ($res->json['token'] ?? null) : null;
        if (! $token) {
            throw new MissingValue("could not sign in as {$key} ({$def['email']}): HTTP {$res->status} ".$res->summary(200));
        }

        return $this->tokens[$key] = $token;
    }

    /** Sign a staff member in through /admin/login (session + CSRF cookies in this actor's jar). */
    public function staffSession(string $key): void
    {
        if ($this->staffSessions[$key] ?? false) {
            return;
        }
        $def = $this->definition($key);
        $page = $this->context->http->send('GET', '/admin/login', ['accept' => 'text/html'], $key);
        preg_match('/name="_token"\s+value="([^"]+)"/', $page->body, $m);
        $csrf = $m[1] ?? null;
        $form = ['email' => $def['email'], 'password' => $def['password']] + ($csrf ? ['_token' => $csrf] : []);
        $login = $this->context->http->send('POST', '/admin/login', ['form' => $form, 'accept' => 'text/html'], $key);
        if (! in_array($login->status, [302, 303], true) || str_contains((string) $login->header('Location'), 'login')) {
            throw new MissingValue("staff {$key} could not sign in at /admin/login (HTTP {$login->status}, location ".$login->header('Location').')');
        }
        $this->staffSessions[$key] = true;
    }

    public function field(string $key, string $field): mixed
    {
        if ($field === 'token') {
            return $this->token($key);
        }
        $def = $this->definition($key);
        if (array_key_exists($field, $def) && ! in_array($field, ['id'], true)) {
            return $def[$field];
        }
        $model = $this->isStaff($key) ? Admin::where('email', $def['email'])->first() : User::where('email', $def['email'])->first();
        if (! $model) {
            throw new MissingValue("actor {$key} ({$def['email']}) has no account yet");
        }
        $value = $model->getAttribute($field);
        if ($value === null && ! array_key_exists($field, $model->getAttributes())) {
            throw new MissingValue("actor {$key} has no field '{$field}'");
        }

        return $value;
    }
}
