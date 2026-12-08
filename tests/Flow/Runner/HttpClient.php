<?php

namespace Tests\Flow\Runner;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * Builds real HTTP requests (JSON, form, multipart with files, raw multipart for PATCH) and sends them through a fresh
 * application (AppFactory). Keeps one cookie jar per actor so staff (session + CSRF) and users (bearer token) behave
 * exactly like a browser and the frontend.
 */
final class HttpClient
{
    /** @var array<string, array<string, string>> cookie jars by actor key */
    private array $jars = [];

    public function send(string $method, string $uri, array $options = [], ?string $actor = null): FlowResponse
    {
        $method = strtoupper($method);
        $server = [
            'HTTP_ACCEPT' => $options['accept'] ?? 'application/json',
            'REMOTE_ADDR' => $options['ip'] ?? '10.0.0.1',
            'HTTP_USER_AGENT' => 'TujitumeFlowRunner/1.0',
        ];
        foreach ((array) ($options['headers'] ?? []) as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = (string) $value;
        }
        if (! empty($options['token'])) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$options['token'];
        }

        $cookies = $actor !== null ? ($this->jars[$actor] ?? []) : [];
        if (isset($cookies['XSRF-TOKEN']) && ! isset($server['HTTP_X_XSRF_TOKEN'])) {
            $server['HTTP_X_XSRF_TOKEN'] = $cookies['XSRF-TOKEN'];
        }

        $parameters = [];
        $files = [];
        $content = null;
        if (array_key_exists('json', $options)) {
            $content = json_encode($options['json'], JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
            $server['CONTENT_TYPE'] = 'application/json';
        } elseif (array_key_exists('multipart', $options) && ($options['raw_multipart'] ?? false)) {
            // What a browser sends for PATCH/PUT with files: PHP does not parse it; the app's ParseMultipartFormData does
            [$content, $boundary] = $this->rawMultipart((array) $options['multipart']);
            $server['CONTENT_TYPE'] = 'multipart/form-data; boundary='.$boundary;
        } elseif (array_key_exists('multipart', $options)) {
            [$parameters, $files] = $this->splitFiles((array) $options['multipart']);
            $server['CONTENT_TYPE'] = 'multipart/form-data';
        } elseif (array_key_exists('form', $options)) {
            $parameters = (array) $options['form'];
            $server['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        }
        if (! empty($options['query'])) {
            $uri .= (str_contains($uri, '?') ? '&' : '?').http_build_query((array) $options['query']);
        }
        if (! preg_match('~^https?://~', $uri)) {
            $uri = rtrim((string) config('app.url'), '/').'/'.ltrim($uri, '/');
        }

        $symfony = SymfonyRequest::create($uri, $method, $method === 'GET' ? [] : $parameters, $cookies, $files, $server, $content);
        if ($method === 'GET' && $parameters) {
            $symfony->query->add($parameters);
        }
        $request = Request::createFromBase($symfony);

        $started = microtime(true);
        $response = AppFactory::handle($request);
        $ms = (int) round((microtime(true) - $started) * 1000);

        if ($actor !== null) {
            foreach ($response->headers->getCookies() as $cookie) {
                if ($cookie->isCleared() || $cookie->getValue() === null) {
                    unset($this->jars[$actor][$cookie->getName()]);
                } else {
                    $this->jars[$actor][$cookie->getName()] = $cookie->getValue();
                }
            }
        }

        return new FlowResponse($method, $uri, $response, $ms, $options);
    }

    public function forgetCookies(?string $actor = null): void
    {
        if ($actor === null) {
            $this->jars = [];
        } else {
            unset($this->jars[$actor]);
        }
    }

    public function cookies(string $actor): array
    {
        return $this->jars[$actor] ?? [];
    }

    /** Values that are files ("@file:..." resolved to an UploadedFile or a path marker) go to the files bag. */
    private function splitFiles(array $fields, array &$files = []): array
    {
        $params = [];
        foreach ($fields as $key => $value) {
            if ($value instanceof UploadedFile) {
                $files[$key] = $value;
            } elseif (is_array($value)) {
                $sub = [];
                [$p, $f] = $this->splitFiles($value, $sub);
                if ($p !== []) {
                    $params[$key] = $p;
                }
                if ($f !== []) {
                    $files[$key] = $f;
                }
            } elseif (is_bool($value)) {
                $params[$key] = $value ? '1' : '0';
            } elseif ($value !== null) {
                $params[$key] = (string) $value;
            } else {
                $params[$key] = '';
            }
        }

        return [$params, $files];
    }

    private function rawMultipart(array $fields): array
    {
        $boundary = '----FlowRunner'.bin2hex(random_bytes(8));
        $body = '';
        $append = function (string $name, $value) use (&$append, &$body, $boundary) {
            if (is_array($value)) {
                foreach ($value as $k => $v) {
                    $append($name.'['.$k.']', $v);
                }

                return;
            }
            if ($value instanceof UploadedFile) {
                $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"; filename=\"{$value->getClientOriginalName()}\"\r\n"
                    .'Content-Type: '.($value->getClientMimeType() ?: 'application/octet-stream')."\r\n\r\n".file_get_contents($value->getPathname())."\r\n";

                return;
            }
            $value = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        };
        foreach ($fields as $name => $value) {
            $append((string) $name, $value);
        }
        $body .= "--{$boundary}--\r\n";

        return [$body, $boundary];
    }
}
