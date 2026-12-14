<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Facades;

use Rupirate\Embassy;

/**
 * Backward-compatibility alias for the pre-0.5 facade name.
 *
 * @deprecated Use Rupirate\Embassy (the Embassy facade) instead.
 *             Negotiate remains available so apps built on
 *             Negotiate::page() keep working; it will be removed in 1.0.
 */
class Negotiate extends Embassy
{
}
