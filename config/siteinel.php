<?php

use Siteinel\Core\AiAgent\PathRules;

return [

    /*
     * Protection on or off. Turned off here, nothing else can turn it on.
     */
    'enabled' => env('SITEINEL_ENABLED', true),

    /*
     * The site's domain as registered with Siteinel. Null: the host of app.url.
     */
    'domain' => env('SITEINEL_DOMAIN'),

    'api_base' => env('SITEINEL_API_BASE', 'https://api.siteinel.app/api/v1'),

    /*
     * Starting values of the settings. What is saved with Siteinel::saveSettings(), or on a settings
     * screen, is used instead of these.
     */
    'settings' => [
        // Closed to AI bots, written like robots.txt rules. "/" is the whole site, an empty list turns it off.
        'ai_disallowed_paths' => PathRules::WHOLE_SITE,
        // Open to AI bots, as exceptions to the rules above. The longer rule wins.
        'ai_allowed_paths' => [],
        // Answer confirmed bots with 403 instead of a hard captcha.
        'block_confirmed' => false,
        // Answer Google, Bing and other search engines with 403.
        'block_search_engines' => false,
        // Watch how visitors behave, and show a captcha to the ones that act like bots.
        'behavior_check' => true,
        // Five wrong captchas within a day, and none right: 403 for 24 hours.
        'block_failed_captchas' => true,
        // Tell blocked visitors why, that Siteinel protects the site, and where to appeal. Off: "Access denied."
        'blocked_page' => false,
        // Closed to visitors from these countries, by ISO code: ['CN', 'RU']. Search engines still get in.
        'blocked_countries' => [],
        // Answer /llms.txt, /openapi.json and /mcp with decoys where the site has nothing there (https only).
        'decoys' => false,
        // Text to serve at /llms.txt, where the site has nothing there. AI bots may always read it. Empty: nothing.
        'llms_txt' => '',
        // Path of the site's MCP server, such as '/mcp/site'. It is announced at /.well-known/ai-catalog.json then.
        'mcp_path' => '',
    ],

    /*
     * Check only these paths, as in Request::is(), such as ['login', 'checkout*', 'account*']. Every other page
     * is open to everybody, AI included, and gets no check script. Empty: the whole site is checked.
     */
    'only' => [],

    /*
     * Never checked, so nobody is locked out: paths as in Request::is(). Keep this list short.
     * It also wins over "only".
     */
    'except' => ['up', 'login'],

    /*
     * Add the browser check script to every HTML page. With false, put @siteinelScript on each page yourself,
     * or visitors are judged without it.
     */
    'inject_script' => true,

    /*
     * Find the visitor's address behind Cloudflare, or a proxy in the server's own network, when Laravel has no
     * trusted proxies. Set it to false if nothing is in front of the site: made-up headers then count for nothing.
     */
    'detect_proxy' => env('SITEINEL_DETECT_PROXY', true),

    /*
     * A header in which your proxy or CDN sends the visitor's country, such as CloudFront-Viewer-Country or
     * X-Vercel-IP-Country. It counts only when Laravel trusts that proxy. Cloudflare's CF-IPCountry needs no
     * setting. Without a header, the country is looked up in a file from Siteinel (paid plans).
     */
    'country_header' => env('SITEINEL_COUNTRY_HEADER'),

    /*
     * Where that file is kept (about 6 MB). Each server gets its own. Null: storage/app/siteinel-countries.bin.
     */
    'country_file' => env('SITEINEL_COUNTRY_FILE'),

    /*
     * Count every request the check sees, by what became of it, in the cache store. Numbers only. With an
     * account they are sent to Siteinel, so that your dashboard shows all visits.
     */
    'count_visits' => env('SITEINEL_COUNT_VISITS', true),

    /*
     * Cache store for counters and short-lived verdicts. It must be shared by all servers and should be
     * fast: redis, memcached or database. Null: the default store.
     */
    'cache_store' => env('SITEINEL_CACHE_STORE'),

    /*
     * Database connection for the list and the state. Null: the default connection.
     */
    'connection' => env('SITEINEL_DB_CONNECTION'),

    /*
     * Run the updates and reports from Laravel's scheduler. With false, schedule siteinel:sync hourly and
     * siteinel:report every minute yourself.
     */
    'schedule' => true,

];
