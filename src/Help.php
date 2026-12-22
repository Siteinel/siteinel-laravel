<?php

namespace Siteinel\Laravel;

use Illuminate\Support\Facades\Route;
use Siteinel\Core\AiAgent\AiAgents;
use Siteinel\Core\Robots\RobotsCheck;
use Siteinel\Laravel\Storage\DatabaseListStore;

/**
 * The help page: robots.txt, llms.txt and the sitemap by hand, filled in for this site, and who to ask.
 * Nothing is written to disk. Every settings screen shows the same parts in its own design.
 *
 * @phpstan-type Copy array{label: string, text: string}
 * @phpstan-type Link array{label: string, url: string}
 * @phpstan-type Part array{id: string, title: string, text: list<string>, steps: list<string>, copies: list<Copy>, links: list<Link>}
 */
final class Help
{
    public const EMAIL = 'help@siteinel.app';

    /** Names that only robots.txt knows: they switch the AI use of a search crawler off, and never visit. */
    private const ROBOTS_ONLY = ['Google-Extended', 'Applebot-Extended'];

    public function __construct(private Siteinel $site) {}

    /** @return list<Part> */
    public function parts(): array
    {
        $domain = $this->site->domain();
        $appeal = $this->appealUrl();
        $sitemap = $this->sitemapUrl();
        $settings = $this->site->settings();

        return [
            [
                'id' => 'files',
                'title' => __('Files that tell bots about your site'),
                'text' => [__('You do not need any of this for Siteinel to work. These files are for bots that follow the rules, and Siteinel stops the others. Everything below is filled in for your site.')],
                'steps' => [
                    __('Copy the text below into a plain text editor, change what you like, and save it under the name given.'),
                    __('Put the file into the public folder of your application, and into version control, or the next deployment takes it away: :folder', ['folder' => public_path()]),
                    __('If a file with that name is already there, add your lines to it.'),
                ],
                'copies' => [],
                'links' => [],
            ],
            [
                'id' => 'robots',
                'title' => 'robots.txt',
                'text' => [
                    __('Tells bots which pages to leave alone. It is a request: good bots follow it, others do not.'),
                    is_file(public_path('robots.txt')) ? __('Your site has its own robots.txt file. Add the lines you want to it.') : __('Your site has no robots.txt file.'),
                    $this->closedPaths() === [] ? __('There are no rules for AI bots in it, because no URL is closed to them.') : __('The rules for AI bots are the ones you chose for this site. Copy the text again when you change them.'),
                    __('Google-Extended and Applebot-Extended are not visitors. They tell Google and Apple not to use your pages for AI, and do not change your place in their search results.'),
                ],
                'steps' => [],
                'copies' => [['label' => __('robots.txt for this site'), 'text' => $this->robotsTxt()]],
                'links' => [['label' => __('Open yours'), 'url' => url('/robots.txt')]],
            ],
            ...$this->robotsCheck(),
            [
                'id' => 'llms',
                'title' => 'llms.txt',
                'text' => array_values(array_filter([
                    __('A short guide to your site for AI assistants: what it is about and which pages matter. Add one only if you want AI to read your site. It is a proposal, and not every AI company uses it.'),
                    match (true) {
                        $settings['llms_txt'] !== '' && ! is_file(public_path('llms.txt')) => __('Siteinel serves llms.txt for you. No decoy is shown at this address.'),
                        is_file(public_path('llms.txt')) => __('Your site has its own llms.txt file. No decoy is shown at this address.'),
                        isset($this->site->decoys()['llms']) => __('A decoy is shown at this address, and whoever opens it counts as suspicious. Your own file takes its place.'),
                        default => __('Your site has no llms.txt file.'),
                    },
                    __('Siteinel can serve it for you: put the text into "Your llms.txt" under Protection. AI bots may then always read it.'),
                    __('Add your pages, and say in a few words after each link what it is about.'),
                    __('Open the pages in your llms.txt to AI bots as well. While they are closed, AI bots get 403 Forbidden on them.'),
                ])),
                'steps' => [],
                'copies' => [
                    ['label' => __('llms.txt to start from'), 'text' => $settings['llms_txt'] !== '' ? $settings['llms_txt'] : $this->llmsTxt()],
                    ...($settings['llms_txt'] !== '' ? [] : [['label' => __('For a file of your own: add this line under URLs open to AI bots'), 'text' => '/llms.txt']]),
                    ['label' => __('Check it in a terminal on your computer: you should see your text, not "Access denied."'), 'text' => 'curl -A "GPTBot/1.2" '.url('/llms.txt')],
                ],
                'links' => [['label' => __('Open yours'), 'url' => url('/llms.txt')]],
            ],
            [
                'id' => 'mcp',
                'title' => __('MCP server'),
                'text' => [
                    __('An MCP server lets AI assistants do things on your site, such as search it, when you allow them. AI clients find it through a small file, /.well-known/ai-catalog.json, as the MCP standard describes (SEP-2127).'),
                    $settings['mcp_path'] === '' ? __('If your site has one, for example with laravel/mcp, enter its path under Protection, and Siteinel serves the file.') : __('Siteinel serves the file. AI bots may always read it. The server itself decides what they may do.'),
                ],
                'steps' => [],
                'copies' => $settings['mcp_path'] === '' ? [] : [['label' => __('ai-catalog.json as it is served now'), 'text' => (new Files($this->site))->catalog()]],
                'links' => $settings['mcp_path'] === '' ? [] : [['label' => __('Open yours'), 'url' => url(Files::CATALOG)]],
            ],
            [
                'id' => 'sitemap',
                'title' => __('Sitemap'),
                'text' => array_values(array_filter([
                    __('A list of all your public pages for search engines.'),
                    $sitemap === '' ? __('We found no sitemap at /sitemap.xml and none in your robots.txt. Laravel makes none itself: a package such as spatie/laravel-sitemap does.') : null,
                    $settings['block_search_engines'] ? __('You block web search engines, so they cannot read your sitemap or your pages.') : null,
                ])),
                'steps' => [
                    __('Open the address. You should see a list of links.'),
                    __('In Google Search Console, choose your site, then Sitemaps, and paste the address.'),
                    __('In Bing Webmaster Tools, do the same. Other search engines use the Bing index or read robots.txt.'),
                ],
                'copies' => $sitemap === '' ? [] : [
                    ['label' => __('Address of your sitemap'), 'text' => $sitemap],
                    ['label' => __('Line for robots.txt'), 'text' => 'Sitemap: '.$sitemap],
                ],
                'links' => array_values(array_filter([
                    $sitemap === '' ? null : ['label' => __('Open yours'), 'url' => $sitemap],
                    ['label' => 'Google Search Console', 'url' => 'https://search.google.com/search-console/sitemaps'],
                    ['label' => 'Bing Webmaster Tools', 'url' => 'https://www.bing.com/webmasters/sitemaps'],
                ])),
            ],
            [
                'id' => 'proxy',
                'title' => __('Behind a proxy or CDN'),
                'text' => [
                    __('A proxy or CDN, such as Cloudflare, stands between your visitors and your server. Siteinel has to know the address of the visitor, not that of the proxy.'),
                    __('Siteinel sees you at this address: :ip', ['ip' => Guard::visitor(request())->address]),
                    __('Siteinel recognizes Cloudflare, and proxies in the network of your server, by their address. It does not believe a forwarded address from anywhere else, because any visitor can write one.'),
                ],
                'steps' => [
                    __('Look up your own address, for example by searching the web for "what is my IP". It should be the one above.'),
                    __('If it is another one, set the trusted proxies of Laravel in bootstrap/app.php.'),
                    __('If nothing is in front of your site, add the line below to .env. A bot can then gain nothing from a made-up header.'),
                ],
                'copies' => [
                    ['label' => __('Line for .env, only without a proxy'), 'text' => 'SITEINEL_DETECT_PROXY=false'],
                ],
                'links' => [['label' => __('Trusted proxies in the Laravel documentation'), 'url' => 'https://laravel.com/docs/requests#configuring-trusted-proxies']],
            ],
            [
                'id' => 'contact',
                'title' => __('Get help'),
                'text' => array_values(array_filter([
                    __('Write to us at :email. Tell us your domain and what you expected to happen.', ['email' => self::EMAIL]),
                    __('You, or the person who was blocked, can appeal the block of an IP address or a user agent. The Siteinel team looks at every appeal.'),
                    $this->site->connected() ? null : __('Without a Siteinel account, the team cannot lift a block on your site for you. A block after five wrong captchas ends after 24 hours, and you can end it here.'),
                ])),
                'steps' => [],
                'copies' => [[
                    'label' => __('Text for the person who was blocked'),
                    'text' => __("You could not open :site? Our bot protection may have blocked you by mistake. Please fill in this form, and a person will look at it: :url\nOpen it with the same device and connection, so that it can fill in your IP address.", ['site' => $domain, 'url' => $appeal]),
                ]],
                'links' => [
                    ['label' => self::EMAIL, 'url' => 'mailto:'.self::EMAIL.'?subject='.rawurlencode('Siteinel '.Siteinel::client()[1].': '.$domain)],
                    ['label' => __('Open the appeal form'), 'url' => $appeal],
                    ['label' => __('Open the guides'), 'url' => BlockedPage::siteinelUrl().'/docs'],
                ],
            ],
        ];
    }

