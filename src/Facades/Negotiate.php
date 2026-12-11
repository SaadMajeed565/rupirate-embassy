<?php

namespace Rupirate\Embassy\Facades;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Facade;
use Inertia\Response as InertiaResponse;

/**
 * @method static InertiaResponse|Response page(string $key, array $data = [], ?string $component = null)
 * @method static string componentFor(string $key)
 *
 * @see \Rupirate\Embassy\EmbassyManager
 */
class Negotiate extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'embassy';
    }
}
