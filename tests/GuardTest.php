<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Siteinel\Core\Behavior\Detection;
use Siteinel\Laravel\Siteinel;
use Siteinel\Laravel\Storage\DatabaseListStore;

const CHROME = ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36', 'Accept-Language' => 'en', 'Sec-Fetch-Mode' => 'navigate'];

/** A list with one blocked range of each kind, as the App would deliver it. */
function holdList(array $change = []): void
{
    app(DatabaseListStore::class)->save($change + [
        'version' => 5, 'generated_at' => '2026-12-18T00:00:00Z', 'scope' => 'full',
        'block' => [
            ['cidr' => '203.0.113.0/24', 'confidence' => 0.99, 'category' => 'ai_crawler', 'confirmed' => true],
            ['cidr' => '198.51.100.0/24', 'confidence' => 0.8, 'category' => 'scraper', 'confirmed' => false],
            ['cidr' => '2001:db8:1::/48', 'confidence' => 0.8, 'category' => 'scraper', 'confirmed' => false],
        ],
        'allow' => [], 'policy' => ['version' => 1, 'cutoffs' => ['mid' => 0.4, 'high' => 0.7, 'confirmed' => 0.95]], 'ai_agents' => ['NewAiBot'],
    ]);
    app(Siteinel::class)->forgetStored();
}

function from(string $ip, array $headers = CHROME): array
{
    test()->withServerVariables(['REMOTE_ADDR' => $ip]);

    return $headers;
}

test('a reader gets the page, with the check script on it', function () {
    $this->get('/', from('8.8.4.4'))->assertOk()->assertSee('<h1>Home</h1>', false)->assertSee('/siteinel/check.js?v=', false)->assertSee('data-url="/?siteinel_signal=1"', false);
    $this->get('/data', from('8.8.4.4'))->assertOk()->assertExactJson(['ok' => true]);
    $this->get('/siteinel/check.js')->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=utf-8');
});

test('bots that name themselves are refused, from the first visit on', function (string $agent) {
    $this->get('/blog/one', from('8.8.4.4', ['User-Agent' => $agent]))->assertForbidden()->assertHeader('X-Siteinel', 'block')->assertSee('Access denied.');
    expect(app(Siteinel::class)->activity()->totals()['blocked'])->toBe(1);
})->with(['GPTBot/1.2', 'Mozilla/5.0 (compatible; ClaudeBot/1.0; +claudebot@anthropic.com)', 'PerplexityBot/1.0', 'DeepSeekBot/1.0']);

test('a page that does not exist is closed to AI too, and robots.txt is not', function () {
    $this->get('/nothing', from('8.8.4.4', ['User-Agent' => 'GPTBot/1.2']))->assertForbidden();
    $this->get('/robots.txt', from('8.8.4.4', ['User-Agent' => 'GPTBot/1.2']))->assertNotFound();
});

test('URL rules open and close parts of the site, however the address is spelled', function () {
    app(Siteinel::class)->saveSettings(['ai_disallowed_paths' => "/\n", 'ai_allowed_paths' => '/blog/']);
    $bot = ['User-Agent' => 'GPTBot/1.2'];
    $this->get('/blog/one', from('8.8.4.4', $bot))->assertOk();
    foreach (['/', '/data', '/%64ata', '/blog/../data', '/BLOG/../data'] as $closed) {
        expect($this->get($closed, from('8.8.4.4', $bot))->status())->toBe(403, $closed);
    }

    app(Siteinel::class)->saveSettings(['ai_disallowed_paths' => ['/data'], 'ai_allowed_paths' => []]);
    $this->get('/', from('8.8.4.4', $bot))->assertOk();
    $this->get('/data?x=1', from('8.8.4.4', $bot))->assertForbidden();
    $this->call('GET', '/index.php/data', [], [], [], ['REMOTE_ADDR' => '8.8.4.4', 'HTTP_USER_AGENT' => 'GPTBot/1.2', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => '/var/www/index.php'])->assertForbidden();
});

test('listed addresses get a captcha, confirmed bots 403 when the owner says so', function () {
    holdList();
    $this->get('/', from('198.51.100.7'))->assertForbidden()->assertHeader('X-Siteinel', 'challenge')->assertSee('siteinel_l0_token', false);
    $this->get('/', from('2001:db8:1::5'))->assertHeader('X-Siteinel', 'challenge');
    $this->get('/', from('203.0.113.5'))->assertHeader('X-Siteinel', 'challenge');
    $this->get('/', from('2001:db8:2::5'))->assertOk();
    app(Siteinel::class)->saveSettings(['block_confirmed' => true]);
    $this->get('/', from('203.0.113.5'))->assertHeader('X-Siteinel', 'block');
    $this->get('/', from('8.8.4.4', ['User-Agent' => 'NewAiBot/1.0']))->assertHeader('X-Siteinel', 'block');
});

