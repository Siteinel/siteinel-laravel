<?php

namespace Siteinel\Laravel\Storage;

use Illuminate\Contracts\Cache\Repository;

/** Addresses whose behavior added up to a likely bot: they get a captcha until the mark expires. */
final class Suspects
{
    public const TTL = 3600;

    public function __construct(private Repository $cache, private string $secret) {}

    public function mark(string $ip, int $now): void
    {
        $this->cache->put($this->key($ip), $now, self::TTL);
    }

    public function has(string $ip): bool
    {
        return $this->cache->get($this->key($ip)) !== null;
    }

    /** Take the mark off an address, unless it got it after that moment. */
    public function reset(string $ip, int $at): void
    {
        if ((int) $this->cache->get($this->key($ip), 0) <= $at + FailedCaptchas::CLOCK_SKEW) {
            $this->cache->forget($this->key($ip));
        }
    }

    private function key(string $ip): string
    {
        return 'siteinel:suspect:'.substr(hash_hmac('sha256', AddressKey::of($ip), $this->secret), 0, 40);
    }
}
