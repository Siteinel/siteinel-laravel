<?php

namespace Siteinel\Laravel\Storage;

use Illuminate\Support\Carbon;

/** How many visits were blocked, challenged or suspected, per day. Numbers only, no addresses. */
final class Activity
{
    public const KINDS = ['blocked', 'challenged', 'suspected'];

    /** In front of an Outcome in the kind of a row. The column holds 20 letters. */
    private const VISIT = 'v:';

    public const KEEP_DAYS = 90;

    private const TABLE = 'siteinel_activity';

    public function __construct(private DatabaseStateStore $state) {}

    public function add(string $kind): void
    {
        $this->addTo(Carbon::now('UTC')->toDateString(), $kind, 1);
    }

    /** @param  array<string, int>  $counts  Requests by Outcome. */
    public function addVisits(string $day, array $counts): void
    {
        foreach (array_filter($counts) as $outcome => $count) {
            $this->addTo($day, self::VISIT.$outcome, $count);
        }
    }

    /** @return array<string, int> Requests by Outcome over the last days, today included. */
    public function visits(int $days): array
    {
        $sums = $this->state->connection()->table(self::TABLE)
            ->where('day', '>', Carbon::now('UTC')->subDays($days)->toDateString())
            ->where('kind', 'like', self::VISIT.'%')
            ->groupBy('kind')->selectRaw('kind, sum(count) as total')->pluck('total', 'kind');
        $visits = [];
        foreach ($sums as $kind => $total) {
            $visits[substr((string) $kind, strlen(self::VISIT))] = (int) $total;
        }

        return $visits;
    }

    private function addTo(string $day, string $kind, int $count): void
    {
        $table = $this->state->connection()->table(self::TABLE);
        $row = ['day' => $day, 'kind' => $kind];
        $table->insertOrIgnore($row + ['count' => 0]);
        $this->state->connection()->table(self::TABLE)->where($row)->increment('count', $count);
    }

    /** @return array<string, int> Totals by kind over the last days, today included. */
    public function totals(int $days = 30): array
    {
        $sums = $this->state->connection()->table(self::TABLE)
            ->where('day', '>', Carbon::now('UTC')->subDays($days)->toDateString())
            ->groupBy('kind')->selectRaw('kind, sum(count) as total')->pluck('total', 'kind');

        return array_combine(self::KINDS, array_map(static fn (string $kind): int => (int) ($sums[$kind] ?? 0), self::KINDS));
    }

    /** @return array<string, array<string, int>> Day (Y-m-d, UTC) => count by kind, every day of the period, oldest first. */
    public function days(int $days = 30): array
    {
        $first = Carbon::now('UTC')->subDays($days - 1);
        $result = [];
        for ($i = 0; $i < $days; $i++) {
            $result[$first->copy()->addDays($i)->toDateString()] = array_fill_keys(self::KINDS, 0);
        }
        foreach ($this->state->connection()->table(self::TABLE)->where('day', '>=', $first->toDateString())->get() as $row) {
            $day = substr((string) $row->day, 0, 10);
            if (isset($result[$day][$row->kind])) {
                $result[$day][$row->kind] = (int) $row->count;
            }
        }

        return $result;
    }

    public function prune(): void
    {
        $this->state->connection()->table(self::TABLE)->where('day', '<', Carbon::now('UTC')->subDays(self::KEEP_DAYS)->toDateString())->delete();
    }
}