test('the right answer to the captcha opens the site, once and for that address only', function () {
    holdList();
    $this->travelTo(now()->startOfSecond());
    $html = $this->get('/blog/one', from('198.51.100.7'))->getContent();
    preg_match('~name="siteinel_l0_token" value="([^"]+)"~', $html, $token);
    preg_match_all('~name="siteinel_l0_answer" value="([^"]+)"~', $html, $answers);
    $this->travel(3)->seconds();

    // Of the six choices one is right. The first answer to a captcha is the only one that counts.
    $passed = null;
    foreach ($answers[1] as $answer) {
        Cache::flush();
        // Five wrong ones would close the site before the last try.
        DB::table('siteinel_failed_captchas')->delete();
        $response = $this->post('https://example.com/blog/one', ['siteinel_l0_token' => html_entity_decode($token[1]), 'siteinel_l0_answer' => html_entity_decode($answer)], from('198.51.100.7'));
        if ($response->status() === 303) {
            $passed = [$response, html_entity_decode($answer)];
        }
    }
    expect($passed)->not->toBeNull()->and($passed[0]->headers->get('Location'))->toBe('/blog/one');
    $cookie = collect($passed[0]->headers->getCookies())->first(fn ($c) => $c->getName() === 'siteinel_allow');
    expect($cookie->isSecure())->toBeTrue()->and($cookie->isHttpOnly())->toBeTrue();

    $with = fn (string $ip) => $this->call('GET', '/blog/one', [], ['siteinel_allow' => $cookie->getValue()], [], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => CHROME['User-Agent']]);
    $with('198.51.100.7')->assertOk();
    $with('198.51.100.8')->assertForbidden();

    Cache::flush();
    $again = ['siteinel_l0_token' => html_entity_decode($token[1]), 'siteinel_l0_answer' => $passed[1]];
    $this->post('/blog/one', ['siteinel_l0_answer' => 'wrong'] + $again, from('198.51.100.7'))->assertForbidden();
    $this->post('/blog/one', $again, from('198.51.100.7'))->assertForbidden();
});

test('a browser driven by software gets a captcha on its next page', function () {
    $this->get('/', from('8.8.4.4'))->assertOk();
    $report = ['siteinel_signal' => '1', 'page' => '/', 'webdriver' => '1'];
    $this->post('/?siteinel_signal=1', $report, from('8.8.8.8', ['Sec-Fetch-Site' => 'cross-site'] + CHROME))->assertNoContent();
    $this->get('/', from('8.8.8.8'))->assertOk();
    $this->post('/?siteinel_signal=1', $report, from('8.8.4.4', ['Sec-Fetch-Site' => 'same-origin'] + CHROME))->assertNoContent();
    $this->get('/', from('8.8.4.4'))->assertForbidden()->assertHeader('X-Siteinel', 'challenge');

    app(Siteinel::class)->saveSettings(['behavior_check' => false]);
    $this->get('/', from('8.8.4.4'))->assertOk()->assertDontSee('check.js');
});

test('a person who reads a lot is left alone while the script runs', function () {
    $this->post('/?siteinel_signal=1', ['siteinel_signal' => '1', 'webdriver' => '0'], from('8.8.4.4', ['Sec-Fetch-Site' => 'same-origin'] + CHROME));
    for ($i = 0; $i < 25; $i++) {
        $this->get('/blog/'.$i, from('8.8.4.4'))->assertOk();
    }
    expect(app(Siteinel::class)->activity()->totals()['suspected'])->toBe(0);
});

test('pages without the script are not held against anybody', function () {
    config(['siteinel.inject_script' => false]);
    for ($i = 0; $i < 12; $i++) {
        $this->get('/blog/'.$i, from('8.8.4.4'))->assertOk()->assertDontSee('check.js');
    }
    expect(app(Siteinel::class)->activity()->totals()['suspected'])->toBe(0);
});

test('the detection values of the App are used', function () {
    $tuned = (new Detection(['header_mismatch' => 3] + Detection::POINTS))->toArray();
    $odd = array_diff_key(CHROME, ['Accept-Language' => 1]);
    holdList();
    $this->call('GET', '/', [], [], [], ['REMOTE_ADDR' => '8.8.4.4', 'HTTP_USER_AGENT' => $odd['User-Agent'], 'HTTP_ACCEPT_LANGUAGE' => '']);
    $this->get('/', from('8.8.4.4'))->assertOk();
    holdList(['policy' => ['version' => 2, 'cutoffs' => ['mid' => 0.4, 'high' => 0.7, 'confirmed' => 0.95], 'detection' => $tuned]]);
    $this->call('GET', '/', [], [], [], ['REMOTE_ADDR' => '8.8.8.8', 'HTTP_USER_AGENT' => $odd['User-Agent'], 'HTTP_ACCEPT_LANGUAGE' => '']);
    $this->get('/', from('8.8.8.8'))->assertForbidden();
});

