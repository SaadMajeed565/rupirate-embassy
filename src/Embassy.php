<?php

declare(strict_types=1);

namespace Rupirate;

if (class_exists(Embassy::class, false)) {
    return;
}

use Illuminate\Support\Facades\Facade;
use Rupirate\Embassy\EmbassyManager;

/**
 * @method static mixed page(string $key, array $data = [], array|string|null $channels = null, ?string $component = null)
 * @method static array provide(array $data)
 * @method static array manifest(string $key, array $data = [])
 * @method static string componentFor(string $key)
 *
 * @see EmbassyManager
 */
class Embassy extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'embassy';
    }
}
