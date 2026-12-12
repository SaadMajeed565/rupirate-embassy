<?php

namespace Rupirate\Embassy\Http\Middleware;

use Closure;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Rupirate\Embassy\EmbassyManager;
use Rupirate\Embassy\VisitorDetector;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class EmbassyPageMiddleware
{
    public function __construct(private EmbassyManager $embassy, private VisitorDetector $detector) {}

    /**
     * Negotiate agent/JSON responses without forcing Negotiate::page().
     *
     *   Route::middleware(['embassy.format', 'embassy.page:customers.show'])
     *       ->get('/customers/{customer}', fn (Customer $c) => Inertia::render('Customers/Show', $data));
     *
     * - Agent request => NYML from response data / request('embassy.data') / view props.
     * - JSON request (and json channel enabled) => JSON from data.
     * - Normal human request => original response passes through (Inertia/view/etc. untouched).
     */
    public function handle(Request $request, Closure $next, ?string $key = null, string ...$params): SymfonyResponse
    {
        $response = $next($request);

        if ($request->attributes->get('embassy_negotiated')) {
            return $response;
        }
        if ($response->getStatusCode() >= 400) {
            return $response;
        }

        $format = $this->detector->format($request);
        $isAgent = in_array($format, ['agent_markdown', 'agent_html'], true);
        $isJson = $format === 'json';

        // Human HTML: never interfere; devs can return Inertia::render()/view() freely.
        if (! $isAgent && ! $isJson) {
            return $response;
        }

        $key = $this->resolveKey($request, $key, $params);
        if ($key === null) {
            return $response;
        }

        $data = $this->extractData($request, $response);
        if ($data === null) {
            return $response;
        }

        $channels = $this->channels($request, $key, $params);

        // For JSON requests with an existing JSON response, keep the original response
        // unless the route explicitly configured a json transform.
        if ($isJson && $response instanceof JsonResponse && ! $this->hasExplicitJsonChannel($request, $key, $params)) {
            return $response;
        }

        $negotiated = $this->embassy->page($key, $data, $channels);

        return $negotiated instanceof SymfonyResponse ? $negotiated : response($negotiated);
    }

    private function resolveKey(Request $request, ?string $key, array &$params): ?string
    {
        if (is_string($key) && $key !== '') {
            // Allow `embassy.page` with no explicit key when first arg is a channel flag.
            if (in_array($key, ['json', 'inertia', 'blade', 'livewire', 'html'], true) || str_contains($key, '=')) {
                array_unshift($params, $key);
                $key = null;
            }
        }

        if ($key === null || $key === '') {
            $key = $request->route()?->getName();
        }

        return is_string($key) && $key !== '' ? $key : null;
    }

    private function extractData(Request $request, SymfonyResponse $response): ?array
    {
        $attr = $request->attributes->get('embassy_data') ?? $request->attributes->get('embassy.data');
        if (is_array($attr)) {
            return $attr;
        }
        if ($attr instanceof Arrayable) {
            $arr = $attr->toArray();

            return is_array($arr) ? $arr : null;
        }

        $original = method_exists($response, 'getOriginalContent')
            ? $response->getOriginalContent()
            : null;

        if ($original instanceof JsonResource) {
            $resolved = $original->resolve($request);

            return is_array($resolved) ? $resolved : ['data' => $resolved];
        }
        if ($original instanceof Arrayable && ! $original instanceof View) {
            $arr = $original->toArray();

            return is_array($arr) ? $arr : null;
        }
        if (is_array($original)) {
            return $original;
        }

        if ($original instanceof View) {
            $data = $original->getData();

            return is_array($data) ? $data : null;
        }

        if ($response instanceof JsonResponse) {
            $data = $response->getData(true);

            return is_array($data) ? $data : null;
        }

        // Inertia response object: extract props best-effort.
        $candidate = $original instanceof Response ? $original : $response;
        foreach ([$candidate, $original, $response] as $obj) {
            if (! is_object($obj)) {
                continue;
            }
            if (method_exists($obj, 'props')) {
                $props = $obj->props();
                if (is_array($props)) {
                    return $props;
                }
            }
            if (property_exists($obj, 'props')) {
                try {
                    $ref = new \ReflectionProperty($obj, 'props');
                    $ref->setAccessible(true);
                    $props = $ref->getValue($obj);
                    if (is_array($props)) {
                        return $props;
                    }
                } catch (\Throwable) {
                }
            }
        }

        return null;
    }

    private function hasExplicitJsonChannel(Request $request, string $key, array $params): bool
    {
        $route = $request->route();
        $defaults = $route?->defaults['embassy_channels'] ?? config('embassy.pages.'.$key, []);
        if (is_array($defaults) && array_key_exists('json', $defaults)) {
            return true;
        }
        foreach ($params as $param) {
            $param = trim((string) $param);
            if ($param === 'json' || str_starts_with($param, 'json=')) {
                return true;
            }
        }

        return false;
    }

    private function channels(Request $request, string $key, array $params): array
    {
        $route = $request->route();
        $channels = $route?->defaults['embassy_channels'] ?? config('embassy.pages.'.$key, []);
        if (! is_array($channels)) {
            $channels = [];
        }

        foreach ($params as $param) {
            $param = trim($param);
            if ($param === '') {
                continue;
            }
            if (str_contains($param, '=')) {
                [$name, $value] = explode('=', $param, 2);
                $name = trim($name);
                $value = trim($value);
                $channels[$name] = $name === 'json' && ($value === '' || $value === 'true' || $value === '1') ? true : $value;

                continue;
            }
            if ($param === 'json') {
                $channels['json'] = true;
            } elseif (in_array($param, ['inertia', 'blade', 'livewire', 'html'], true)) {
                $channels['default'] = $param;
            } else {
                $channels['inertia'] = $param;
                $channels['default'] = $channels['default'] ?? 'inertia';
            }
        }

        if (! isset($channels['inertia']) && config('embassy.components.'.$key)) {
            $channels['inertia'] = config('embassy.components.'.$key);
        }
        // No implicit json channel; JSON requests keep original JSON unless explicitly configured.

        return $channels;
    }
}
