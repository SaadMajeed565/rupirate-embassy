<?php

declare(strict_types=1);

namespace Rupirate\Embassy;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Rupirate\Embassy\Console\MakeNymlCommand;
use Rupirate\Embassy\Console\ValidateNymlCommand;
use Rupirate\Embassy\Http\Controllers\LlmsController;
use Rupirate\Embassy\Http\Middleware\EmbassyFormatMiddleware;
use Rupirate\Embassy\Http\Middleware\EmbassyPageMiddleware;
use Rupirate\Embassy\Http\Middleware\Concerns\EmbassyCsrfExemption;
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
                MakeNymlCommand::class,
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
        if (! preg_match('#^/[A-Za-z0-9/_.-]*$#', $path) || preg_match('#(?:^|/)\.\.(?:/|$)#', $path)) {
            if (function_exists('logger')) {
                logger()->warning("embassy.llms.path '{$path}' is not a plain absolute path; llms.txt route not registered.");
            }

            return;
        }
        $this->app['router']->get($path, LlmsController::class)
            ->name('embassy.llms');
    }

    private function registerCsrfExemption(): void
    {
        $callback = function (Request $request): bool {
            // Mirror EmbassyTokenMiddleware exactly: the token must be a
            // non-empty string in the request BODY. A token in the query
            // string must never exempt CSRF — the token middleware would
            // not see it, and the controller would run unchecked.
            $token = $request->request->get('_embassy_token');
            if (! is_string($token) || $token === '') {
                return false;
            }
            $route = $request->route();
            if (! $route) {
                return false;
            }
            $matches = static fn (mixed $middleware): bool => is_string($middleware)
                && ($middleware === 'embassy.token'
                    || str_starts_with($middleware, 'embassy.token:')
                    || $middleware === EmbassyTokenMiddleware::class
                    || str_starts_with($middleware, EmbassyTokenMiddleware::class.':'));
            if (method_exists($route, 'excludedMiddleware')) {
                foreach ($route->excludedMiddleware() as $middleware) {
                    if ($matches($middleware)) {
                        return false; // embassy.token removed from this route
                    }
                }
            }
            foreach ($route->gatherMiddleware() as $middleware) {
                if ($matches($middleware)) {
                    return true;
                }
            }

            return false;
        };

        // The framework CSRF middleware class differs per Laravel
        // version: PreventRequestForgery (13), ValidateCsrfToken
        // (11/12 web group, extends VerifyCsrfToken). Wrap every base
        // class that exists; wrapping a non-existent class would
        // silently leave agent submits failing CSRF (419).
        // Static except() with a Closure is not usable: the framework
        // trims exclusion entries as strings.
        $frameworkBases = [];
        if (class_exists(PreventRequestForgery::class)) {
            $frameworkBases[] = PreventRequestForgery::class;
        }
        if (class_exists(ValidateCsrfToken::class)) {
            $frameworkBases[] = ValidateCsrfToken::class;
        }
        if (class_exists(VerifyCsrfToken::class)) {
            $frameworkBases[] = VerifyCsrfToken::class;
        }

        $bases = $frameworkBases;
        if (method_exists($this->app['router'], 'getMiddlewareGroups')) {
            foreach ($this->app['router']->getMiddlewareGroups() as $group) {
                if (! is_array($group)) {
                    continue;
                }
                foreach ($group as $middleware) {
                    if (! is_string($middleware) || ! class_exists($middleware)) {
                        continue;
                    }
                    foreach ($frameworkBases as $frameworkBase) {
                        if (is_a($middleware, $frameworkBase, true) && ! in_array($middleware, $bases, true)) {
                            $bases[] = $middleware;
                        }
                    }
                }
            }
        }

        $wrap = function ($middleware, $app) use ($callback, $frameworkBases) {
            if (isset($middleware->embassyCsrfExemption)) {
                return $middleware;
            }

            $extends = null;
            foreach ($frameworkBases as $frameworkBase) {
                if (is_a($middleware, $frameworkBase, true)) {
                    $extends = $frameworkBase;
                    break;
                }
            }
            if ($extends === null) {
                return $middleware;
            }

            // One anonymous subclass per base class; behaviour is
            // shared through the EmbassyCsrfExemption trait.
            return match ($extends) {
                PreventRequestForgery::class => new class($app, $app['encrypter'], $callback, $middleware) extends PreventRequestForgery
                {
                    use EmbassyCsrfExemption;

                    public function __construct($app, $encrypter, $callback, $inner)
                    {
                        $this->embassyInit($app, $encrypter, $callback, $inner);
                    }
                },
                ValidateCsrfToken::class => new class($app, $app['encrypter'], $callback, $middleware) extends ValidateCsrfToken
                {
                    use EmbassyCsrfExemption;

                    public function __construct($app, $encrypter, $callback, $inner)
                    {
                        $this->embassyInit($app, $encrypter, $callback, $inner);
                    }
                },
                default => new class($app, $app['encrypter'], $callback, $middleware) extends VerifyCsrfToken
                {
                    use EmbassyCsrfExemption;

                    public function __construct($app, $encrypter, $callback, $inner)
                    {
                        $this->embassyInit($app, $encrypter, $callback, $inner);
                    }
                },
            };
        };

        foreach ($frameworkBases as $base) {
            $this->app->afterResolving($base, function ($resolved, $app) use ($wrap, $base): void {
                $wrapped = $wrap($resolved, $app);
                if ($wrapped !== $resolved) {
                    $app->instance($base, $wrapped);
                    $app->instance(get_class($resolved), $wrapped);
                }
            });
        }

        foreach ($bases as $base) {
            $this->app->extend($base, $wrap);

            if ($this->app->resolved($base)) {
                $resolved = $this->app->make($base);
                $this->app->instance($base, $wrap($resolved, $this->app));
            }
        }
    }
}
