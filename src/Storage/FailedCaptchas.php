<?php

namespace Siteinel\Laravel\Storage;

use Illuminate\Database\Query\Builder;
use Siteinel\Core\Support\Utf8;

/**
 * Five wrong captchas within a day, with none passed in between, close the site to an address for a day.
 * On this site only, on every plan. The owner or the Siteinel team can end it sooner, when it is a person
 * who is bad at captchas.
 *
 * @phpstan-type Block array{address: string, ip: string, agent: string, path: string, at: int, until: int, active: bool}
 */
final class FailedCaptchas
{
    public const LIMIT = 5;

    public const WINDOW = 86400;

    public const BLOCK = 86400;

    /** Seconds the clocks of the App and this site may differ. */
    public const CLOCK_SKEW = 300;

    /** How long a block stays on the settings screen after it began. */
    public const SHOW = 7 * 86400;

    /** State key: when the last block ends. Read with the settings, so that a visit needs no query of its own while nobody is blocked. */
    public const LAST_UNTIL = 'siteinel.captcha_blocks_until';

    private const TABLE = 'siteinel_failed_captchas';

    public function __construct(private DatabaseStateStore $state) {}

    /** @return int|null Until when the address is blocked, when this was one wrong answer too many. */
    public function failed(string $ip, string $userAgent, string $path, int $now, ?string $claimed = null): ?int
    {
        $key = self::key($ip, $claimed);
        $until = $this->state->connection()->transaction(function () use ($key, $ip, $userAgent, $path, $now): ?int {
            $this->table()->insertOrIgnore(['address' => $key, 'ip' => $ip, 'user_agent' => '', 'path' => '', 'failed' => '[]', 'last_failed_at' => $now, 'until' => 0]);
            $row = $this->table()->where('address', $key)->lockForUpdate()->first();
            $before = (int) ($row->until ?? 0);
            if ($before > $now) {
                return $before; // Blocked while this request was on its way.
            }
            $failed = array_filter(self::times($row->failed ?? '[]'), static fn (int $at): bool => $at > $now - self::WINDOW);
            $failed[] = $now;
            $until = count($failed) >= self::LIMIT ? $now + self::BLOCK : null;
            $this->table()->where('address', $key)->update([
                'ip' => $ip, 'user_agent' => Utf8::clean($userAgent, 255), 'path' => Utf8::clean(explode('?', $path, 2)[0], 255), 'last_failed_at' => $now,
                // Blocked: the count starts again after it.
                'failed' => (string) json_encode($until === null ? array_values($failed) : []), 'until' => $until ?? $before,
            ]);

            return $until;
        }, 3);
        if ($until !== null) {
            $this->state->set(self::LAST_UNTIL, $until);
        }

        return $until;
    }

    /** A captcha was passed: start counting again. */
    public function passed(string $ip, ?string $claimed = null): void
    {
        $this->table()->where('address', self::key($ip, $claimed))->update(['failed' => '[]']);
    }

    /** Until when the address is blocked, or null. */
    public function blockedUntil(string $ip, int $now, ?string $claimed = null): ?int
    {
        $until = (int) $this->table()->where('address', self::key($ip, $claimed))->value('until');

        return $until > $now ? $until : null;
    }

    /**
     * Start over for an address, and for those it claimed to speak for: forget its wrong answers up to a moment, and the block that began by then.
     * What came later stays, so an order that arrives late, or twice, does no harm.
     */
    public function reset(string $ip, int $at): void
    {
        $at += self::CLOCK_SKEW;
        $key = AddressKey::of($ip);
        $this->state->connection()->transaction(function () use ($key, $at): void {
            // A key has digits, letters, dots, colons and a slash: nothing that LIKE reads as a wildcard.
            foreach ($this->table()->where('address', $key)->orWhere('address', 'like', $key.'|%')->lockForUpdate()->get() as $row) {
                $failed = array_values(array_filter(self::times($row->failed), static fn (int $time): bool => $time > $at));
                $until = (int) $row->until - self::BLOCK > $at ? (int) $row->until : 0;
                $failed === [] && $until === 0
                    ? $this->table()->where('address', $row->address)->delete()
                    : $this->table()->where('address', $row->address)->update(['failed' => (string) json_encode($failed), 'until' => $until]);
            }
        }, 3);
    }

    /** @return list<Block> Blocks of the last week, the latest first. */
    public function recent(int $now, int $limit = 50): array
    {
        return array_values($this->table()->where('until', '>', $now - self::SHOW + self::BLOCK)->orderByDesc('until')->limit($limit)->get()
            ->map(static fn (object $row): array => [
                'address' => (string) $row->address, 'ip' => (string) $row->ip, 'agent' => (string) $row->user_agent, 'path' => (string) $row->path,
                'at' => (int) $row->until - self::BLOCK, 'until' => (int) $row->until, 'active' => (int) $row->until > $now,
            ])->all());
    }

    public function prune(int $now): void
    {
        $this->table()->where('last_failed_at', '<', $now - self::SHOW)->where('until', '<', $now)->delete();
    }

    /** An address claimed through an unknown proxy has a count of its own, which no other sender can touch. */
    private static function key(string $ip, ?string $claimed): string
    {
        return AddressKey::of($ip).($claimed === null ? '' : '|'.AddressKey::of($claimed));
    }

    private function table(): Builder
    {
        return $this->state->connection()->table(self::TABLE);
    }

    /** @return list<int> */
    private static function times(string $json): array
    {
        return array_values(array_filter((array) json_decode($json, true), is_int(...)));
    }
}
