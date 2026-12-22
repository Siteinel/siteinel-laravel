<?php

namespace Siteinel\Laravel\Storage;

use Illuminate\Contracts\Cache\Repository;
use Siteinel\Core\Behavior\CounterStore;

/**
 * Short-lived counters per visitor. Addresses are stored hashed. A window starts with the first hit and
 * the cache drops it when it ends, so $now is not needed.
 */
final class CacheCounterStore implements CounterStore
{
    public function __construct(private Repository $cache, private string $secret) {}

    public function hit(string $ip, string $bucket, int $windowSeconds, int $now): int
    {
        $key = $this->key($ip, $bucket);
        $this->cache->add($key, 0, $windowSeconds);

        return (int) $this->cache->increment($key);
    }

    public function count(string $ip, string $bucket, int $windowSeconds, int $now): int
    {
        return (int) $this->cache->get($this->key($ip, $bucket), 0);
    }

    public function distinct(string $ip, string $bucket, string $value, int $windowSeconds, int $now): int
    {
        return $this->cache->add($this->key($ip, $bucket."\n".$value), 1, $windowSeconds)
            ? $this->hit($ip, $bucket.'#', $windowSeconds, $now)
            : $this->count($ip, $bucket.'#', $windowSeconds, $now);
    }

    private function key(string $ip, string $bucket): string
    {
        return 'siteinel:c:'.substr(hash_hmac('sha256', $ip.'|'.$bucket, $this->secret), 0, 40);
    }
}
