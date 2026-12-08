<?php

namespace Tests\Flow\Support;

use Tests\Flow\Runner\Context;
use Tests\Flow\Runner\HttpClient;

/**
 * Plays LIPR's side after a payment request: it reads what the app sent to the stub (result URL, reference, amount,
 * metadata) and posts the callback LIPR would post, as JSON, to exactly that signed URL:
 *
 *   {"requestId": "<echoed>",
 *    "transaction": {"id": "FLOWTX…", "reference": "FLOWLIPR…", "transactionStatus": "Successful", "amount": 5000},
 *    "metadata": <echoed, e.g. {"listingId": 12}>}
 *
 * What the app's handlers (MpesaCallbackController, CommercialMpesaController) need, and why each field is set so:
 * - JSON body: the handlers read $request->all(), which only holds the body when it is JSON (the ?sig= query makes it
 *   non-empty, so the raw-body fallback never runs).
 * - transaction.reference: the reference the stub returned, i.e. the one the app stored (lipr_payments.reference_id,
 *   disbursements.payment_reference, commercial payment reference).
 * - transaction.id: FLOWTX<run><seq>, one per stub request (lipr_payments.transaction_id is NOT NULL and unique).
 * - transaction.amount: the amount the app asked for (recipients[0].amount, or amount for a wallet transfer); the
 *   handlers credit and debit with it (organization deposit, reviewer payment, payout take-back).
 * - metadata: echoed as sent; metadata.listingId is how the handlers find the milestone, reviewer order, audit
 *   ("mv-12") or withdrawal ("ow-3"). Requests sent without metadata (organization deposit, paybill/till payouts) get [].
 * - requestId: echoed; the commercial handler falls back to it.
 *
 * Outcomes: success ("Successful"), failed ("Failed"), timeout (the same body with "Timeout", to the timeout URL).
 * The stub's scenario (from a magic phone number) is the default outcome: duplicate sends the callback twice; delayed is
 * answered 30 s after the request when sent from the CLI (flow:sim-lipr); refused never gets a callback unless an
 * outcome is forced.
 */
class LiprSimulator
{
    /** Latest stub request with a result URL that has no outcome yet (optionally only result URLs containing $path). */
    public static function latestPending(?string $path = null): ?array
    {
        foreach (self::pending($path) as $r) {
            return $r;
        }

        return null;
    }

    /** @return array<int, array> unanswered requests, newest first (refused ones never get a callback) */
    public static function pending(?string $path = null): array
    {
        $outcomes = LiprStub::outcomes();
        $out = [];
        foreach (array_reverse(LiprStub::requests()) as $r) {
            if (empty($r['result_url']) || isset($outcomes[$r['reference'] ?? '']) || ($r['scenario'] ?? null) === 'refused') {
                continue;
            }
            if ($path !== null && $path !== '' && ! str_contains((string) parse_url($r['result_url'], PHP_URL_PATH), $path)) {
                continue;
            }
            $out[] = $r;
        }

        return $out;
    }

    public static function payload(array $target, string $outcome): array
    {
        $body = (array) ($target['body'] ?? []);

        return [
            'requestId' => $body['requestId'] ?? $target['request_id'] ?? null,
            'transaction' => [
                'id' => self::transactionId($target),
                'reference' => $target['reference'],
                'transactionStatus' => match ($outcome) { 'success' => 'Successful', 'timeout' => 'Timeout', default => 'Failed' },
                'amount' => self::amount($body),
                'currency' => 'KES',
                'resultDescription' => match ($outcome) {
                    'success' => 'The service request is processed successfully.',
                    'timeout' => 'The transaction timed out (flow simulator).',
                    default => 'The transaction failed (flow simulator).',
                },
            ],
            'metadata' => $body['metadata'] ?? [],
        ];
    }

    /**
     * Post the callback(s) for one stub request. $via 'http' is used when QA calls the simulator route: the callback
     * still goes through a fresh application, exactly like LIPR's POST would.
     *
     * @return array<int, array{url:string,status:int,body:string,via:string,payload:array}>
     */
    public function respond(array $target, ?string $outcome = null, bool $duplicate = false, string $via = 'runner', ?HttpClient $http = null): array
    {
        return $this->send($target, $outcome, $duplicate, $via, $http);
    }

