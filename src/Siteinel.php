<?php

namespace Siteinel\Laravel;

use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Siteinel\Core\AiAgent\PathRules;
use Siteinel\Core\Api\ApiClient;
use Siteinel\Core\Api\ClientConfig;
use Siteinel\Core\Api\Transport;
use Siteinel\Core\Country\Countries;
use Siteinel\Core\Decision\Plan;
use Siteinel\Core\Ip\IpAddress;
use Siteinel\Core\IpList\IpList;
use Siteinel\Laravel\Storage\Activity;
use Siteinel\Laravel\Storage\DatabaseListStore;
use Siteinel\Laravel\Storage\DatabaseStateStore;
use Siteinel\Laravel\Storage\FailedCaptchas;
use Siteinel\Laravel\Storage\Suspects;
use Siteinel\Laravel\Storage\Visits;
use Throwable;

/**
 * What this site knows about itself: settings, account, plan and list. One instance per request, which
 * reads all of it with one query.
 */
final class Siteinel
{
    public const VERSION = '0.1.0-beta.4';

    public const SCRIPT_PATH = 'siteinel/check.js';

    public const PUSH_PATH = 'siteinel/push';

    public const SETTINGS = 'siteinel.settings';

    public const ACCOUNT = 'siteinel.account';

    public const STATUS = 'siteinel.status';

    public const APP_KEYS = 'siteinel.app_keys';

    /** @var array{string, string} Client type and version, as the App knows them. */
    private static array $client = ['laravel', self::VERSION];

    /** @var (Closure(Request): bool)|null */
    private static ?Closure $lets = null;

    /** @var array<string, mixed>|null */
    private ?array $stored = null;

    public function __construct(
        private Config $config,
        private CacheFactory $caches,
        private DatabaseStateStore $state,
        private DatabaseListStore $lists,
        private Transport $transport,
    ) {}

    /** For a product built on this package. */
    public static function useClient(string $type, string $version): void
    {
        self::$client = [$type, $version];
    }

    /**
     * Paths the check must leave alone, such as a settings screen: its owner must never be locked out.
     *
     * @param  string  ...$patterns  As in Request::is().
     */
    public static function leaveAlone(string ...$patterns): void
    {
        // Runs while the application starts, so it must not need a key or a database yet.
        config(['siteinel.except' => array_values(array_unique([...(array) config('siteinel.except', []), ...$patterns]))]);
    }

    /**
     * Visitors the site knows and lets pass without a check, such as a bot with a key of the site.
     *
     * @param  (Closure(Request): bool)|null  $known  Runs before routing and sessions: judge by the request alone.
     */
    public static function letPass(?Closure $known): void
    {
        self::$lets = $known;
    }

    public static function lets(Request $request): bool
    {
        try {
            return self::$lets !== null && (self::$lets)($request);
        } catch (Throwable $e) {
            report($e);

            return false; // Checked like anybody else.
        }
    }

    /** @return array{string, string} */
    public static function client(): array
    {
        return self::$client;
    }

    public function enabled(): bool
    {
        return (bool) $this->config->get('siteinel.enabled', true);
    }

    /** @return array{ai_disallowed_paths: list<string>, ai_allowed_paths: list<string>, block_confirmed: bool, block_search_engines: bool, behavior_check: bool, block_failed_captchas: bool, blocked_page: bool, blocked_countries: list<string>, decoys: bool, llms_txt: string, mcp_path: string} */
    public function settings(): array
    {
        $saved = $this->stored(self::SETTINGS);
        $values = $saved + (array) $this->config->get('siteinel.settings', []);

        return [
            'ai_disallowed_paths' => self::pathRules($values['ai_disallowed_paths'] ?? PathRules::WHOLE_SITE),
            'ai_allowed_paths' => self::pathRules($values['ai_allowed_paths'] ?? []),
            'block_confirmed' => (bool) ($values['block_confirmed'] ?? false),
            'block_search_engines' => (bool) ($values['block_search_engines'] ?? false),
            'behavior_check' => (bool) ($values['behavior_check'] ?? true),
            'block_failed_captchas' => (bool) ($values['block_failed_captchas'] ?? true),
            'blocked_page' => (bool) ($values['blocked_page'] ?? false),
            'blocked_countries' => Countries::codes($values['blocked_countries'] ?? []),
            'decoys' => (bool) ($values['decoys'] ?? false),
            'llms_txt' => self::text($values['llms_txt'] ?? ''),
            'mcp_path' => self::path($values['mcp_path'] ?? ''),
        ];
    }

