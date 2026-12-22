<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Siteinel\Laravel\BlockedPage;
use Siteinel\Laravel\Help;
use Siteinel\Laravel\Siteinel;
use Siteinel\Laravel\SiteinelServiceProvider;
use Siteinel\Laravel\StatusReport;
use Siteinel\Laravel\Storage\FailedCaptchas;
use Siteinel\Laravel\Sync;

/** Open the captcha and give a wrong answer. @param  array<string, string>  $more */
function answerWrong(string $ip, array $more = []): TestResponse
{
    $headers = from($ip, $more + CHROME);
    preg_match('~name="siteinel_l0_token" value="([^"]+)"~', (string) test()->get('/blog/one', $headers)->getContent(), $token);
    test()->travel(3)->seconds();

    return test()->post('/blog/one', ['siteinel_l0_token' => html_entity_decode($token[1] ?? ''), 'siteinel_l0_answer' => 'wrong'], $headers);
}

function failCaptchas(string $ip, int $times = FailedCaptchas::LIMIT): TestResponse
{
    for ($i = 0; $i < $times; $i++) {
        $last = answerWrong($ip);
    }

    return $last;
}

test('five wrong captchas close the site to an address for a day', function () {
    holdList();
    app(Siteinel::class)->saveSettings(['blocked_page' => true]);
    failCaptchas('198.51.100.7', 4)->assertHeader('X-Siteinel', 'challenge');
    answerWrong('198.51.100.7')->assertForbidden()->assertHeader('X-Siteinel', 'block')->assertSee('five wrong captchas')->assertSee('why=captcha', false);
    $this->get('/', from('198.51.100.7'))->assertHeader('X-Siteinel', 'block');
    $this->get('/', from('198.51.100.8'))->assertHeader('X-Siteinel', 'challenge');
    expect(app(Siteinel::class)->failedCaptchas()->recent(now()->getTimestamp())[0])->toMatchArray(['ip' => '198.51.100.7', 'agent' => CHROME['User-Agent'], 'path' => '/blog/one', 'active' => true]);

    $this->travel(25)->hours();
    $this->get('/', from('198.51.100.7'))->assertHeader('X-Siteinel', 'challenge');
    expect(app(Siteinel::class)->failedCaptchas()->recent(now()->getTimestamp())[0]['active'])->toBeFalse();
    $this->travel(8)->days();
    $this->artisan('siteinel:sync')->assertSuccessful();
    expect(DB::table('siteinel_failed_captchas')->count())->toBe(0);
});

test('an IPv6 visitor cannot start over with the next address', function () {
    holdList();
    foreach (range(1, 5) as $i) {
        $last = answerWrong('2001:db8:1::'.$i);
    }
    $last->assertHeader('X-Siteinel', 'block');
    expect(DB::table('siteinel_failed_captchas')->pluck('address')->all())->toBe(['2001:db8:1::/64']);

    $captchas = app(Siteinel::class)->failedCaptchas();
    foreach (range(1, 5) as $i) {
        $until = $captchas->failed('2a00:1450:4001:81b::'.$i, 'x', '/', 1000 + $i);
    }
    expect($until)->toBe(1005 + 86400)->and($captchas->blockedUntil('2a00:1450:4001:81b::99', 1010))->toBe($until)->and($captchas->blockedUntil('2a00:1450:4001:81c::1', 1010))->toBeNull();
});

test('a passed captcha and a day without mistakes start the count again', function () {
    $captchas = app(Siteinel::class)->failedCaptchas();
    foreach ([1, 2, 3, 4] as $at) {
        expect($captchas->failed('8.8.8.8', '', '/', $at))->toBeNull();
    }
    $captchas->passed('8.8.8.8');
    expect($captchas->failed('8.8.8.8', '', '/', 5))->toBeNull();
    foreach ([6, 7, 8] as $at) {
        $captchas->failed('8.8.8.8', '', '/', $at);
    }
    expect($captchas->failed('8.8.8.8', '', '/', 5 + 86400))->toBeNull()->and($captchas->failed('8.8.8.8', '', '/', 5 + 86400))->toBe(5 + 2 * 86400);
});

