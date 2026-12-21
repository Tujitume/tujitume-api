<?php

namespace App\Http\Controllers\Misc;

use Illuminate\Http\JsonResponse;

/**
 * Tells the frontend how to open the real-time (Pusher) connection, so the frontend needs no environment settings of its
 * own for it. Only values a browser must have anyway are returned: the public key, host, port, scheme and cluster.
 * The secret and the app id never leave the server.
 */
// A plain class on purpose: the shared base controller reads settings from the database, which this public lookup does not need
class RealtimeConfigController
{
    public function show(): JsonResponse
    {
        $pusher = config('broadcasting.connections.pusher');
        $client = $pusher['client'] ?? [];

        // A loopback address is valid for the websocket daemon itself, but it must never be handed to a browser
        // visiting the public site: there it means the customer's own computer. Use the API's public host and its
        // reverse-proxied HTTPS socket instead. Local development requests keep their loopback configuration.
        $host = (string) ($client['host'] ?? '');
        $publicUrl = parse_url((string) config('app.url')) ?: [];
        $publicHost = (string) ($publicUrl['host'] ?? '');
        if ($this->isLoopback($host) && $publicHost !== '' && ! $this->isLoopback($publicHost)) {
            $host = $publicHost;
            $secure = ($publicUrl['scheme'] ?? '') === 'https';
            $client['port'] = (int) ($publicUrl['port'] ?? ($secure ? 443 : 80));
            $client['scheme'] = $secure ? 'https' : 'http';
        }

        if (config('broadcasting.default') !== 'pusher' || empty($pusher['key']) || $host === '') {
            return response()->json(['enabled' => false]);
        }

        return response()->json([
            'enabled' => true,
            'key' => $pusher['key'],
            'cluster' => $pusher['options']['cluster'] ?? 'mt1',
            'host' => $host,
            'port' => (int) ($client['port'] ?? 443),
            'scheme' => $client['scheme'] ?? 'https',
        ]);
    }

    private function isLoopback(string $host): bool
    {
        return in_array(strtolower(trim($host, '[]')), ['127.0.0.1', 'localhost', '::1'], true);
    }
}
