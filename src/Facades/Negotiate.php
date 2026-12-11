<?php

namespace Rupirate\Negotiate\Facades;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Facade;
use Inertia\Response as InertiaResponse;

/**
 * @method static InertiaResponse|Response page(string $key, array $data = [], ?string $component = null)
 * @method static string componentFor(string $key)
 *
 * @see \Rupirate\Negotiate\NegotiateManager
 */
class Negotiate extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'negotiate';
    }
}