test('wrong captchas change nothing for the rule turned off, another website or AI by name', function () {
    holdList();
    foreach (range(1, 6) as $i) {
        answerWrong('198.51.100.7', ['Sec-Fetch-Site' => 'cross-site'])->assertHeader('X-Siteinel', 'challenge');
    }
    app(Siteinel::class)->saveSettings(['block_failed_captchas' => false]);
    failCaptchas('198.51.100.7', 6)->assertHeader('X-Siteinel', 'challenge');
    expect(DB::table('siteinel_failed_captchas')->count())->toBe(0);

    app(Siteinel::class)->saveSettings(['block_failed_captchas' => true, 'blocked_page' => true]);
    failCaptchas('198.51.100.7');
    $this->get('/', from('198.51.100.7', ['User-Agent' => 'GPTBot/1.2']))->assertSee('why=agent', false);
});

test('a made-up header does not get around the rule, and nobody else is blocked with it', function () {
    holdList();
    $fake = ['X-Forwarded-For' => '8.8.8.8'];
    foreach (range(1, 5) as $i) {
        $last = answerWrong('198.51.100.7', $fake);
    }
    $last->assertHeader('X-Siteinel', 'block');
    $this->get('/', from('198.51.100.7', $fake))->assertHeader('X-Siteinel', 'block');
    $this->get('/', from('198.51.100.7', ['X-Forwarded-For' => '8.8.4.4']))->assertHeader('X-Siteinel', 'challenge');
    $this->get('/', from('8.8.8.8'))->assertOk();

    app(Siteinel::class)->resetAddress('198.51.100.7', now()->getTimestamp());
    $this->get('/', from('198.51.100.7', $fake))->assertHeader('X-Siteinel', 'challenge');

    config(['siteinel.detect_proxy' => false]);
    foreach (range(1, 5) as $i) {
        $last = answerWrong('198.51.100.7', ['X-Forwarded-For' => '8.8.4.'.$i]);
    }
    $last->assertHeader('X-Siteinel', 'block');
});

test('Cloudflare is recognized without trusted proxies', function () {
    holdList();
    $this->get('/', from('172.68.10.20', ['CF-Connecting-IP' => '198.51.100.7'] + CHROME))->assertHeader('X-Siteinel', 'challenge');
    $this->get('/', from('172.68.10.20', ['CF-Connecting-IP' => '8.8.4.4'] + CHROME))->assertOk();
});

test('behind a trusted proxy the visitor is blocked, not the proxy', function () {
    holdList();
    TrustProxies::at('10.0.0.1');
    $this->app->make(Kernel::class)->prependMiddleware(TrustProxies::class);
    foreach (range(1, 5) as $i) {
        $last = answerWrong('10.0.0.1', ['X-Forwarded-For' => '198.51.100.7']);
    }
    $last->assertHeader('X-Siteinel', 'block');
    $this->get('/', from('10.0.0.1', ['X-Forwarded-For' => '8.8.4.4'] + CHROME))->assertOk();
    TrustProxies::flushState();
});

test('a reset forgets what came before it, and nothing later', function () {
    $site = app(Siteinel::class);
    $captchas = $site->failedCaptchas();
    foreach (range(1, 5) as $at) {
        $captchas->failed('8.8.8.8', '', '/', 10000 + $at);
    }
    $site->suspects()->mark('8.8.8.8', 10000);
    $site->resetAddress('8.8.8.8', 9000); // Both came more than five minutes later.
    expect($captchas->blockedUntil('8.8.8.8', 10010))->not->toBeNull()->and($site->suspects()->has('8.8.8.8'))->toBeTrue();
    $site->resetAddress('8.8.8.8', 9800);
    expect($captchas->blockedUntil('8.8.8.8', 10010))->toBeNull()->and($site->suspects()->has('8.8.8.8'))->toBeFalse()->and($captchas->recent(10010))->toBe([]);
    expect(fn () => $site->resetAddress('nobody', 1))->toThrow(InvalidArgumentException::class);
});

