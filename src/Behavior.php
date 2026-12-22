<?php

namespace Siteinel\Laravel;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Siteinel\Core\Behavior\BrowserSignals;
use Siteinel\Core\Behavior\BrowsingMonitor;
use Siteinel\Core\Behavior\Detection;
use Siteinel\Core\Behavior\Event;
use Siteinel\Core\Behavior\EventBuffer;
use Siteinel\Core\Behavior\EventType;
use Siteinel\Core\Behavior\Suspicion;
use Siteinel\Core\Challenge\L0ChallengeService;
use Siteinel\Laravel\Storage\CacheCounterStore;
use Siteinel\Laravel\Storage\DatabaseStateStore;

/**
 * Judges how visitors behave, and collects what to report. Only sites with an account report; without
 * one, signals are only weighed here, with counters of hashed addresses.
 */
final class Behavior
{
    private const ASSETS = ['css', 'js', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico', 'woff', 'woff2', 'ttf', 'map', 'mp4', 'webm', 'pdf'];

    private const LAST_FLUSH = 'siteinel.behavior_last_flush';

    private BrowserSignals $browser;

    private BrowsingMonitor $monitor;

    private Suspicion $suspicion;

    private EventBuffer $buffer;

    public function __construct(private Siteinel $site, private DatabaseStateStore $state, private CacheCounterStore $counters, private Detection $detection)
    {
        $this->browser = new BrowserSignals($counters, $detection);
        $this->monitor = new BrowsingMonitor($counters, $detection->thresholds, $detection->toolAgents);
        $this->suspicion = new Suspicion($counters, $detection);
        $this->buffer = new EventBuffer($state, EventBuffer::intervalFor($site->plan()->batchesReportsDaily()));
    }

    public static function for(Siteinel $site, Detection $detection): self
    {
        return new self($site, app(DatabaseStateStore::class), new CacheCounterStore($site->cache(), $site->secret()), $detection);
    }

    public function detection(): Detection
    {
        return $this->detection;
    }

    /**
     * Signals from a request the site answered.
     *
     * @param  array<string, mixed>  $server
     * @param  bool  $browserCheck  Also judge visitors that claim to be a browser.
     * @param  bool  $scriptOnPage  This page carries the check script.
     * @return list<Event>
     */
    public function observe(string $ip, array $server, int $now, bool $searchEngine, bool $browserCheck, bool $scriptOnPage): array
    {
        $userAgent = is_string($server['HTTP_USER_AGENT'] ?? null) ? $server['HTTP_USER_AGENT'] : '';
        $path = (string) $server['REQUEST_URI'];
        $extension = strtolower(pathinfo(explode('?', $path, 2)[0], PATHINFO_EXTENSION));
        // What a page loads says something about the page, not about its reader.
        $byPage = BrowserSignals::claimsBrowser($userAgent) && ! BrowsingMonitor::isAnomalousAgent($userAgent, $this->detection->toolAgents) && BrowserSignals::isLoadedByPage($server);
        $events = $byPage ? [] : $this->monitor->observe($ip, $userAgent, $path, in_array($extension, self::ASSETS, true), $now, $searchEngine);
        if ($browserCheck && ! $searchEngine) {
            $events = [...$events, ...$this->browser->observe($ip, $server, $now, $scriptOnPage)];
        }
        $this->record($events);

        return $events;
    }

    /** @param  array<array-key, mixed>  $fields  Untrusted, from the script on the page. */
    public function report(string $ip, string $userAgent, string $path, array $fields, int $now): ?Event
    {
        $event = $this->browser->report($ip, $userAgent, $path, $fields, $now);
        $this->record([$event]);

        return $event;
    }

    /**
     * @param  list<Event>  $events
     * @param  bool  $watched  The list says to watch this address.
     */
    public function isLikelyBot(string $ip, array $events, int $now, bool $watched = false): bool
    {
        return $events !== [] && $this->suspicion->add($ip, $events, $now, $watched);
    }

    public function honeypotHit(string $ip, string $userAgent, string $path, int $now): ?Event
    {
        $event = Event::make(EventType::HoneypotHit, $ip, $userAgent, $path, $now);
        $this->record([$event]);

        return $event;
    }

    /**
     * A visitor was refused: the user agent names an AI company, the address is confirmed on the list, or
     * it got too many captchas wrong (a list_block with `failed_captchas` in its meta). Reported once an hour
     * per address and user agent: a crawler that keeps trying must not fill the buffer.
     *
     * @param  EventType::AiAgent|EventType::ListBlock  $type
     * @param  array<string, int>  $meta
     */
    public function refused(EventType $type, string $ip, string $userAgent, string $path, int $now, array $meta = []): void
    {
        if ($this->site->connected() && $this->counters->hit($ip, $type->value.($meta === [] ? '' : '+').':'.substr(hash('sha256', $userAgent), 0, 16), 3600, $now) === 1) {
            $this->record([Event::make($type, $ip, $userAgent, $path, $now, $meta)]);
        }
    }

    public function challenge(EventType $type, string $ip, string $userAgent, string $path, int $now): void
    {
        $this->record([Event::make($type, $ip, $userAgent, $path, $now, ['level_l0' => 1])]);
    }

    /** Whether this captcha was not answered before. A bot could otherwise send every choice with one token. */
    public function isFirstAnswer(string $ip, string $tokenId, int $now): bool
    {
        return $this->counters->hit($ip, 'answered:'.$tokenId, L0ChallengeService::MAX_AGE_SECONDS, $now) <= 1;
    }

    /** @return array{events: list<array<string, mixed>>, previous_flush: mixed}|null Null when nothing is due. */
    public function takeBatch(int $now): ?array
    {
        return $this->locked(function () use ($now): ?array {
            if (! $this->buffer->shouldFlush($now)) {
                return null;
            }
            $previous = $this->state->get(self::LAST_FLUSH);

            return ['events' => $this->buffer->drain($now), 'previous_flush' => $previous];
        });
    }

    /**
     * The App did not get the batch: put it back, and let the retry schedule decide when to try again.
     *
     * @param  array{events: list<array<string, mixed>>, previous_flush: mixed}  $batch
     */
    public function returnBatch(array $batch, bool $keepEvents): void
    {
        $this->locked(function () use ($batch, $keepEvents): void {
            if ($keepEvents) {
                $this->buffer->restore($batch['events']);
            }
            $batch['previous_flush'] === null ? $this->state->forget(self::LAST_FLUSH) : $this->state->set(self::LAST_FLUSH, $batch['previous_flush']);
        });
    }

    /** @param  list<Event|null>  $events */
    private function record(array $events): void
    {
        $events = array_filter($events);
        if ($events === [] || ! $this->site->connected()) {
            return;
        }
        $this->locked(function () use ($events): void {
            foreach ($events as $event) {
                $this->buffer->add($event);
            }
        });
    }

    /**
     * The buffer is read, changed and written: one at a time. A visitor never waits long for it; a lost
     * report is better than a slow page.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T|null
     */
    private function locked(callable $change): mixed
    {
        $store = $this->site->cache()->getStore();
        if (! $store instanceof LockProvider) {
            return $change();
        }
        try {
            return $store->lock('siteinel:buffer', 10)->block(1, $change);
        } catch (LockTimeoutException) {
            return null;
        }
    }
}
