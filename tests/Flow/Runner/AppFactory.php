<?php

namespace Tests\Flow\Runner;

use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends one request through a FRESH Laravel application, like a real PHP-FPM worker would: no singleton, guard,
 * session or static request state leaks from one step to the next. The runner's own application (used for database
 * assertions and actions) is restored afterwards.
 */
final class AppFactory
{
    /** Set to true to reuse one application for every request (faster, less realistic). */
    public static bool $shared = false;

    public static function handle(Request $request): Response
    {
        $outer = Container::getInstance();

        if (self::$shared) {
            $outer['auth']->forgetGuards();
            if ($outer->bound('session')) {
                $outer['session']->forgetDrivers();
                $outer->forgetInstance('session.store');
            }
            $kernel = $outer->make(HttpKernel::class);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);

            return $response;
        }

        // Every application registers its console start-up hooks in a static list (Artisan::starting); each hook keeps its
        // whole application alive (about 2 MB a request). The list is put back as it was after the request.
        $bootstrappers = new \ReflectionProperty(\Illuminate\Console\Application::class, 'bootstrappers');
        $before = $bootstrappers->getValue();

        $app = require base_path('bootstrap/app.php');
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        try {
            $kernel = $app->make(HttpKernel::class);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
        } finally {
            if ($app->hasBeenBootstrapped()) {
                // HandleExceptions pushed one error and one exception handler for this application: pop them
                restore_error_handler();
                restore_exception_handler();
            }
            if ($app->resolved('db')) {
                foreach ($app['db']->getConnections() as $connection) {
                    $connection->disconnect();
                }
            }
            Container::setInstance($outer);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($outer);
            $bootstrappers->setValue(null, $before);
            // Eloquent keeps the last application's connections and events: give it the runner's back
            \Illuminate\Database\Eloquent\Model::setConnectionResolver($outer['db']);
            \Illuminate\Database\Eloquent\Model::setEventDispatcher($outer['events']);
            unset($app, $kernel);
            gc_collect_cycles();
            if ($outer->bound('request')) {
                // URL generation in the runner (signed links in assertions) keeps using the runner's request
                $outer['url']->setRequest($outer['request']);
            }
        }

        return $response;
    }
}
