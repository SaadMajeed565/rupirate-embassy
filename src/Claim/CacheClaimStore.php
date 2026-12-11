<?php

namespace Rupirate\Negotiate\Claim;

use Illuminate\Contracts\Cache\Repository;
use Rupirate\Negotiate\Core\ClaimStore;
use Rupirate\Negotiate\Exceptions\NegotiateConfigException;

/**
 * One-time token claim store backed by Laravel Cache::add (atomic
 * add-if-absent on redis/memcached/database stores).
 *
 * Production MUST use a shared store with atomic add semantics shared by
 * all app servers. file/array drivers are a production config error:
 * claims would be neither atomic across servers nor shared, so a token
 * could be replayed once per server.
 */
class CacheClaimStore implements ClaimStore
{
    public function __construct(
        private Repository $cache,
        private ?string $driver = null,
        private bool $production = false,
    ) {
    }

    public function claim(string $jti, int $exp, ?int $now = null): bool
    {
        if ($this->production && in_array($this->driver, ['file', 'array', null], true)) {
            throw new NegotiateConfigException(
                'negotiate claim store must be a shared atomic cache store '
                . '(redis, memcached or database) in production; '
                . 'file/array drivers cannot claim one-time tokens safely. '
                . 'Set NEGOTIATE_CLAIM_STORE to a shared store.'
            );
        }

        $now ??= time();
        $ttl = max(1, $exp - $now);

        return $this->cache->add('negotiate:claim:' . $jti, true, $ttl);
    }
}
