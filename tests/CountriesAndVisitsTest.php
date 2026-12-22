<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Siteinel\Core\Country\CountryFile;
use Siteinel\Core\Country\CountryUpdater;
use Siteinel\Core\Signing\ArtifactSigner;
use Siteinel\Laravel\Siteinel;
use Siteinel\Laravel\StatusReport;
use Siteinel\Laravel\Sync;

beforeEach(function () {
    $this->countryFile = sys_get_temp_dir().'/siteinel-test-'.bin2hex(random_bytes(4)).'.bin';
    config(['siteinel.country_file' => $this->countryFile]);
    [$this->public, $this->private] = appKeyPair();
});

afterEach(fn () => @unlink($this->countryFile));

function onPlan(string $plan, array $countries = ['CN']): Siteinel
{
    $site = app(Siteinel::class);
    $site->put(Siteinel::ACCOUNT, ['domain' => 'example.com', 'plan' => $plan]);
    $site->saveSettings(['blocked_countries' => $countries]);
    file_put_contents(test()->countryFile, CountryFile::build([['1.0.1.0', '1.0.3.255', 'CN'], ['8.8.8.0', '8.8.8.255', 'US']], '2026-12'));

    return $site;
}

test('visitors from a closed country are refused, and told why', function () {
    onPlan('scout')->saveSettings(['blocked_page' => true]);
    $this->get('/', from('1.0.1.9', CHROME + ['Accept' => 'text/html']))->assertForbidden()->assertSee('closed to visitors from your country');
    $this->get('/', from('8.8.8.8'))->assertOk();
    $this->get('/login', from('1.0.1.9'))->assertOk(); // The owner is never locked out.
});

test('without a paid plan a country from a CDN is blocked, and the old country file is deleted', function (string $plan) {
    onPlan($plan);
    expect(app(Sync::class)->pullCountries())->toBeNull()->and(is_file($this->countryFile))->toBeFalse()
        ->and(implode(' ', app(StatusReport::class)->attention()))->not->toContain('siteinel:countries');
    $this->get('/', from('1.0.1.9'))->assertOk();
    $this->get('/', from('173.245.48.5', CHROME + ['CF-Connecting-IP' => '8.8.8.8', 'CF-IPCountry' => 'CN']))->assertForbidden();
})->with(['no_account', 'free_account']);

test('a missing country file opens the site and is reported', function () {
    onPlan('scout');
    unlink($this->countryFile);
    $this->get('/', from('1.0.1.9'))->assertOk();
    expect(implode(' ', app(StatusReport::class)->attention()))->toContain('siteinel:countries');
});

test('a country in a header counts only from Cloudflare or a trusted proxy', function () {
    onPlan('scout');
    $this->get('/', from('8.8.8.8', CHROME + ['CF-IPCountry' => 'CN']))->assertOk();
    $this->get('/', from('173.245.48.5', CHROME + ['CF-Connecting-IP' => '8.8.8.8', 'CF-IPCountry' => 'CN']))->assertForbidden();

    config(['siteinel.country_header' => 'X-Vercel-IP-Country']);
    $this->get('/', from('8.8.8.8', CHROME + ['X-Vercel-IP-Country' => 'CN']))->assertOk();
});

test('settings keep only countries that exist', function () {
    expect(onPlan('scout', ['cn', 'XX', '<b>'])->settings()['blocked_countries'])->toBe(['CN']);
});

test('names the App chose always get a captcha', function () {
    holdList(['challenge_agents' => ['SlowBot']]);
    $this->get('/', from('8.8.8.8', ['User-Agent' => 'SlowBot/2.0', 'Accept-Language' => 'en']))->assertForbidden()->assertHeader('X-Siteinel', 'challenge');
});

test('every request for a page is counted once, and the hours are sent', function () {
    $this->freezeTime();
    onPlan('scout');
    $this->get('/', from('8.8.8.8'));
    $this->get('/blog/one', from('8.8.8.8'));
    $this->get('/', from('1.0.1.9'));
    $this->get('/', from('8.8.8.8', ['User-Agent' => 'GPTBot/1.2']));
    $this->post('/?siteinel_signal=1', ['siteinel_signal' => '1'], from('8.8.8.8')); // Not a page.

    $counts = app(Siteinel::class)->visits()->hours(0)[0]['counts'];
    expect($counts)->toMatchArray(['passed' => 2, 'blocked_country' => 1, 'blocked_ai' => 1])->and(array_sum($counts))->toBe(4);

    app(Siteinel::class)->put('siteinel.credentials', ['id' => 'sec-1', 'secret' => str_repeat('s', 43)]);
    Http::fake([API.'visits' => Http::response(['accepted' => 1], 202)]);
    expect(app(Sync::class)->sendVisits())->toBe('sent')->and(app(Sync::class)->sendVisits())->toBeNull();
    Http::assertSent(fn (Request $request): bool => $request->url() === API.'visits' && $request['hours'][0]['counts']['passed'] === 2);
    $this->travel(61)->minutes();
    expect(app(Sync::class)->sendVisits())->toBe('sent');
});

test('the country file is fetched only when it is needed, and only when the App signed it', function () {
    expect(app(Sync::class)->pullCountries())->toBeNull();
    $site = onPlan('scout');
    unlink($this->countryFile);
    $site->put(Siteinel::APP_KEYS, ['app-1' => $this->public]);
    $site->put('siteinel.credentials', ['id' => 'sec-1', 'secret' => str_repeat('s', 43)]);
    $good = ArtifactSigner::sign(CountryUpdater::pack(CountryFile::build([['1.0.1.0', '1.0.1.255', 'CN']], '2027-01'), '2027-01'), 'app-1', $this->private);
    Http::fakeSequence(API.'countries*')->push(['version' => '2027-02'] + $good)->push($good);

    expect(app(Sync::class)->pullCountries())->toBe('failed')->and(is_file($this->countryFile))->toBeFalse()
        ->and(app(Sync::class)->pullCountries())->toBe('updated')
        ->and(CountryFile::open($this->countryFile)?->version)->toBe('2027-01')
        ->and(app(Sync::class)->pullCountries())->toBe('current');
});