    /**
     * Runner action `do: lipr.callback`:
     *   reference: FLOWLIPR…   (default: the latest unanswered request, optionally filtered by `path`)
     *   path: /lipr-callback/disbursement-escrow
     *   outcome: success | failed | timeout   (default: the stub's scenario)
     *   duplicate: true
     *   all: true    answer every unanswered request (matching `path`), oldest first
     *   tamper: true send it with a wrong signature (must be refused; the request stays unanswered)
     *   amount: 100  send this amount instead of the requested one (e.g. an underpayment)
     *   status: SUCCESSFUL  send this transactionStatus word verbatim (case handling)
     */
    public function fromStep(array $args, Context $ctx): array
    {
        $targets = [];
        if (! empty($args['reference'])) {
            $t = LiprStub::find((string) $args['reference']);
            $targets = $t ? [$t] : [];
        } elseif (! empty($args['all'])) {
            $targets = array_reverse(self::pending($args['path'] ?? null));
        } elseif ($t = self::latestPending($args['path'] ?? null)) {
            $targets = [$t];
        }
        if (! $targets) {
            throw new \Tests\Flow\Runner\MissingValue('no unanswered LIPR request'.(isset($args['path']) ? " for {$args['path']}" : '').' in the stub log');
        }

        $override = array_intersect_key($args, array_flip(['amount', 'status']));
        $out = ['callbacks' => [], 'references' => []];
        foreach ($targets as $t) {
            $tamper = ! empty($args['tamper']);
            if ($tamper) {
                $t['result_url'] = preg_replace('/sig=[^&]+/', 'sig='.str_repeat('0', 64), (string) $t['result_url']);
                $t['timeout_url'] = isset($t['timeout_url']) ? preg_replace('/sig=[^&]+/', 'sig='.str_repeat('0', 64), (string) $t['timeout_url']) : null;
            }
            $results = $this->send($t, $args['outcome'] ?? null, (bool) ($args['duplicate'] ?? false), 'runner', $ctx->http, $override, ! $tamper);
            $out['callbacks'] = array_merge($out['callbacks'], $results);
            $out['references'][] = $t['reference'];
        }
        $out['reference'] = end($out['references']);
        $out['status'] = $out['callbacks'][0]['status'] ?? null;
        $out['statuses'] = array_column($out['callbacks'], 'status');
        $out['count'] = count($targets);
        $last = end($out['callbacks']);
        $out['payload'] = is_array($last) ? $last['payload'] : null;

        return $out;
    }

    /** The amount in a LIPR request body: recipients[0].amount (STK, payouts), else amount (wallet transfer). */
    public static function amount(array $body): float|int
    {
        $first = $body['recipients'][0] ?? null;
        if (is_array($first) && isset($first['amount']) && is_numeric($first['amount'])) {
            return $first['amount'] + 0;
        }
        foreach (['amount', 'Amount', 'transferAmount'] as $key) {
            if (isset($body[$key]) && is_numeric($body[$key])) {
                return $body[$key] + 0;
            }
        }
        foreach ($body as $key => $value) {
            if ($key !== 'metadata' && is_array($value) && ($found = self::amount($value))) {
                return $found;
            }
        }

        return 0;
    }

    /** One LIPR transaction id per stub request (a duplicate callback repeats it, as LIPR would). */
    private static function transactionId(array $target): string
    {
        $reference = (string) ($target['reference'] ?? '');

        return str_starts_with($reference, 'FLOWLIPR') ? 'FLOWTX'.substr($reference, 8) : 'FLOWTX-'.$reference;
    }

    /**
     * @param  array{amount?:mixed,status?:mixed}  $override
     * @return array<int, array{url:string,status:int,body:string,via:string,payload:array}>
     */
    private function send(array $target, ?string $outcome, bool $duplicate, string $via, ?HttpClient $http, array $override = [], bool $record = true): array
    {
        $scenario = $target['scenario'] ?? 'success';
        if ($outcome === null && $scenario === 'refused') {
            throw new \RuntimeException("LIPR refused request {$target['reference']} when the app made it, so no callback comes; pass an outcome to send one anyway");
        }
        $outcome ??= match ($scenario) {
            'failed' => 'failed', 'timeout' => 'timeout', default => 'success',
        };
        if (! in_array($outcome, ['success', 'failed', 'timeout'], true)) {
            throw new \InvalidArgumentException("Unknown LIPR outcome \"{$outcome}\" (success, failed or timeout)");
        }
        $duplicate = $duplicate || $scenario === 'duplicate';
        $http ??= new HttpClient();

        $url = $outcome === 'timeout' ? ($target['timeout_url'] ?? null) : ($target['result_url'] ?? null);
        if (! $url) {
            throw new \RuntimeException("LIPR request {$target['reference']} has no ".($outcome === 'timeout' ? 'timeout' : 'result').' URL');
        }
        if ($scenario === 'delayed' && $via === 'cli') {
            // 254700000004: LIPR answers late; the app's poll must keep saying "pending" meanwhile
            $wait = (strtotime((string) ($target['received_at'] ?? '')) ?: time()) + 30 - time();
            if ($wait > 0) {
                sleep(min($wait, 30));
            }
        }

        $payload = self::payload($target, $outcome);
        if (array_key_exists('amount', $override)) {
            $payload['transaction']['amount'] = $override['amount'];
        }
        if (array_key_exists('status', $override)) {
            $payload['transaction']['transactionStatus'] = $override['status'];
        }

        $results = [];
        foreach (range(1, $duplicate ? 2 : 1) as $_) {
            $res = $http->send('POST', $url, ['json' => $payload, 'ip' => '196.201.214.200']);
            $results[] = ['url' => $url, 'status' => $res->status, 'body' => mb_substr($res->body, 0, 500), 'via' => $via, 'payload' => $payload];
        }
        if ($record) {
            LiprStub::recordOutcome($target['reference'], $outcome);
        }

        return $results;
    }
}
