<?php

namespace Siteinel\Laravel;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Siteinel\Core\Country\CountryFile;

/** The state of the protection in words, for the command line and for settings screens. */
final class StatusReport
{
    public function __construct(private Siteinel $site) {}

    /** @return array<string, string> Label => value. */
    public function rows(): array
    {
        $this->site->listFor('127.0.0.1'); // Brings in the bundled list on a new site.
        $this->site->forgetStored();
        $status = $this->site->status();
        $list = $status['list'];
        $when = static fn (string $key): string => isset($status[$key]) ? Carbon::createFromTimestamp((int) $status[$key])->diffForHumans() : __('never');
        $rows = [
            __('Protection') => $status['enabled'] ? __('on') : __('off'),
            __('Site') => $status['domain'],
            __('Checked pages') => $this->site->only() === [] ? __('all') : implode(', ', array_map(static fn (string $path): string => '/'.ltrim($path, '/'), $this->site->only())),
            __('Account') => $status['connected'] ? __('connected').', '.str_replace('_', ' ', $status['plan']) : __('none'),
            __('List version') => $list === null ? __('none') : $list['version'].($list['bundled'] ? ' ('.__('came with the package').')' : ''),
            __('List contents') => $list === null ? __('none') : __(':block blocked and :allow allowed address ranges, :agents AI names', ['block' => $list['block'], 'allow' => $list['allow'], 'agents' => $list['agents']]),
        ];
        if ($status['connected']) {
            $rows += [__('Last list update') => $when('last_pull_at'), __('Last push') => $when('last_push_at'), __('Last report') => $when('last_report_at')];
        }

        return $rows + array_filter([__('Last error') => $status['last_error'] ?? null, __('Last report error') => $status['last_report_error'] ?? null]);
    }

    /**
     * What needs the owner's attention, worst first.
     *
     * @return list<string>
     */
    public function attention(?Request $request = null): array
    {
        $this->site->forgetStored();
        $status = $this->site->status();
        $stale = $status['connected'] && max((int) ($status['account_at'] ?? 0), (int) ($status['last_pull_attempt_at'] ?? 0)) < Carbon::now()->getTimestamp() - 2 * 86400;

        return array_values(array_filter([
            $status['enabled'] ? null : __('Protection is off: SITEINEL_ENABLED or "enabled" in config/siteinel.php is false.'),
            $request !== null && Guard::visitor($request)->claimed !== null ? __('Your visitors come through a proxy or CDN that Siteinel does not know, so they all seem to have its address. Set the trusted proxies of Laravel.') : null,
            $this->site->blocksCountries() && $this->site->plan()->hasCountryFile() && CountryFile::open($this->site->countryPath()) === null ? __('The country file is missing, so only countries that a CDN sends are blocked. It comes within an hour, or run siteinel:countries on each server.') : null,
            $stale ? __('No updates for two days. Check that schedule:run is in cron.') : null,
            isset($status['last_error']) ? __('Last error').': '.$status['last_error'] : null,
            isset($status['last_report_error']) ? __('Last report error').': '.$status['last_report_error'] : null,
        ]));
    }
}