test('the App hears of a block, and can end it', function () {
    [$this->public, $this->private] = appKeyPair();
    fakeApp('free_account', [API.'behavior/events' => Http::response(['accepted' => 1])]);
    app(Sync::class)->connect('BCDF2345');
    failCaptchas('198.51.100.7')->assertHeader('X-Siteinel', 'block');
    $until = app(Siteinel::class)->failedCaptchas()->blockedUntil('198.51.100.7', now()->getTimestamp());

    push('captcha_reset', ['ip' => 'x', 'at' => 1])->assertStatus(400);
    push('captcha_reset', ['ip' => '198.51.100.7'])->assertStatus(400);
    push('captcha_reset', ['ip' => '198.51.100.7', 'at' => now()->getTimestamp()])->assertOk();
    $this->get('/', from('198.51.100.7'))->assertHeader('X-Siteinel', 'challenge');

    $this->travel(2)->days();
    $this->artisan('siteinel:report')->assertSuccessful();
    $sent = Http::recorded(fn ($r): bool => str_contains($r->url(), 'behavior/events'))->flatMap(fn (array $pair): array => $pair[0]['events'])->where('type', 'list_block')->values();
    expect($sent)->toHaveCount(1)->and($sent[0]['ip'])->toBe('198.51.100.7')->and($sent[0]['meta'])->toBe(['failed_captchas' => 5, 'until' => $until]);
});

test('a refusal of a confirmed address is reported once an hour', function () {
    [$this->public, $this->private] = appKeyPair();
    fakeApp('free_account');
    app(Sync::class)->connect('BCDF2345');
    holdList();
    app(Siteinel::class)->saveSettings(['block_confirmed' => true, 'blocked_page' => true]);
    $this->get('/', from('203.0.113.5'))->assertSee('why=list', false);
    $this->get('/', from('203.0.113.5'))->assertForbidden();
    expect(substr_count((string) DB::table('siteinel_state')->where('key', 'like', '%behavior%')->pluck('value')->implode(''), 'list_block'))->toBe(1);
});

test('a blocked visitor learns why and where to appeal, in their language', function () {
    $agent = ['User-Agent' => 'GPTBot/1.2'];
    expect($this->get('/', from('8.8.4.4', $agent))->getContent())->toBe("Access denied.\n");
    app(Siteinel::class)->saveSettings(['blocked_page' => true]);
    $page = $this->get('/', from('8.8.4.4', $agent + ['Accept-Language' => 'de']));
    $page->assertForbidden()->assertHeader('Content-Type', 'text/html; charset=utf-8')->assertSee('KI-Bot')->assertSee('https://siteinel.test/appeal?site=example.com&amp;ip=8.8.4.4&amp;why=agent', false);
    $this->get('/', from('8.8.4.4', $agent + ['Accept' => '*/*']))->assertHeader('Content-Type', 'text/plain; charset=utf-8')->assertSee('https://siteinel.test/appeal?site=example.com&ip=8.8.4.4&why=agent', false)->assertDontSee('<html', false);
    app(Siteinel::class)->saveSettings(['blocked_page' => false]);
    expect($this->get('/', from('8.8.4.4', $agent))->getContent())->toBe("Access denied.\n");
});

test('every text of the page is there in six languages, with its placeholder', function () {
    foreach (BlockedPage::texts() as $english => $texts) {
        expect(array_keys($texts))->toEqualCanonicalizing(['es', 'fr', 'de', 'pt', 'it', 'ja']);
        foreach ($texts as $text) {
            expect(substr_count($text, '%s'))->toBe(substr_count($english, '%s'));
        }
    }
});

