<?php

declare(strict_types=1);

namespace Rupirate\Negotiate\Core;

/**
 * One-time action-token claim store.
 *
 * Production implementations MUST use a shared cache store with atomic
 * add semantics (Redis / memcached / database) shared by all app
 * servers; file/array drivers are a production config error, because
 * claims would not be atomic or shared. claim() must be an atomic
 * add-if-absent: exactly one concurrent caller wins.
 */
interface ClaimStore
{
    /**
     * Atomically claim $jti until $exp (unix seconds).
     * Returns true if this caller newly claimed it, false if it was
     * already claimed (and not yet expired).
     */
    public function claim(string $jti, int $exp, ?int $now = null): bool;
}
