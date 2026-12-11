<?php

namespace Rupirate\Embassy;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Rupirate\Embassy\Http\Middleware\EmbassyFormatMiddleware;
use Rupirate\Embassy\Http\Middleware\EmbassyTokenMiddleware;

class EmbassyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/embassy.php', 'embassy');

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
                __DIR__ . '/../config/embassy.php' => config_path('embassy.php'),
            ], 'embassy-config');
        }

        // Middleware aliases (opt-in per route / group):
        //   'embassy.format' — global: strip .md before routing.
        //     Register in bootstrap/app.php:
        //       ->withMiddleware(fn (Middleware $m) =>
        //           $m->prepend(\Rupirate\Negotiate\Http\Middleware\EmbassyFormatMiddleware::class))
        //   'embassy.token' — on agent form submit routes, AFTER auth
        //     and throttle middleware so 401/429 do not burn the token:
        //       ->middleware(['auth', 'throttle:60,1', 'embassy.token:customers.show,payment'])
        $router->aliasMiddleware('embassy.format', EmbassyFormatMiddleware::class);
        $router->aliasMiddleware('embassy.token', EmbassyTokenMiddleware::class);

        $this->registerCsrfExemption();
        $this->validateProductionConfig();
    }

    private function validateProductionConfig(): void
    {
        if (! $this->app->environment('production')) {
            return;
        }

        // Fail fast in production for unsafe claim stores. This is intentionally
        // eager because a misconfigured store would otherwise fail at first agent submit.
        $this->app->make(EmbassyManager::class)->claimStore();
    }

    /**
     * A request carrying _negotiate_token to a route protected by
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
    private function registerCsrfExemption(): void
    {
        if (! method_exists(VerifyCsrfToken::class, 'except')) {
            return;
        }

        $callback = function (Request $request): bool {
            if (! $request->input('_negotiate_token')) {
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
            if (isset($middleware->negotiateCallableExemption)) {
                return $middleware;
            }

            return new class($app, $app['encrypter'], $callback, $middleware) extends \Illuminate\Foundation\Http\Middleware\PreventRequestForgery {
                public bool $negotiateCallableExemption = true;

                private $negotiateCallback;

                private array $negotiateInnerExcept = [];

                public function __construct($app, $encrypter, $callback, $inner)
                {
                    parent::__construct($app, $encrypter);
                    $this->negotiateCallback = $callback;
                    $this->negotiateInnerExcept = $inner->getExcludedPaths();
                    $this->except = $this->negotiateInnerExcept;
                    if (property_exists($inner, 'addHttpCookie')) {
                        $this->addHttpCookie = $inner->addHttpCookie;
                    }
                }

                public function getExcludedPaths()
                {
                    return array_values(array_unique(array_merge(
                        $this->negotiateInnerExcept,
                        $this->except ?? [],
                        static::$neverVerify ?? []
                    )));
                }

                protected function inExceptArray($request)
                {
                    if (($this->negotiateCallback)($request)) {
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

        $this->app->extend(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class, $wrap);

        if ($this->app->resolved(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class)) {
            $resolved = $this->app->make(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);
            $this->app->instance(
                \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
                $wrap($resolved, $this->app)
            );
        }

        try {
            $ref = new \ReflectionMethod(\Illuminate\Foundation\Http\Middleware\Concerns\ExcludesPaths::class, 'inExceptArray');
            $supportsCallables = str_contains((string) file_get_contents((string) $ref->getFileName()), 'is_callable');
        } catch (\Throwable) {
            $supportsCallables = false;
        }

        if ($supportsCallables) {
            try {
                VerifyCsrfToken::except([$callback]);
            } catch (\TypeError) {
                // handled by wrapper
            }
        }
    }
}
