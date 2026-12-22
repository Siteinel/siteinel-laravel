# Siteinel for Laravel (beta)

> **Not released yet.** The code comes with the first release, and the commands below work from then on.

[![Tests](https://github.com/Siteinel/siteinel-laravel/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/Siteinel/siteinel-laravel/actions/workflows/tests.yml)
[![Release](https://img.shields.io/github/v/release/Siteinel/siteinel-laravel?include_prereleases)](https://github.com/Siteinel/siteinel-laravel/releases)
[![License: GPL v2 or later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue.svg)](LICENSE.txt)

Keeps AI bots out of a Laravel site. Every request is checked on your own server, in this order:

1. **User agent.** Bots that say they are AI (GPTBot, ClaudeBot, DeepSeek and others) get 403 on the URLs you closed to them.
2. **IP address.** Listed bots get a captcha, or 403 when you choose that.
3. **Behavior.** Visitors that act like a bot get a captcha, also when their name and address look normal.

Five wrong captchas within a day, and none right, close the site to an address for 24 hours. With the setting `blocked_page`, which is off at first, blocked visitors get a page that says why and where to appeal.

It uses the same core as the [WordPress plugin](https://github.com/Siteinel/siteinel-wp). A visit costs two small database queries and a few cache calls. If anything fails, visitors get the page.

## Requirements

PHP 8.5 with sodium, Laravel 12 or 13, a database, and a cache that all servers share.

## Install

```bash
composer require siteinel/laravel:^0.1@beta
php artisan migrate
php artisan siteinel:status
```

The site is protected from here on. An account adds list updates:

```bash
php artisan siteinel:connect BCDF-2345
```

The code is in your Siteinel account, under Domains. Updates and reports run from Laravel's scheduler, so `schedule:run` must be in cron.

Behind a CDN or load balancer, set Laravel's [trusted proxies](https://laravel.com/docs/requests#configuring-trusted-proxies). Without them, Siteinel recognizes Cloudflare, and proxies in the server's own network, by their address. Behind any other proxy, every visitor seems to have its address. If nothing is in front of your site, set `SITEINEL_DETECT_PROXY=false`.

## Settings

`php artisan vendor:publish --tag=siteinel-config` gives you `config/siteinel.php`, with an explanation of each value. Settings can also be saved while the site runs:

```php
use Siteinel\Laravel\Facades\Siteinel;

Siteinel::saveSettings(['ai_allowed_paths' => ['/blog/'], 'block_confirmed' => true]);
```

Saved settings are used instead of the ones in the config file. For a settings screen, install [`siteinel/laravel-ui`](https://github.com/Siteinel/siteinel-laravel-ui).

### Protect only a part of the site

```php
// config/siteinel.php
'only' => ['login', 'checkout*', 'account*'],
'except' => ['up'],
```

Only these paths are checked then. Everything else is open to everybody, AI included. `except` wins over `only`, and `login` is in it by default: take it out to protect the login page.

### Files for AI

`llms_txt` holds a text that is served at `/llms.txt`. `mcp_path`, such as `/mcp/site`, announces your MCP server at `/.well-known/ai-catalog.json`. AI bots may always read both. A file or route of your own at the address wins.

### People who are bad at captchas

```php
Siteinel::failedCaptchas()->recent(time());     // blocks of the last week, with IP address and user agent
Siteinel::resetAddress('203.0.113.7', time());  // treat the address like any other again
```

To count wrong captchas per address, the table `siteinel_failed_captchas` keeps the IP address, user agent and path of the last wrong answer, for at most eight days.

## Commands

| Command | What it does |
| --- | --- |
| `siteinel:status` | Shows plan, list and the last 30 days. `--push` also asks for a test push |
| `siteinel:connect {code}` | Connects the site to your account |
| `siteinel:disconnect` | Forgets the account; the bundled list stays in use |
| `siteinel:sync` | Fetches updates that are due (hourly). `--now` does not wait |
| `siteinel:report` | Sends behavior reports that are due (every minute) |

## Good to know

- `login` and `up` are never checked, so you cannot lock yourself out. Add your own paths to `except`. `SITEINEL_ENABLED=false` turns everything off.
- The browser check script is added to HTML pages. It follows your CSP nonce from `Vite::useCspNonce()`. With `inject_script` off, put `@siteinelScript` before `</body>`.
- Files in `public/` are sent by the web server, so Siteinel does not see them.
- A page cache or CDN in front of Laravel answers before Siteinel can. Do not let it cache pages that bots must not read.
- Redirecting http to https is not part of this package: your web server or `URL::forceHttps()` does that.

## Support

- Help with your site or account: [help@siteinel.app](mailto:help@siteinel.app)
- A bug or an idea: [open an issue](https://github.com/Siteinel/siteinel-laravel/issues). Leave out IP addresses, keys and setup codes.
- **A security problem, or a way past the protection:** please [report it privately](https://github.com/Siteinel/siteinel-laravel/security/advisories/new), or write to [help@siteinel.app](mailto:help@siteinel.app) with "Security" in the subject.

## Contribute

Make a `bug/…` or `feature/…` branch from **`dev`** in your fork, and open a pull request into `dev`. Setup and rules: [CONTRIBUTING.md](.github/CONTRIBUTING.md).

## License

[GPL-2.0-or-later](LICENSE.txt). A service by [Excellent InGenuity LLC](https://excellentingenuity.com).
