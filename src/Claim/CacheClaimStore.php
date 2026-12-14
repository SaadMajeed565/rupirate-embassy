<?php

declare(strict_types=1);

namespace Rupirate\Embassy\Claim;

use Illuminate\Contracts\Cache\Repository;
use Rupirate\Embassy\Core\ClaimStore;
use Rupirate\Embassy\Exceptions\EmbassyConfigException;

/**
 * One-time token claim store backed by Laravel Cache::add (atomic
 * add-if-absent on redis/memcached/database stores).
 *
 * Production MUST use a shared store with atomic add semantics shared by
 * all app servers. Only drivers whose add() is a genuine atomic
 * add-if-absent on a shared backend are allowed in production
 * (redis/memcached/database/dynamodb). file/array/session/apc/storage/
 * failover/null and unknown/custom drivers are a production config
 * error: their add() is get-then-put, per-server, per-session, or a
 * no-op, so a token could be replayed. A custom driver that really is
 * atomic and shared can be allowlisted via
 * config('embassy.claim_store_trusted_drivers').
 */
class CacheClaimStore implements ClaimStore
{
    /** Drivers with atomic add-if-absent on a shared backend. */
    public const TRUSTED_DRIVERS = ['redis', 'memcached', 'database', 'dynamodb'];

    /** @param string[] $trustedDrivers extra allowlisted custom drivers */
    public function __construct(
        private Repository $cache,
        private ?string $driver = null,
        private bool $production = false,
        private array $trustedDrivers = [],
    ) {}

    public function claim(string $jti, int $exp, ?int $now = null): bool
    {
        if ($this->production
            && ! in_array($this->driver, array_merge(self::TRUSTED_DRIVERS, $this->trustedDrivers), true)) {
            throw new EmbassyConfigException(
                'embassy claim store must be a shared atomic cache store '
                .'(redis, memcached, database or dynamodb) in production; '
                .'driver '.var_export($this->driver, true).' cannot claim '
                .'one-time tokens safely. Set EMBASSY_CLAIM_STORE to a '
                .'shared store, or allowlist a custom atomic driver via '
                .'embassy.claim_store_trusted_drivers.'
            );
        }

        $now ??= time();
        $ttl = max(1, $exp - $now);

        return $this->cache->add('embassy:claim:'.$jti, true, $ttl);
    }
}
