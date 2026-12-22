<?php

namespace Siteinel\Laravel;

use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Siteinel\Core\Stats\Outcome;

/** The numbers of visits for settings screens. */
final class VisitReport
{
    public function __construct(private Siteinel $site) {}

    /** @return array<string, string> Outcome => its name. */
    public static function names(): array
    {
        return [
            Outcome::Passed->value => __('Passed at once'),
            Outcome::PassedCaptcha->value => __('Passed after a captcha'),
            Outcome::Challenged->value => __('Got a captcha'),
            Outcome::BlockedAi->value => __('Blocked: AI bot by name'),
            Outcome::BlockedBot->value => __('Blocked: confirmed bot'),
            Outcome::BlockedCountry->value => __('Blocked: country'),
            Outcome::BlockedCaptchas->value => __('Blocked: five wrong captchas'),
            Outcome::BlockedSearch->value => __('Blocked: search engine'),
        ];
    }

    /**
     * What became of every request in the last 24 hours, 7 days and 30 days. The numbers of a period add up
     * to its total.
     *
     * @return array<string, array{total: int, counts: array<string, int>}> Name of the period => counts by outcome.
     */
    public function periods(): array
    {
        $now = Carbon::now()->getTimestamp();
        $waiting = (int) ($this->site->stored(Siteinel::STATUS)['visits_kept_to'] ?? 0);
        $recent = self::sum($this->site->visits()->hours($now - 23 * 3600));
        $rest = $this->site->visits()->hours($waiting * 3600); // Not in the table yet.
        $periods = [__('24 hours') => $recent];
        foreach ([7, 30] as $days) {
            $first = Carbon::now('UTC')->subDays($days - 1)->toDateString();
            $counts = self::sum(array_filter($rest, static fn (array $hour): bool => substr($hour['hour'], 0, 10) >= $first));
            foreach ($this->site->activity()->visits($days) as $outcome => $count) {
                $counts[$outcome] = ($counts[$outcome] ?? 0) + $count;
            }
            $periods[__(':days days', ['days' => $days])] = $counts;
        }

        return array_map(static function (array $counts): array {
            $counts = array_replace(array_fill_keys(array_keys(self::names()), 0), array_intersect_key($counts, self::names()));

            return ['total' => array_sum($counts), 'counts' => $counts];
        }, $periods);
    }

    /**
     * One bar per day, oldest first, as a drawing without scripts or styles.
     *
     * @param  list<int>  $values
     */
    public static function bars(array $values, string $label): HtmlString
    {
        $most = max([1, ...$values]);
        $bars = '';
        foreach ($values as $day => $value) {
            $height = $value === 0 ? 0.5 : max(1.5, round(24 * $value / $most, 2));
            $bars .= '<rect x="'.($day * 5).'" y="'.(24 - $height).'" width="4" height="'.$height.'"/>';
        }

        return new HtmlString('<svg role="img" aria-label="'.e($label).'" viewBox="0 0 '.max(1, count($values) * 5 - 1).' 24" width="150" height="24" fill="currentColor">'.$bars.'</svg>');
    }

    /**
     * @param  array<array{hour: string, counts: array<string, int>}>  $hours
     * @return array<string, int>
     */
    private static function sum(array $hours): array
    {
        $sums = [];
        foreach ($hours as $hour) {
            foreach ($hour['counts'] as $outcome => $count) {
                $sums[$outcome] = ($sums[$outcome] ?? 0) + $count;
            }
        }

        return $sums;
    }
}
