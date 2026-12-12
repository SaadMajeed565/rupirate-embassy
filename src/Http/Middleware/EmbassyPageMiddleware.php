<?php

namespace Rupirate\Embassy\Http\Middleware;

use Closure;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Rupirate\Embassy\EmbassyManager;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class EmbassyPageMiddleware
{
    public function __construct(private EmbassyManager $embassy) {}

    /**
     * Negotiate a page response from controller-returned data.
     *
     *   Route::get('/customers/{id}', fn () => $data)
     *       ->middleware(['embassy.format', 'embassy.page:customers.show']);
     *
     * Controller may return array/Arrayable/JsonResource/JsonResponse.
     * Agents get NYML; JSON clients get JSON; browsers get configured human channel.
     */
    public function handle(Request $request, Closure $next, string $key, string ...$params): SymfonyResponse
    {
        $response = $next($request);

        if ($request->attributes->get('embassy_negotiated')) {
            return $response;
        }
        if ($response->getStatusCode() >= 400) {
            return $response;
        }

        $data = $this->extractData($response);
        if ($data === null) {
            return $response;
        }

        $negotiated = $this->embassy->page($key, $data, $this->channels($request, $key, $params));

        return $negotiated instanceof SymfonyResponse ? $negotiated : response($negotiated);
    }

    private function extractData(SymfonyResponse $response): ?array
    {
        $original = method_exists($response, 'getOriginalContent')
            ? $response->getOriginalContent()
            : null;

        if ($original instanceof JsonResource) {
            $resolved = $original->resolve(request());

            return is_array($resolved) ? $resolved : ['data' => $resolved];
        }
        if ($original instanceof Arrayable) {
            $arr = $original->toArray();

            return is_array($arr) ? $arr : null;
        }
        if (is_array($original)) {
            return $original;
        }

        if ($response instanceof JsonResponse) {
            $data = $response->getData(true);

            return is_array($data) ? $data : null;
        }

        return null;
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
                // treat as inertia component shorthand: embassy.page:customers.show,Customers/Show
                $channels['inertia'] = $param;
                $channels['default'] = $channels['default'] ?? 'inertia';
            }
        }

        if (! isset($channels['inertia']) && config('embassy.components.'.$key)) {
            $channels['inertia'] = config('embassy.components.'.$key);
        }
        if (! isset($channels['json'])) {
            $channels['json'] = true; // JSON passthrough for SPA/API clients
        }

        return $channels;
    }
}