test('with "only", the rest of the site is open to everybody', function () {
    holdList();
    config(['siteinel.only' => ['data*', 'login', 'blog/*'], 'siteinel.except' => ['up']]);
    $bot = ['User-Agent' => 'GPTBot/1.2'];
    $this->get('/', from('203.0.113.5', $bot))->assertOk()->assertDontSee('check.js');
    $this->post('/contact', [], from('203.0.113.5', $bot))->assertOk();
    foreach (['/data', '/%64ata', '//data', '/index.php/data', '/login', '/blog/one', '/data/nothing'] as $closed) {
        expect($this->get($closed, from('8.8.4.4', $bot))->status())->toBe($closed === '/index.php/data' ? 404 : 403, $closed);
    }
    $this->get('/siteinel/check.js', from('203.0.113.5'))->assertOk();
    $this->get('/blog/one', from('8.8.4.4'))->assertOk()->assertSee('check.js', false);
    $this->post('/?siteinel_signal=1', ['siteinel_signal' => '1', 'page' => '/blog/one', 'webdriver' => '1'], from('8.8.4.4', ['Sec-Fetch-Site' => 'same-origin'] + CHROME))->assertNoContent();
    $this->get('/blog/one', from('8.8.4.4'))->assertHeader('X-Siteinel', 'challenge');
    $this->get('/', from('8.8.4.4'))->assertOk();

    expect(app(Help::class)->robotsTxt())->toContain("Disallow: /data\n")->not->toContain("Disallow: /\n");
    app(Siteinel::class)->saveSettings(['decoys' => true]);
    expect(app(Siteinel::class)->decoys())->toBe([]);
});

test('a missing table never opens a page to a wrong answer, and never closes one', function () {
    holdList();
    Schema::drop('siteinel_failed_captchas');
    Schema::drop('siteinel_activity');
    failCaptchas('198.51.100.7')->assertHeader('X-Siteinel', 'challenge');
    $this->get('/', from('8.8.4.4'))->assertOk();
    $this->get('/', from('8.8.4.4', ['User-Agent' => 'GPTBot/1.2']))->assertForbidden();
});

test('the help fills in the files for this site', function () {
    app(Siteinel::class)->saveSettings(['ai_allowed_paths' => ['/blog/']]);
    Route::get('sitemap.xml', fn () => '');
    $help = app(Help::class);
    expect($help->robotsTxt())->toContain('User-agent: GPTBot', 'User-agent: Google-Extended', 'Disallow: /', 'Allow: /blog/', 'Sitemap: '.url('/sitemap.xml'))
        ->and($help->llmsTxt())->toStartWith('# Example')
        ->and($help->appealUrl())->toBe('https://siteinel.test/appeal?site=example.com')
        ->and(array_column($help->parts(), 'id'))->toBe(['files', 'robots', 'llms', 'mcp', 'sitemap', 'proxy', 'contact']);
});

test('the status says what needs attention', function () {
    expect(app(StatusReport::class)->attention())->toBe([]);
    app(Siteinel::class)->record(['last_error' => 'Nope']);
    $request = HttpRequest::create('/', server: ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_FORWARDED_FOR' => '8.8.8.8']);
    expect(app(StatusReport::class)->attention($request))->toHaveCount(2)->sequence(fn ($text) => $text->toContain('proxy'), fn ($text) => $text->toContain('Nope'));
    $days = app(Siteinel::class)->activity()->days(7);
    expect($days)->toHaveCount(7)->and(array_key_last($days))->toBe(now('UTC')->toDateString());
});

test('a host with a cached or smaller config gets the missing keys', function () {
    config(['siteinel' => ['version' => '9']]);
    (new SiteinelServiceProvider($this->app))->packageRegistered();
    expect(config('siteinel.version'))->toBe('9')->and(config('siteinel.api_base'))->toBe('https://api.siteinel.app/api/v1')->and(config('siteinel.except'))->toBe(['up', 'login'])->and(config('siteinel.only'))->toBe([]);
});
