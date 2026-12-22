<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Encryption\MissingAppKeyException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Siteinel\Core\Signing\ArtifactSigner;
use Siteinel\Core\Signing\PushSigner;
use Siteinel\Laravel\Preview;
use Siteinel\Laravel\Siteinel;
use Siteinel\Laravel\SiteinelServiceProvider;
use Siteinel\Laravel\Storage\DatabaseListStore;
use Siteinel\Laravel\Sync;

const API = 'https://api.siteinel.test/api/v1/';

beforeEach(function () {
    [$this->public, $this->private] = appKeyPair();
});

/** @return array{string, string} */
function appKeyPair(): array
{
    $pair = sodium_crypto_sign_keypair();

    return [base64_encode(sodium_crypto_sign_publickey($pair)), base64_encode(sodium_crypto_sign_secretkey($pair))];
}

function artifact(int $version, array $change = []): array
{
    return ArtifactSigner::sign($change + [
        'version' => $version, 'generated_at' => '2026-12-18T00:00:00Z', 'scope' => 'full', 'delta' => false,
        'block' => [['cidr' => '198.51.100.0/24', 'confidence' => 0.8, 'category' => 'scraper', 'confirmed' => false]],
        'allow' => [], 'policy' => ['version' => 1, 'cutoffs' => ['mid' => 0.4, 'high' => 0.7, 'confirmed' => 0.95]], 'ai_agents' => ['NewAiBot'],
    ], 'app-1', test()->private);
}

/** @param  array<string, mixed>  $more */
function fakeApp(string $plan = 'guardian', array $more = []): void
{
    Http::preventStrayRequests();
    Http::fake($more + [
        API.'handshake' => Http::response(['domain' => 'example.com', 'domain_id' => 'dom-1', 'plan' => $plan, 'secret_id' => 'sec-1', 'secret' => str_repeat('s', 43), 'app_key_id' => 'app-1', 'app_public_key' => test()->public, 'egress_ips' => ['192.0.2.1']], 201),
        API.'account' => Http::response(['plan' => $plan, 'status' => 'active', 'cadence' => 'weekly', 'list_scope' => 'full', 'next_list_due_at' => now()->addWeek()->toIso8601String()]),
        API.'ip-list*' => Http::response(artifact(7)),
    ]);
}

/** @param  array<string, mixed>  $data */
function push(string $type, array $data = [], array $change = []): TestResponse
{
    $body = (string) json_encode($change + ['type' => $type, 'domain' => 'example.com', 'domain_id' => 'dom-1', 'data' => $data]);
    $headers = (new PushSigner('app-1', test()->private))->sign('POST', '/siteinel/push', $body, 'example.com');

    return test()->call('POST', '/siteinel/push', [], [], [], collect($headers)->mapWithKeys(fn ($v, $k) => ['HTTP_'.strtoupper(str_replace('-', '_', $k)) => $v])->all() + ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '198.51.100.9'], $body);
}

test('a setup code connects the site and brings its list', function () {
    fakeApp();
    $this->artisan('siteinel:connect', ['code' => 'bcdf-2345'])->assertSuccessful();

    $site = app(Siteinel::class);
    expect($site->connected())->toBeTrue()->and($site->plan()->value)->toBe('guardian')
        ->and($site->status()['list'])->toMatchArray(['version' => 7, 'bundled' => false, 'block' => 1, 'agents' => 1]);
    Http::assertSent(fn (Request $request): bool => $request->url() === API.'handshake' && $request['code'] === 'BCDF2345'
        && $request['client_type'] === 'laravel' && $request['push_url'] === 'https://example.com/siteinel/push');
    Http::assertSent(fn (Request $request): bool => $request->url() === API.'account' && $request->hasHeader('X-Siteinel-Signature'));
    expect(DB::table('siteinel_state')->pluck('value')->implode(' '))->not->toContain(str_repeat('s', 43));
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->get('/')->assertForbidden();
});

test('a wrong code changes nothing', function () {
    Http::fake([API.'handshake' => Http::response(['error' => 'handshake_failed', 'message' => 'This code has expired.'], 422)]);
    $this->artisan('siteinel:connect', ['code' => 'nope'])->expectsOutputToContain('not a setup code')->assertFailed();
    $this->artisan('siteinel:connect', ['code' => 'BCDF-2345'])->expectsOutputToContain('This code has expired.')->assertFailed();
    expect(app(Siteinel::class)->connected())->toBeFalse();
});

