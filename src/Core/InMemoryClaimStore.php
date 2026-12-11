<?php

declare(strict_types=1);

namespace Rupirate\Negotiate\Core;

/**
 * In-memory claim store for tests and single-process use only.
 * Production must use a shared atomic store (see ClaimStore).
 * PHP's shared-nothing request model makes this atomic within one
 * process; it does not coordinate across processes/servers.
 */
class InMemoryClaimStore implements ClaimStore
{
    /** @var array<string, int> jti => exp */
    private array $claims = [];

    public function claim(string $jti, int $exp, ?int $now = null): bool
    {
        $current = $now ?? time();
        foreach ($this->claims as $key => $claimExp) {
            if ($claimExp < $current) {
                unset($this->claims[$key]);
            }
        }
        if (isset($this->claims[$jti])) {
            return false;
        }
        $this->claims[$jti] = $exp;

        return true;
    }

    public function isClaimed(string $jti, ?int $now = null): bool
    {
        return ($this->claims[$jti] ?? -1) >= ($now ?? time());
    }
}
