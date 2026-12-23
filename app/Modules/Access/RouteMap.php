<?php

namespace App\Modules\Access;

use Illuminate\Http\Request;

/** The permission each program-organization route needs (config/access_routes.php), or its category ("@personal"...). */
final class RouteMap
{
    private static ?array $map = null;

    /** @var array<string,string> entries added by the program expansion modules (their own route_permissions.php) */
    private static array $extra = [];

    public static function all(): array
    {
        return self::$map ??= array_merge((array) config('access_routes', []), self::$extra);
    }

    /**
     * A module adds the permission of each of its routes ("METHOD uri" => "module.action" or "@category"), from its
     * service provider. A route already in the map keeps its entry: a module cannot change another module's routes.
     *
     * @param  array<string,string>  $entries
     */
    public static function extend(array $entries): void
    {
        foreach ($entries as $route => $entry) {
            self::$extra[$route] ??= $entry;
        }
        self::$map = null;
    }

    public static function keyOf(Request $request): ?string
    {
        $route = $request->route();
        if (! $route) {
            return null;
        }
        $method = strtoupper($request->method());
        if ($method === 'HEAD') {
            $method = 'GET';
        }

        return $method.' '.ltrim($route->uri(), '/');
    }

    /** "module.action", "@category", or null when the route is not one of the program organization's */
    public static function entryFor(Request $request): ?string
    {
        $key = self::keyOf($request);

        return $key ? (self::all()[$key] ?? null) : null;
    }

    public static function isCategory(string $entry): bool
    {
        return str_starts_with($entry, '@');
    }
}