    /** @return list<Part> What is wrong with the robots.txt on the server, or could be better. Nothing without a file. */
    private function robotsCheck(): array
    {
        $file = public_path('robots.txt');
        if (! is_readable($file)) {
            return [];
        }
        $findings = RobotsCheck::check(
            (string) file_get_contents($file, false, null, 0, RobotsCheck::MAX_BYTES + 1),
            $this->agents(),
            $this->closedPaths(),
            array_values($this->site->decoys()),
            true,
            $this->sitemapUrl(),
            $this->openPaths(),
        );

        return [[
            'id' => 'robots-check',
            'title' => __('Check of your robots.txt'),
            'text' => [
                __('This is the file on your server. Siteinel only reads it, and never changes it.'),
                $findings === [] ? __('Nothing to improve.') : __('To fix it, change the file on your server. The text above shows a whole file for this site to start from.'),
            ],
            'steps' => array_map(RobotsReport::line(...), $findings),
            'copies' => [],
            'links' => [],
        ]];
    }

    /** @return list<string> What AI bots may read, with the files that are served to them. */
    private function openPaths(): array
    {
        return array_values(array_unique([...$this->site->settings()['ai_allowed_paths'], ...(new Files($this->site))->paths()]));
    }

    /** Form for visitors who were blocked by mistake. */
    public function appealUrl(): string
    {
        return BlockedPage::appealUrl($this->site->domain());
    }

