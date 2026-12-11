<?php

namespace App\Support;

/**
 * Links to the staff admin panel. The panel is served by the API (api.tujitume.com/admin), not by the website: APP_URL
 * may be the website, where /admin is the app's "Page not found". ADMIN_URL (or API_BASE_URL) when set, else the host of
 * the current request (an API request), else APP_URL.
 */
class AdminUrl
{
    public static function to(string $path = '/admin'): string
    {
        $base = (string) (config('app.admin_url') ?: (app()->runningInConsole() ? config('app.url') : request()->getSchemeAndHttpHost()));

        return rtrim($base, '/').'/'.ltrim($path, '/');
    }
}