test('disconnecting forgets the account and goes back to the bundled list', function () {
    fakeApp();
    app(Sync::class)->connect('BCDF2345');
    $this->artisan('siteinel:disconnect', ['--force' => true])->assertSuccessful();
    $this->artisan('siteinel:status')->expectsOutputToContain('came with the package')->assertSuccessful();
    expect(DB::table('siteinel_state')->pluck('key')->all())->toBe(['siteinel.list'])
        ->and(app(DatabaseListStore::class)->load())->toBeNull();
});

test('a list that the App did not sign is refused', function () {
    fakeApp();
    app(Sync::class)->connect('BCDF2345');
    $forged = ['block' => []] + artifact(9);
    expect(push('ip_list', $forged)->assertStatus(400)->json('reason'))->toBe('artifact')
        ->and(app(Siteinel::class)->status()['list']['version'])->toBe(7);
});

test('pushes are applied once, and only from the App', function () {
    fakeApp();
    app(Sync::class)->connect('BCDF2345');

    push('ip_list', artifact(8, ['delta' => true, 'base_version' => 7, 'remove' => ['198.51.100.0/24'], 'block' => [['cidr' => '203.0.113.0/24', 'confidence' => 0.8, 'category' => 'scraper', 'confirmed' => false]]]))->assertOk()->assertJson(['list_version' => 8]);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->get('/')->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->get('/')->assertForbidden();

    push('ip_list', artifact(8))->assertStatus(409)->assertJson(['error' => 'stale_version']);
    push('ip_list', artifact(12, ['delta' => true, 'base_version' => 11, 'remove' => []]))->assertStatus(409)->assertJson(['error' => 'needs_full_list']);
    push('test', ['test_id' => 't1'])->assertOk()->assertJson(['test_id' => 't1']);
    push('test', [], ['domain_id' => 'dom-2'])->assertForbidden();
    push('plan', ['plan' => 'scout'])->assertOk();
    expect(app(Siteinel::class)->plan()->value)->toBe('scout');

    $this->postJson('/siteinel/push', ['type' => 'test', 'domain' => 'example.com'])->assertUnauthorized();
    [, $this->private] = appKeyPair();
    push('test')->assertUnauthorized();
    push('key_rotation', ['app_key_announce' => []])->assertUnauthorized();
});

test('the same push twice is a replay', function () {
    fakeApp();
    app(Sync::class)->connect('BCDF2345');
    $body = (string) json_encode(['type' => 'test', 'domain' => 'example.com', 'data' => []]);
    $headers = (new PushSigner('app-1', $this->private))->sign('POST', '/siteinel/push', $body, 'example.com');
    expect(app(Sync::class)->receive('POST', '/siteinel/push', $headers, $body)[0])->toBe(200)
        ->and(app(Sync::class)->receive('POST', '/siteinel/push', $headers, $body)[0])->toBe(401);
});

test('a policy push fetches the list within a minute', function () {
    fakeApp();
    app(Sync::class)->connect('BCDF2345');
    push('policy')->assertOk();
    $before = Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'ip-list'))->count();
    $this->artisan('siteinel:report')->assertSuccessful();
    $this->artisan('siteinel:report')->assertSuccessful();
    expect(Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'ip-list'))->count())->toBe($before + 1);
});

test('behavior is reported, and kept when the App does not answer', function () {
    $answers = Http::sequence()->pushStatus(500)->push(['accepted' => 1]);
    fakeApp('guardian', [API.'behavior/events' => $answers, API.'client/failures' => Http::response([])]);
    app(Sync::class)->connect('BCDF2345');
    $this->withServerVariables(['REMOTE_ADDR' => '8.8.4.4'])->get('/', ['User-Agent' => 'GPTBot/1.2'])->assertForbidden();

    $this->travel(2)->days();
    $this->artisan('siteinel:report')->assertFailed();
    $this->artisan('siteinel:report')->assertSuccessful(); // Too early to try again.
    $this->travel(2)->hours();
    $this->artisan('siteinel:report')->assertSuccessful();

    $sent = Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'behavior/events'))->values();
    expect($sent)->toHaveCount(2)->and($sent[1][0]['events'][0])->toMatchArray(['type' => 'ai_agent', 'ip' => '8.8.4.4'])
        ->and(app(Siteinel::class)->status()['last_report_accepted'])->toBe(1);
});

