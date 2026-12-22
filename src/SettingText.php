<?php

namespace Siteinel\Laravel;

/** What the settings are called and what they do, so every settings screen says the same. */
final class SettingText
{
    /** @return array<string, array{label: string, help: string}> Settings with one rule per line. */
    public static function paths(): array
    {
        return [
            'ai_disallowed_paths' => [
                'label' => __('URLs closed to AI bots'),
                'help' => __('Bots that say they are AI (GPTBot, ClaudeBot, PerplexityBot and others) always get 403 Forbidden here. One rule per line, written as in robots.txt: "/" is the whole site, "/members/" is that section, "/*.pdf$" is every PDF. Leave empty to turn this check off.'),
            ],
            'ai_allowed_paths' => [
                'label' => __('URLs open to AI bots'),
                'help' => __('Exceptions, for example "/blog/" or "/api/v1/docs". When a URL matches both lists, the longer rule wins. Addresses listed for bad behavior are still challenged here.'),
            ],
        ];
    }

    /** @return array{label: string, help: string, without_file: string, credit: string, credit_url: string} The countries this site is closed to. */
    public static function countries(): array
    {
        return [
            'label' => __('Block countries'),
            'help' => __('Visitors from these countries get 403 Forbidden, also after a captcha. Verified search engines still get in. The country of an address is an estimate, and a VPN hides it.'),
            'without_file' => __('On your plan, this works when Cloudflare or another CDN sends the country of a visitor. On paid plans, Siteinel also looks the address up on your server, so it works without a CDN.'),
            'credit' => __('IP Geolocation by DB-IP'),
            'credit_url' => 'https://db-ip.com',
        ];
    }

    /** @return array<string, array{label: string, help: string, lines: int}> Settings that are text of the owner. */
    public static function texts(): array
    {
        return [
            'llms_txt' => [
                'label' => __('Your llms.txt'),
                'help' => __('A short guide to your site for AI assistants, in Markdown. Siteinel serves it at /llms.txt, and AI bots may always read it. A file or route of your own at this address wins. Leave empty to serve nothing. There is a text to start from under Help.'),
                'lines' => 8,
            ],
            'mcp_path' => [
                'label' => __('Path of your MCP server'),
                'help' => __('For example "/mcp/site". Siteinel then serves /.well-known/ai-catalog.json, where AI clients look for it. The server itself decides what they may do. Leave empty if your site has none.'),
                'lines' => 1,
            ],
        ];
    }

    /** @return array<string, array{label: string, help: string}> Settings that are on or off. */
    public static function switches(): array
    {
        return [
            'behavior_check' => [
                'label' => __('Show a captcha to visitors that behave like a bot'),
                'help' => __('Catches agents that hide behind a normal browser name and an unlisted address. Adds a small script to your pages that sends five numbers and the page path to your own site. It never reads text, keystrokes or form data.'),
            ],
            'block_failed_captchas' => [
                'label' => __('Block after five wrong captchas'),
                'help' => __('An address that gets five captchas wrong within a day, and none right, gets 403 Forbidden for 24 hours. Search engines are never blocked by this, and neither are visitors who passed a captcha.'),
            ],
            'blocked_page' => [
                'label' => __('Siteinel page for blocked visitors'),
                'help' => __('Tells blocked visitors why, that Siteinel protects this site, and where to appeal if it is a mistake. The link to siteinel.app contains your domain, the IP address of the visitor and the reason. When off, they only read "Access denied."'),
            ],
            'block_confirmed' => [
                'label' => __('Block confirmed bots with 403 Forbidden'),
                'help' => __('Otherwise they get a hard captcha. Applies only to addresses Siteinel has confirmed as bots.'),
            ],
            'block_search_engines' => [
                'label' => __('Block web search engines'),
                'help' => __('Google, Bing and others then get 403 Forbidden on every URL except robots.txt, and your pages drop out of search results.'),
            ],
            'decoys' => [
                'label' => __('Serve decoy pages that only AI agents look for'),
                'help' => __('/llms.txt, /openapi.json and /mcp. They contain nothing real and never replace a page your site has at that address. Works over https.'),
            ],
        ];
    }
}
