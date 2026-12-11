<?php

namespace Rupirate\Negotiate\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Strips a `.md` suffix before routing, so /customers/42.md reaches the
 * same controller as /customers/42 and is answered as agent markdown.
 *
 * Register GLOBALLY and FIRST (before routing), in bootstrap/app.php:
 *
 *   ->withMiddleware(function (Middleware $middleware) {
 *       $middleware->prepend(\Rupirate\Negotiate\Http\Middleware\NegotiateFormatMiddleware::class);
 *   })
 *
 * As route middleware it would run too late — routing would already have
 * matched {id} = "42.md".
 */
class NegotiateFormatMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->path(); // no leading slash; '/' for root

        if (str_ends_with($path, '.md')) {
            $stripped = substr($path, 0, -3);
            $server = $request->server->all();
            $query = $request->getQueryString();
            $server['REQUEST_URI'] = '/' . $stripped . ($query ? '?' . $query : '');
            unset($server['PATH_INFO']);

            // Re-initialize so Symfony recomputes pathInfo from the new URI
            // before the router matches. Cookies/files/content preserved.
            $content = $request->getContent();
            $request->initialize(
                $request->query->all(),
                $request->request->all(),
                [],
                $request->cookies->all(),
                $request->files->all(),
                $server,
                $content === '' ? null : $content,
            );
            $request->attributes->set('negotiate_format', 'agent_markdown');
        }

        $response = $next($request);

        // Format depends on UA/Accept/URL suffix: caches must vary on them.
        $vary = collect(explode(',', (string) $response->headers->get('Vary')))
            ->map(fn ($v) => trim($v))->filter()
            ->merge(['User-Agent', 'Accept'])
            ->unique(fn ($v) => strtolower($v))
            ->implode(', ');
        $response->headers->set('Vary', $vary);

        return $response;
    }
}
