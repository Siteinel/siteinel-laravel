<?php

namespace Siteinel\Laravel\Storage;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Siteinel\Core\Stats\Outcome;

/** Requests per hour, by what became of them. In the cache, because every page view adds one. Numbers only. */
final class Visits
{
    /** Kept until they are sent, also after a day without a connection. */
    private const KEEP_SECONDS = 49 * 3600;

    public function __construct(private Repository $cache) {}

    public function add(Outcome $outcome): void
    {
        $key = self::key(intdiv(Carbon::now()->getTimestamp(), 3600), $outcome);
        $this->cache->add($key, 0, self::KEEP_SECONDS);
        $this->cache->increment($key);
    }

    /**
     * @param  int  $since  Unix time. Hours before the one it is in are left out.
     * @return list<array{hour: string, counts: array<string, int>}> Oldest first, without hours that had no visits.
     */
    public function hours(int $since): array
    {
        $now = intdiv(Carbon::now()->getTimestamp(), 3600);
        $hours = [];
        for ($hour = max(intdiv($since, 3600), $now - 47); $hour <= $now; $hour++) {
            $counts = [];
            foreach (Outcome::cases() as $outcome) {
                $counts[$outcome->value] = (int) $this->cache->get(self::key($hour, $outcome), 0);
            }
            if (array_sum($counts) > 0) {
                $hours[] = ['hour' => gmdate('Y-m-d\TH:00:00\Z', $hour * 3600), 'counts' => $counts];
            }
        }

        return $hours;
    }

    private static function key(int $hour, Outcome $outcome): string
    {
        return "siteinel:visits:{$hour}:{$outcome->value}";
    }
}
