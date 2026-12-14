<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Strips a `.md` suffix before routing, so /customers/42.md reaches the
 * same controller as /customers/42 and is answered as agent markdown.
 *
 * The suffix is a development convenience and only runs in Laravel's
 * `local` environment (`APP_ENV=local`). Everywhere else a `.md` URL is
 * a 404 unless an explicit *.md route exists. `Accept: text/markdown`
 * and AI user-agent negotiation are unaffected.
 *
 * Register GLOBALLY and FIRST (before routing), in bootstrap/app.php:
 *
 *   ->withMiddleware(function (Middleware $middleware) {
 *       $middleware->prepend(\Rupirate\Embassy\Http\Middleware\EmbassyFormatMiddleware::class);
 *   })
 *
 * As route middleware it would run too late — routing would already have
 * matched {id} = "42.md".
 */
class EmbassyFormatMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->path(); // no leading slash; '/' for root

        // Only safe read methods: never rewrite routing for submits.
        if (in_array($request->getMethod(), ['GET', 'HEAD'], true)
            && str_ends_with($path, '.md')) {
            $hasExplicitMdRoute = $this->hasExplicitMdRoute($request, $path);

            if (! $hasExplicitMdRoute) {
                if (! app()->environment('local')) {
                    abort(404);
                }

                $stripped = substr($path, 0, -3);
                $server = $request->server->all();
                $query = $request->getQueryString();
                $server['REQUEST_URI'] = '/'.$stripped.($query ? '?'.$query : '');
                unset($server['PATH_INFO']);

                // Re-initialize so Symfony recomputes pathInfo from the new URI
                // before the router matches. Cookies/files/content preserved.
                $content = $request->getContent();
                $headers = $request->headers->all();
                $request->initialize(
                    $request->query->all(),
                    $request->request->all(),
                    $request->attributes->all(),
                    $request->cookies->all(),
                    $request->files->all(),
                    $server,
                    $content === '' ? null : $content,
                );
                // initialize() rebuilds headers from server vars; restore
                // any headers earlier middleware set programmatically.
                foreach ($headers as $name => $values) {
                    if (! $request->headers->has($name)) {
                        $request->headers->set($name, $values);
                    }
                }
                $request->attributes->set('embassy_format', 'agent_markdown');
                // Local `.md` preview only: add a small ASCII frame; NYML content stays unchanged.
                $request->attributes->set('embassy_md_preview', true);
            }
        }

        $response = $next($request);

        // Format depends on UA/Accept/URL suffix for negotiable requests.
        $negotiable = $request->attributes->get('embassy_format') === 'agent_markdown'
            || in_array($request->getMethod(), ['GET', 'HEAD'], true);
        if ($negotiable) {
            $vary = collect(explode(',', (string) $response->headers->get('Vary')))
                ->map(fn ($v) => trim($v))->filter()
                ->merge(['User-Agent', 'Accept', 'Cookie'])
                ->unique(fn ($v) => strtolower($v))
                ->implode(', ');
            $response->headers->set('Vary', $vary);
        }

        return $response;
    }

    private function hasExplicitMdRoute(Request $request, string $path): bool
    {
        try {
            $router = app('router');
            $original = Request::create('/'.$path, $request->getMethod());
            $matched = $router->getRoutes()->match($original);

            return str_ends_with((string) $matched->uri(), '.md');
        } catch (\Throwable) {
            return false;
        }
    }
}