    /**
     * Save settings; the ones left out keep their value.
     *
     * @param  array<string, mixed>  $values  Keys of settings(). Paths may be a list, or text with one rule per line.
     */
    public function saveSettings(array $values): void
    {
        $known = $this->settings();
        $new = array_intersect_key($values, $known);
        foreach ($new as $key => $value) {
            $new[$key] = match (true) {
                $key === 'blocked_countries' => Countries::codes($value),
                $key === 'llms_txt' => self::text($value),
                $key === 'mcp_path' => self::path($value),
                is_array($known[$key]) => self::pathRules($value),
                default => (bool) $value,
            };
        }
        $this->put(self::SETTINGS, $new + $known);
    }

    /**
     * robots.txt-style rules: trimmed, unique, each starting with "/" or "*".
     *
     * @return list<string>
     */
    public static function pathRules(mixed $value): array
    {
        $lines = is_array($value) ? array_filter($value, is_string(...)) : (preg_split('/[\r\n]+/', is_string($value) ? $value : '') ?: []);
        $rules = [];
        foreach ($lines as $line) {
            $rule = (string) preg_replace('/[\x00-\x1f\x7f]/', '', trim($line));
            if ($rule !== '') {
                $rules[] = in_array($rule[0], ['/', '*'], true) ? $rule : '/'.$rule;
            }
        }

        return array_values(array_unique($rules));
    }