    /** A whole robots.txt for this site, with the rules it has for AI bots. */
    public function robotsTxt(): string
    {
        $disallow = static fn (string $rule): string => 'Disallow: '.$rule;
        $decoys = array_map($disallow, array_values($this->site->decoys()));
        $groups = [implode("\n", ['User-agent: *', ...($decoys === [] ? ['Disallow:'] : $decoys)])];
        $closed = $this->closedPaths();
        if ($closed !== []) {
            $groups[] = implode("\n", [
                ...array_map(static fn (string $name): string => 'User-agent: '.$name, $this->agents()),
                ...array_map($disallow, $closed),
                ...array_map(static fn (string $rule): string => 'Allow: '.$rule, $this->openPaths()),
                // A bot with a group of its own does not read the group for everybody.
                ...(in_array('/', $closed, true) ? [] : $decoys),
            ]);
        }
        $sitemap = $this->sitemapUrl();

        return implode("\n\n", [...$groups, ...($sitemap === '' ? [] : ['Sitemap: '.$sitemap])]);
    }

    /** An llms.txt with the name of this site, for the owner to fill in. */
    public function llmsTxt(): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) config('app.name'))));

        return '# '.($name !== '' ? $name : $this->site->domain())."\n\n> ".__('Say here in one sentence what your site is about.')."\n\n## ".__('Pages')."\n\n- [".__('Home').']('.url('/').')';
    }

    /** The sitemap that robots.txt announces, or the one at the usual address. Empty when there is none. */
    public function sitemapUrl(): string
    {
        $file = public_path('robots.txt');
        if (preg_match('~^\s*Sitemap:\s*(https?://\S+)~mi', is_readable($file) ? (string) file_get_contents($file, false, null, 0, 512 * 1024) : '', $found) === 1) {
            return $found[1];
        }
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->uri() === 'sitemap.xml') {
                return url('/sitemap.xml');
            }
        }

        return is_file(public_path('sitemap.xml')) ? url('/sitemap.xml') : '';
    }

    /**
     * What is closed to AI bots, as robots.txt rules. On a site where only some paths are checked, the rest
     * is open whatever the rules say.
     *
     * @return list<string>
     */
    private function closedPaths(): array
    {
        $closed = $this->site->settings()['ai_disallowed_paths'];
        $only = $this->site->only();
        if ($only === [] || ! in_array('/', $closed, true)) {
            return $closed;
        }

        return array_values(array_unique(array_map(static fn (string $path): string => '/'.rtrim(ltrim($path, '/'), '*'), $only)));
    }

    /** @return list<string> The AI bots of this release, those that came with the list, and the two that only robots.txt knows. */
    private function agents(): array
    {
        $names = [];
        foreach ([...array_merge(...array_values(AiAgents::OPERATORS)), ...self::ROBOTS_ONLY, ...(array) ($this->site->stored(DatabaseListStore::HEADER)['ai_agents'] ?? [])] as $name) {
            if (is_string($name) && preg_match('/^[A-Za-z0-9._-]+$/', $name) === 1) {
                $names[strtolower($name)] ??= $name;
            }
        }

        return array_values($names);
    }
}
