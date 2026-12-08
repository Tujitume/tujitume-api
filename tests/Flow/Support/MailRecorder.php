<?php

namespace Tests\Flow\Support;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;

/**
 * Records every email the app sends in the sandbox (storage/flow/mail.jsonl + memory for the runner) and refuses any
 * recipient outside config('flow_test.mail_domains'): no real person ever gets a sandbox email.
 */
final class MailRecorder
{
    /** @var array<int, array> */
    public static array $sent = [];

    /** @var array<int, array> */
    public static array $blocked = [];

    public static function path(): string
    {
        return rtrim((string) config('flow_test.paths.state', storage_path('flow')), '/\\').'/mail.jsonl';
    }

    public static function sending(MessageSending $event): ?bool
    {
        $domains = (array) config('flow_test.mail_domains', []);
        $all = array_merge($event->message->getTo(), $event->message->getCc(), $event->message->getBcc());
        foreach ($all as $address) {
            $email = strtolower($address->getAddress());
            $domain = substr(strrchr($email, '@') ?: '', 1);
            if (! in_array($domain, $domains, true)) {
                $entry = ['blocked' => true, 'to' => $email, 'subject' => $event->message->getSubject(), 'at' => now()->toIso8601String()];
                self::$blocked[] = $entry;
                @file_put_contents(self::path(), json_encode($entry)."\n", FILE_APPEND);

                return false;
            }
        }

        return null;
    }

    public static function sent(MessageSent $event): void
    {
        $message = $event->message;
        $html = (string) ($message->getHtmlBody() ?? $message->getTextBody() ?? '');
        preg_match_all('~href="([^"]+)"~i', $html, $links);
        $text = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('~<(style|script)[^>]*>.*?</\1>~is', '', $html))));
        $entry = [
            'to' => array_map(fn ($a) => strtolower($a->getAddress()), $message->getTo()),
            'cc' => array_map(fn ($a) => strtolower($a->getAddress()), $message->getCc()),
            'from' => array_map(fn ($a) => $a->getAddress(), $message->getFrom()),
            'subject' => (string) $message->getSubject(),
            'text' => mb_substr($text, 0, 4000),
            'links' => array_values(array_unique(array_map('html_entity_decode', $links[1] ?? []))),
            'attachments' => array_map(fn ($a) => $a->getFilename(), $message->getAttachments()),
            'at' => now()->toIso8601String(),
        ];
        self::$sent[] = $entry;
        @file_put_contents(self::path(), json_encode($entry)."\n", FILE_APPEND);
    }

    public static function all(): array
    {
        $file = self::path();
        if (! is_file($file)) {
            return [];
        }

        return array_values(array_filter(array_map(fn ($l) => json_decode($l, true), file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES))));
    }

    public static function clear(): void
    {
        self::$sent = [];
        self::$blocked = [];
        @unlink(self::path());
    }
}
