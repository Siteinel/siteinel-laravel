<?php

namespace Siteinel\Laravel;

use Siteinel\Core\Robots\Finding;

/** Words for what the check of a robots.txt found. The subject comes from the file: escape it when printing. */
final class RobotsReport
{
    public static function line(Finding $finding): string
    {
        $kind = $finding->severity === Finding::PROBLEM ? __('Problem') : __('Suggestion');

        return $kind.($finding->line === null ? '' : ', '.__('Line :number', ['number' => $finding->line])).': '.self::message($finding);
    }

    public static function message(Finding $finding): string
    {
        $s = $finding->subject;

        return match ($finding->code) {
            'too_big' => __('The file is larger than 500 KB. Google reads no further than that.'),
            'unknown_line' => __('This line is not understood, and is skipped: ":s". Each line needs a name, a colon and a value, such as "Disallow: /private/".', ['s' => $s]),
            'unknown_field' => __('":s" is not part of robots.txt. Search engines skip this line.', ['s' => $s]),
            'sitemap_url' => __('A sitemap needs its full address, starting with https://, not ":s".', ['s' => $s]),
            'outside_group' => __('This rule comes before the first User-agent line, so no bot follows it.'),
            'relative_path' => __('A path has to start with a slash: "/:s".', ['s' => $s]),
            'blocks_everything' => __('Every bot is asked to stay away from the whole site, also search engines. If you want to be found, remove "Disallow: /" from the group for User-agent: *.'),
            'decoys_open' => __('Your AI honeypot has decoys that this file does not close: :s. Polite bots could open them and count as suspicious. Add a Disallow line for each to the group for User-agent: *.', ['s' => $s]),
            'reveals' => __('Disallow does not hide :s. It tells everybody where it is. Protect it with a password, or remove it from the server, and take out this line.', ['s' => $s]),
            'conflict' => __(':s is both allowed and disallowed for the same bots. Allow wins, so the Disallow line does nothing.', ['s' => $s]),
            'crawl_delay' => __('Google ignores Crawl-delay. Some other bots follow it.'),
            'repeated_agent' => __(':s has more than one group. Google combines them, but other bots may read only the first. Put its rules in one group.', ['s' => $s]),
            'ai_open' => __('This file lets these AI bots read pages that you closed to them under Protection: :s. Siteinel blocks them anyway. The text above tells polite bots before they come.', ['s' => self::names($s)]),
            'ai_closed' => __('This file tells AI bots to stay away from URLs that you opened to them under Protection: :s. Polite bots will not come. The text above fits your settings.', ['s' => $s]),
            'no_sitemap' => __('Your sitemap is not mentioned. Add the line "Sitemap: :s" so that search engines find all your pages.', ['s' => $s]),
            default => $finding->code,
        };
    }

    /** At most eight names, and how many more there are. */
    private static function names(string $names): string
    {
        $list = explode(', ', $names);

        return count($list) <= 8 ? $names : __(':names and :count more', ['names' => implode(', ', array_slice($list, 0, 8)), 'count' => count($list) - 8]);
    }
}
