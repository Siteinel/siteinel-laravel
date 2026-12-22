<?php

namespace Siteinel\Laravel\Storage;

use Illuminate\Contracts\Cache\Repository;
use Siteinel\Core\Signing\NonceStore;

final class CacheNonceStore implements NonceStore
{
    public function __construct(private Repository $cache) {}

    public function remember(string $scope, string $nonce, int $ttlSeconds): bool
    {
        return $this->cache->add('siteinel:n:'.hash('sha256', $scope."\n".$nonce), 1, $ttlSeconds);
    }
}
