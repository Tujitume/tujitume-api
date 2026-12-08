<?php

namespace Tests\Flow\Runner;

use Symfony\Component\HttpFoundation\Response;

final class FlowResponse
{
    public readonly int $status;

    public readonly string $body;

    public readonly mixed $json;

    public function __construct(
        public readonly string $method,
        public readonly string $uri,
        public readonly Response $response,
        public readonly int $ms,
        public readonly array $options = [],
    ) {
        $this->status = $response->getStatusCode();
        $content = $response instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse
            ? '[file '.$response->getFile()->getFilename().']'
            : (string) $response->getContent();
        $this->body = $content;
        $decoded = json_decode($content, true);
        $this->json = json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    public function header(string $name): ?string
    {
        return $this->response->headers->get($name);
    }

    /** Short text for reports: status, message, first errors. */
    public function summary(int $max = 600): string
    {
        if (is_array($this->json)) {
            $parts = [];
            foreach (['message', 'error', 'errors', 'code', 'exception'] as $k) {
                if (array_key_exists($k, $this->json)) {
                    $parts[$k] = $this->json[$k];
                }
            }
            if (isset($this->json['file'], $this->json['line'])) {
                $parts['at'] = basename((string) $this->json['file']).':'.$this->json['line'];
            }
            $text = json_encode($parts ?: $this->json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } else {
            $text = trim(preg_replace('/\s+/', ' ', strip_tags($this->body)));
        }

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max).'…' : $text;
    }
}
