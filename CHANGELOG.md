# Changelog

## 0.1.0-beta.4

- First public release, licensed under GPL-2.0-or-later.
- Support is at help@siteinel.app.

## 0.1.0-beta.3

- Five wrong captchas within 24 hours, and none right, block an address for 24 hours (`block_failed_captchas`). You or the Siteinel team can end the block sooner.
- Finds the visitor behind Cloudflare and proxies in the server's own network without trusted proxies (`detect_proxy`). A made-up header no longer switches off the block after wrong captchas.
- Blocked visitors can get a page that says why, that Siteinel protects the site, and where to appeal. It is off until you turn on `blocked_page`.
- Block visitors by country (`blocked_countries`), on every plan when the country comes from Cloudflare or a header you name (`country_header`). On paid plans it also comes from a file that `siteinel:countries` fetches. The file is made from DB-IP Lite.
- User agents that the Siteinel team chose always get a captcha.
- All requests are counted by what became of them, and the numbers go to your account once an hour (`count_visits`). No addresses.
- `llms_txt` serves a text of yours at /llms.txt, and `mcp_path` announces your MCP server at /.well-known/ai-catalog.json. What your site has at these addresses wins.
- The help checks the robots.txt on your server, and says what is wrong with it or could be better.
- For settings screens: 30 days of all requests by what became of them (`VisitReport`).
- All texts for owners are also in German, Spanish, French, Italian, Japanese and Brazilian Portuguese.
- `Siteinel::letPass()` lets visitors pass that your site knows, such as a bot with a key of yours.
- Address, user agent and behavior are judged together: tools such as Go-http-client have a lower speed limit, several different tools from one address count as a sign, and an address that the list says to watch needs less for a captcha.
- The check script keeps count from page to page, so software that clicks once per page, or opens page after page without a touch, is caught.
- `only` in `config/siteinel.php` checks some paths and leaves the rest of the site open to everybody.
- Visits refused because their address is on the list are reported to your account, once an hour per address.
- Captcha answers sent from another website are ignored.
- For settings screens: help with robots.txt, llms.txt and the sitemap (`Help`), what needs attention (`StatusReport::attention()`), numbers per day, and recent blocks.
- Settings that are missing from a cached or own `config/siteinel.php` get their default.
- A failed count or report no longer opens a page that is closed.

Run `php artisan migrate` after the update: there is a new table, `siteinel_failed_captchas`.

## 0.1.0-beta.2

`Siteinel::leaveAlone()` can be called while the application starts, also without an application key.

## 0.1.0-beta.1

First beta: user agent, IP and behavior checks, local and App captchas, escalation, decoys, account and list updates, signed pushes, behavior reports, and five Artisan commands.
