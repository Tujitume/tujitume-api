<?php

namespace App\Service\TestMode;

use App\Models\Misc\Setting;
use Illuminate\Support\Facades\Schema;

/**
 * Test Mode on/off (Admin › Test Mode) and its settings, kept in the `settings` table. It is on only when the server
 * allows it (TEST_MODE_ALLOWED=true, config/test_mode.php) and an admin switched it on. See config/test_mode.php.
 */
class TestMode
{
    public const KEY_ENABLED = 'test_mode_enabled';
    public const KEY_CHANGED_AT = 'test_mode_changed_at';
    public const KEY_CHANGED_BY = 'test_mode_changed_by';
    /** Default mailbox of generated applicants: name@domain becomes name+01@domain, name+02@domain, ... */
    public const KEY_EMAIL = 'test_mode_email';

    public const PROFILES = ['small', 'medium', 'large'];

    public static function allowed(): bool
    {
        return (bool) config('test_mode.allowed');
    }

    public static function enabled(): bool
    {
        return self::allowed() && self::value(self::KEY_ENABLED) === '1';
    }

    /** @return array{allowed:bool, enabled:bool, switched_on:bool, changed_at:?string, changed_by:?string, email:?string} */
    public static function settings(): array
    {
        $values = self::values([self::KEY_ENABLED, self::KEY_CHANGED_AT, self::KEY_CHANGED_BY, self::KEY_EMAIL]);

        return [
            'allowed' => self::allowed(),
            'enabled' => self::allowed() && ($values[self::KEY_ENABLED] ?? null) === '1',
            // Switched on by an admin, whether or not this server allows it
            'switched_on' => ($values[self::KEY_ENABLED] ?? null) === '1',
            'changed_at' => $values[self::KEY_CHANGED_AT] ?? null,
            'changed_by' => $values[self::KEY_CHANGED_BY] ?? null,
            'email' => $values[self::KEY_EMAIL] ?? null,
        ];
    }

    public static function switchTo(bool $on, string $changedBy): void
    {
        self::put(self::KEY_ENABLED, $on ? '1' : '0');
        self::put(self::KEY_CHANGED_AT, now()->toIso8601String());
        self::put(self::KEY_CHANGED_BY, $changedBy);
    }

    public static function saveEmail(?string $email): void
    {
        self::put(self::KEY_EMAIL, $email === null || trim($email) === '' ? null : strtolower(trim($email)));
    }

    private static function value(string $key): ?string
    {
        return self::values([$key])[$key] ?? null;
    }

    /** @return array<string, ?string> */
    private static function values(array $keys): array
    {
        if (! Schema::hasTable('settings')) return [];

        return Setting::whereIn('key', $keys)->pluck('value', 'key')->map(fn ($v) => $v === null ? null : (string) $v)->all();
    }

    private static function put(string $key, ?string $value): void
    {
        Setting::updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