test('decoys are off until the owner turns them on, and never cover a page', function () {
    $this->get('https://example.com/llms.txt', from('8.8.4.4', ['User-Agent' => 'curl/8']))->assertNotFound();
    app(Siteinel::class)->saveSettings(['decoys' => true]);
    Route::get('/mcp', fn () => 'mine');

    $this->get('https://example.com/mcp', from('8.8.4.4'))->assertSee('mine');
    $this->get('https://example.com/llms.txt', from('8.8.8.8', ['Sec-Fetch-Site' => 'cross-site'] + CHROME))->assertNotFound();
    $this->get('https://example.com/llms.txt', from('8.8.4.4'))->assertOk()->assertSee('# Example')->assertDontSee('iteinel');
    $this->get('https://example.com/', from('8.8.4.4'))->assertForbidden();
    $this->get('https://example.com/', from('8.8.8.8'))->assertOk();
    expect(app(Siteinel::class)->missingRobotsLines())->toContain('Disallow: /openapi.json');
});

test('the login page stays open to its owner, and nothing near it', function () {
    holdList();
    $this->get('/login', from('203.0.113.5'))->assertOk();
    $this->get('/login/../blog/one', from('203.0.113.5'))->assertForbidden();
});

test('whatever breaks, visitors get the page', function () {
    Schema::drop('siteinel_state');
    $this->get('/', from('203.0.113.5'))->assertOk()->assertSee('Home');
});

test('turned off, nothing is checked', function () {
    holdList();
    config(['siteinel.enabled' => false]);
    $this->get('/', from('203.0.113.5', ['User-Agent' => 'GPTBot/1.2']))->assertOk()->assertDontSee('check.js');
});

test('behind a trusted proxy the visitor is judged, not the proxy', function () {
    holdList();
    TrustProxies::at('10.0.0.1');
    $this->app->make(Kernel::class)->prependMiddleware(TrustProxies::class);
    $this->get('/', from('10.0.0.1', ['X-Forwarded-For' => '203.0.113.5'] + CHROME))->assertForbidden();
    $this->get('/', from('8.8.4.4', ['X-Forwarded-For' => '203.0.113.5'] + CHROME))->assertOk();
    TrustProxies::flushState();
});

test('a visit costs two queries, whatever the length of the list', function () {
    Artisan::call('siteinel:status');
    expect(DB::table('siteinel_ranges')->count())->toBeGreaterThan(700);
    app()->forgetScopedInstances();
    DB::enableQueryLog();
    $this->get('/', from('8.8.4.4'))->assertOk();
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(2);
});

test('a tool that goes fast gets a captcha, and an address the list says to watch needs less for it', function () {
    $tool = ['User-Agent' => 'Go-http-client/2.0'];
    for ($i = 1; $i <= 20; $i++) {
        $this->get('/', from('8.8.4.4', $tool))->assertOk();
    }
    $this->get('/', from('8.8.4.4', $tool))->assertForbidden()->assertHeader('X-Siteinel', 'challenge');

    holdList(['block' => [['cidr' => '192.0.2.0/24', 'confidence' => 0.5, 'category' => 'scraper', 'confirmed' => false]]]);
    foreach (['8.8.4.5' => 200, '192.0.2.5' => 403] as $ip => $status) {
        for ($i = 0; $i < 30; $i++) {
            $this->get('/', from($ip, ['User-Agent' => 'SomeReader/1.0']));
        }
        expect($this->get('/', from($ip, ['User-Agent' => 'SomeReader/1.0']))->status())->toBe($status, $ip);
    }
});

test('a visitor the site knows passes without a check', function () {
    Siteinel::letPass(function (Request $request): bool {
        throw_if($request->bearerToken() === 'broken', RuntimeException::class);

        return $request->bearerToken() === 'ours';
    });
    $bot = ['User-Agent' => 'GPTBot/1.2'];
    $this->get('/', from('8.8.4.4', $bot + ['Authorization' => 'Bearer ours']))->assertOk();
    $this->get('/', from('8.8.4.4', $bot))->assertForbidden();
    $this->get('/', from('8.8.4.4', $bot + ['Authorization' => 'Bearer broken']))->assertForbidden();
    Siteinel::letPass(null);
});
