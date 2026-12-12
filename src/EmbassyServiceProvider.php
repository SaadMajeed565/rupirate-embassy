<?php

namespace Rupirate\Embassy;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Rupirate\Embassy\Console\ValidateNymlCommand;
use Rupirate\Embassy\Http\Controllers\LlmsController;
use Rupirate\Embassy\Http\Middleware\EmbassyFormatMiddleware;
use Rupirate\Embassy\Http\Middleware\EmbassyPageMiddleware;
use Rupirate\Embassy\Http\Middleware\EmbassyTokenMiddleware;

class EmbassyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/embassy.php', 'embassy');

        $this->app->singleton(VisitorDetector::class, function ($app) {
            return new VisitorDetector(
                $app->make('config')->get('embassy.ai_user_agents', [])
            );
        });

        $this->app->singleton(EmbassyManager::class, function ($app) {
            return new EmbassyManager(
                $app,
                $app->make('config'),
                $app->make(VisitorDetector::class),
            );
        });

        $this->app->alias(EmbassyManager::class, 'embassy');
    }

    public function boot(Router $router): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/embassy.php' => config_path('embassy.php'),
            ], 'embassy-config');

            $this->commands([
                ValidateNymlCommand::class,
            ]);
        }

        // Middleware aliases (opt-in per route / group):
        //   'embassy.format' — global: strip .md before routing.
        //     Register in bootstrap/app.php:
        //       ->withMiddleware(fn (Middleware $m) =>
        //           $m->prepend(\Rupirate\Embassy\Http\Middleware\EmbassyFormatMiddleware::class))
        //   'embassy.token' — on agent form submit routes, AFTER auth
        //     and throttle middleware so 401/429 do not burn the token:
        //       ->middleware(['auth', 'throttle:60,1', 'embassy.token:customers.show,payment'])
        $router->aliasMiddleware('embassy.format', EmbassyFormatMiddleware::class);
        $router->aliasMiddleware('embassy.token', EmbassyTokenMiddleware::class);
        $router->aliasMiddleware('embassy.page', EmbassyPageMiddleware::class);

        $this->registerCsrfExemption();
        $this->registerLlmsRoute();
    }

    /**
     * A request carrying _embassy_token to a route protected by
     * embassy.token middleware is exempt from session CSRF: the signed
     * one-time token bound to sub (user/session) is the CSRF defence, and
     * EmbassyTokenMiddleware rejects invalid/reused tokens with the
     * generic 403/409 before the controller runs.
     *
     * The route-middleware check matters: without embassy.token on the
     * route there is NO exemption, so forgetting the middleware fails
     * closed (419) instead of opening a CSRF hole. Human forms keep
     * normal session CSRF.
     */
    private function registerLlmsRoute(): void
    {
        if (! $this->app['config']->get('embassy.llms.enabled', false)) {
            return;
        }
        $path = (string) $this->app['config']->get('embassy.llms.path', '/llms.txt');
        $this->app['router']->get($path, LlmsController::class)
            ->name('embassy.llms');
    }

    private function registerCsrfExemption(): void
    {
        if (! method_exists(VerifyCsrfToken::class, 'except')) {
            return;
        }

        $callback = function (Request $request): bool {
            if (! $request->input('_embassy_token')) {
                return false;
            }
            $route = $request->route();
            if (! $route) {
                return false;
            }
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware)
                    && (str_starts_with($middleware, 'embassy.token')
                        || str_starts_with($middleware, EmbassyTokenMiddleware::class))) {
                    return true;
                }
            }

            return false;
        };

        // Laravel 13's ExcludesPaths::inExceptArray() trims each entry as a string,
        // so Closure exceptions break request handling. Wrap the framework middleware
        // to support callables; also avoid static except() when callables are unsafe.
        $wrap = function ($middleware, $app) use ($callback) {
            if (isset($middleware->embassyCsrfExemption)) {
                return $middleware;
            }

            return new class($app, $app['encrypter'], $callback, $middleware) extends PreventRequestForgery
            {
                public bool $embassyCsrfExemption = true;

                private $embassyCallback;

                private array $embassyInnerExcept = [];

                public function __construct($app, $encrypter, $callback, $inner)
                {
                    parent::__construct($app, $encrypter);
                    $this->embassyCallback = $callback;
                    $this->embassyInnerExcept = $inner->getExcludedPaths();
                    $this->except = $this->embassyInnerExcept;
                    if (property_exists($inner, 'addHttpCookie')) {
                        $this->addHttpCookie = $inner->addHttpCookie;
                    }
                }

                public function getExcludedPaths()
                {
                    return array_values(array_unique(array_merge(
                        $this->embassyInnerExcept,
                        $this->except ?? [],
                        self::$neverVerify ?? []
                    )));
                }

                protected function inExceptArray($request)
                {
                    if (($this->embassyCallback)($request)) {
                        return true;
                    }

                    foreach ($this->getExcludedPaths() as $except) {
                        if (is_callable($except)) {
                            if ($except($request)) {
                                return true;
                            }

                            continue;
                        }

                        if ($except !== '/') {
                            $except = trim((string) $except, '/');
                        }

                        if ($request->fullUrlIs($except) || $request->is($except)) {
                            return true;
                        }
                    }

                    return false;
                }
            };
        };

        $this->app->extend(PreventRequestForgery::class, $wrap);

        if ($this->app->resolved(PreventRequestForgery::class)) {
            $resolved = $this->app->make(PreventRequestForgery::class);
            $this->app->instance(
                PreventRequestForgery::class,
                $wrap($resolved, $this->app)
            );
        }

        // Rely on the container wrapper above. Avoid static except() with closures
        // because some framework versions trim/stringify exclusion entries.
    }
}