    /** Text of the owner, without control characters. */
    private static function text(mixed $value): string
    {
        $text = is_string($value) && mb_check_encoding($value, 'UTF-8') ? str_replace(["\r\n", "\r"], "\n", $value) : '';

        return trim(mb_substr((string) preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/', '', $text), 0, 20000));
    }

    /** One path of this site, starting with "/", or empty. */
    private static function path(mixed $value): string
    {
        $path = is_string($value) ? trim($value) : '';

        return $path === '' || preg_match('~^/?[A-Za-z0-9._\~/-]{1,200}$~', $path) !== 1 ? '' : '/'.ltrim($path, '/');
    }

    public function connected(): bool
    {
        return isset($this->stored(self::ACCOUNT)['domain']);
    }

    public function plan(): Plan
    {
        return Plan::tryFrom((string) ($this->stored(self::ACCOUNT)['plan'] ?? '')) ?? Plan::NoAccount;
    }

    /** @return array<string, mixed> As the App sent it, empty without an account. */
    public function account(): array
    {
        return $this->stored(self::ACCOUNT);
    }

    /** The host this site is registered under, or will be. */
    public function domain(): string
    {
        $host = $this->stored(self::ACCOUNT)['domain'] ?? $this->config->get('siteinel.domain') ?? parse_url((string) $this->config->get('app.url'), PHP_URL_HOST);

        return strtolower(is_string($host) ? $host : '');
    }

    /** The list entries for one address, with the policy and all agent names. */
    public function listFor(string $ip): ?IpList
    {
        $header = $this->stored(DatabaseListStore::HEADER);

        return $this->lists->forIp($ip, $header === [] ? null : $header);
    }

    /** Signs captchas and allow cookies. Follows APP_KEY, so it never has to be stored. */
    public function secret(): string
    {
        return hash_hmac('sha256', 'siteinel', (string) $this->config->get('app.key'));
    }

    public function cache(): Repository
    {
        return $this->caches->store($this->config->get('siteinel.cache_store'));
    }

    public function api(): ApiClient
    {
        [$type, $version] = self::$client;

        return new ApiClient(new ClientConfig((string) $this->config->get('siteinel.api_base'), $this->domain(), $type, $version), $this->transport, $this->state);
    }

    public function activity(): Activity
    {
        return new Activity($this->state);
    }

    public function failedCaptchas(): FailedCaptchas
    {
        return new FailedCaptchas($this->state);
    }

    public function visits(): Visits
    {
        return new Visits($this->cache());
    }

    public function countryPath(): string
    {
        $path = $this->config->get('siteinel.country_file');

        return is_string($path) && $path !== '' ? $path : storage_path('app/siteinel-countries.bin');
    }

    /** Whether this site refuses visitors by country. Without the country file, only those whose country a CDN sends. */
    public function blocksCountries(): bool
    {
        return $this->settings()['blocked_countries'] !== [];
    }

    public function suspects(): Suspects
    {
        return new Suspects($this->cache(), $this->secret());
    }

    /** Whether any address may be blocked for wrong captchas at the moment. */
    public function hasCaptchaBlocks(int $now): bool
    {
        $this->stored(FailedCaptchas::LAST_UNTIL);

        return (int) ($this->stored[FailedCaptchas::LAST_UNTIL] ?? 0) > $now;
    }

    /**
     * Treat an address like any other again: forget its wrong captchas, the block that followed and the
     * suspicion, up to a moment. What came later stays.
     *
     * @throws InvalidArgumentException when it is not an IP address
     */
    public function resetAddress(string $ip, int $at): void
    {
        if (IpAddress::tryParse($ip) === null) {
            throw new InvalidArgumentException('Not an IP address.');
        }
        $this->failedCaptchas()->reset($ip, $at);
        $this->suspects()->reset($ip, $at);
    }

    /**
     * The only paths that are checked, as in Request::is(). Empty: all of them.
     *
     * @return list<string>
     */
    public function only(): array
    {
        return array_values(array_filter((array) $this->config->get('siteinel.only', []), is_string(...)));
    }

    /** Into the log, but once in five minutes: every request may fail the same way. */
    public function note(Throwable $e): void
    {
        try {
            if ($this->cache()->add('siteinel:error', 1, 300)) {
                report($e);
            }
        } catch (Throwable) {
            // The cache is down too.
        }
    }

    /** @return array<string, mixed> For a status screen. */
    public function status(): array
    {
        $header = $this->stored(DatabaseListStore::HEADER);

        return $this->stored(self::STATUS) + [
            'enabled' => $this->enabled(),
            'connected' => $this->connected(),
            'domain' => $this->domain(),
            'plan' => $this->plan()->value,
            'list' => $header === [] ? null : [
                'version' => $header['version'],
                'bundled' => (bool) ($header['bundled'] ?? false),
                'block' => (int) ($header['counts']['block'] ?? 0),
                'allow' => (int) ($header['counts']['allow'] ?? 0),
                'agents' => count($header['ai_agents'] ?? []),
            ],
            'robots_lines' => $this->missingRobotsLines(),
        ];
    }

    /** @return array<string, string> Decoy kind => path: none while off, and none on URLs the owner opened to AI. */
    public function decoys(): array
    {
        $settings = $this->settings();
        $open = new PathRules($settings['ai_allowed_paths']);
        $closed = new PathRules($settings['ai_disallowed_paths']);

        $only = $this->only();

        // A real file is no decoy.
        $real = [$settings['mcp_path'], ...($settings['llms_txt'] !== '' ? [Files::LLMS] : [])];

        return array_filter($settings['decoys'] ? Decoy::PATHS : [], static function (string $path) use ($open, $closed, $only, $real): bool {
            if (in_array($path, $real, true)) {
                return false;
            }
            if ($only !== [] && ! Str::is($only, ltrim($path, '/'))) {
                return false;
            }
            $match = $open->longestMatch($path);

            return $match === 0 || $match < $closed->longestMatch($path);
        });
    }

    /** Lines to add to public/robots.txt, so that well-behaved crawlers stay away from the decoys. */
    public function missingRobotsLines(): string
    {
        $file = public_path('robots.txt');
        preg_match_all('/^\s*Disallow:\s*(\S+)/mi', is_readable($file) ? (string) file_get_contents($file, false, null, 0, 512 * 1024) : '', $found);
        $missing = array_diff($this->decoys(), $found[1]);

        return $missing === [] ? '' : "User-agent: *\nDisallow: ".implode("\nDisallow: ", $missing);
    }

    /** The browser check, for pages built without inject_script. */
    public function script(): HtmlString
    {
        if (! $this->enabled() || ! $this->settings()['behavior_check']) {
            return new HtmlString('');
        }
        $base = request()->getBaseUrl();
        $nonce = app(Vite::class)->cspNonce();

        return new HtmlString('<script src="'.e($base.'/'.self::SCRIPT_PATH.'?v='.self::VERSION).'" data-url="'.e($base.'/?'.Guard::REPORT_FIELD.'=1').'" '.Guard::SCRIPT_MARK.' defer'.($nonce === null ? '' : ' nonce="'.e($nonce).'"').'></script>');
    }

    /** Whether a path is one of the site's own that is never checked. */
    public static function isOwnPath(string $path): bool
    {
        return Str::is([self::SCRIPT_PATH, self::PUSH_PATH], trim($path, '/'));
    }

    /** @return array<string, mixed> */
    public function stored(string $key): array
    {
        $this->stored ??= $this->state->many([self::SETTINGS, self::ACCOUNT, self::STATUS, DatabaseListStore::HEADER, FailedCaptchas::LAST_UNTIL]);

        return is_array($this->stored[$key] ?? null) ? $this->stored[$key] : [];
    }

    /** @param  array<string, mixed>  $value */
    public function put(string $key, array $value): void
    {
        $this->state->set($key, $value);
        $this->forgetStored();
    }

    /** @param  array<string, mixed>  $values  Added to the status. */
    public function record(array $values): void
    {
        $this->forgetStored();
        $this->put(self::STATUS, array_merge($this->stored(self::STATUS), $values));
    }

    public function forgetStored(): void
    {
        $this->stored = null;
    }
}