test('without an account nothing is collected and nothing is sent', function () {
    Http::preventStrayRequests();
    $this->get('/', ['User-Agent' => 'GPTBot/1.2'])->assertForbidden();
    $this->artisan('siteinel:report')->assertSuccessful();
    $this->artisan('siteinel:sync')->assertSuccessful();
    expect(DB::table('siteinel_state')->pluck('key')->all())->toEqualCanonicalizing(['siteinel.list', 'siteinel.status'])
        ->and(app(Siteinel::class)->stored(Siteinel::STATUS))->toHaveKeys(['visits_kept_to'])->toHaveCount(1); // Numbers for the settings screen.
});

test('Guardian asks the App about a suspicious address and follows its answer', function (array $answer, int $status) {
    fakeApp('guardian', [API.'ip-check' => Http::response($answer), API.'challenge/mint' => Http::response([], 500), API.'client/failures' => Http::response([])]);
    app(Sync::class)->connect('BCDF2345');
    $this->withServerVariables(['REMOTE_ADDR' => '8.8.4.4']);
    $this->get('/', ['User-Agent' => 'python-requests/2.32'])->assertOk();
    $this->get('/', ['User-Agent' => 'python-requests/2.32'])->assertStatus($status);
})->with([
    'challenge' => [['level' => 'high', 'action' => 'challenge', 'ttl' => 900], 403],
    'block' => [['level' => 'confirmed', 'action' => 'block', 'ttl' => 900], 403],
    'allow' => [['level' => 'low', 'action' => 'allow', 'ttl' => 900], 200],
]);

test('paid plans show the captcha of the App and check the answer there', function () {
    fakeApp('scout', [
        API.'challenge/mint' => Http::response(['challenge_id' => 'ch_1', 'renderer' => 'challenge.medium.pick', 'payload' => ['mode' => 'single', 'prompt' => 'Pick one', 'options' => ['tiger', 'river']]]),
        API.'challenge/verify' => Http::sequence()->push(['passed' => false])->push(['passed' => true, 'allow_ttl' => 600]),
    ]);
    app(Sync::class)->connect('BCDF2345');
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
    $html = $this->get('/')->assertForbidden()->assertSee('ch_1')->getContent();
    preg_match('~name="siteinel_ch_answer" value="([^"]+)"~', $html, $m);
    $answer = ['siteinel_ch_id' => 'ch_1', 'siteinel_ch_answer' => html_entity_decode($m[1])];
    $this->post('/', $answer)->assertForbidden();
    $this->post('/', $answer)->assertStatus(303)->assertCookie('siteinel_allow', null, false);
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'verify') && $r['answer'] === 'tiger' && $r['ip'] === '198.51.100.7');
});

test('credentials only travel over https', function () {
    Http::fake();
    config(['siteinel.api_base' => 'http://api.siteinel.test/api/v1']);
    $this->artisan('siteinel:connect', ['code' => 'BCDF-2345'])->assertFailed();
    Http::assertNothingSent();
});

test('updates and reports are scheduled', function () {
    $commands = collect(app(Schedule::class)->events())->map(fn ($event): string => $event->command.' '.$event->expression)->implode("\n");
    expect($commands)->toContain('siteinel:sync')->toContain('siteinel:report');
});

test('the preview shows the captcha and records nothing', function () {
    Route::match(['get', 'post'], '/preview/{kind}', fn (Illuminate\Http\Request $request, string $kind) => app(Preview::class)->respond($request, $kind));
    Siteinel::leaveAlone('preview/*');
    $this->get('/preview/captcha')->assertForbidden()->assertSee('siteinel_l0_token', false)->assertSee('action="/preview/captcha"', false);
    $this->post('/preview/captcha', ['siteinel_l0_token' => 'x', 'siteinel_l0_answer' => 'y'])->assertForbidden()->assertSee('That was not right');
    $this->get('/preview/block')->assertForbidden()->assertSee('Access denied.');
    expect(array_sum(app(Siteinel::class)->activity()->totals()))->toBe(0);
});

test('a new site without a key can still start, so that it can make one', function () {
    config(['app.key' => null]);
    app()->forgetInstance('encrypter');
    app()->forgetScopedInstances();
    Siteinel::leaveAlone('settings');
    (new SiteinelServiceProvider(app()))->register()->boot();

    expect(config('siteinel.except'))->toContain('settings')->and(fn () => app('encrypter'))->toThrow(MissingAppKeyException::class);
});
