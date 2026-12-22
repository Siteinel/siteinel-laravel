<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Siteinel\Core\Robots\Finding;
use Siteinel\Core\Robots\RobotsCheck;
use Siteinel\Laravel\Help;
use Siteinel\Laravel\RobotsReport;
use Siteinel\Laravel\Siteinel;
use Siteinel\Laravel\VisitReport;

const BOT = ['User-Agent' => 'GPTBot/1.2'];

test('llms.txt is served to AI bots, closed site or not, and never in place of the site\'s own', function () {
    $this->get('/llms.txt', from('8.8.8.8', BOT))->assertForbidden();
    app(Siteinel::class)->saveSettings(['llms_txt' => "# Shop\r\n\r\n> Lamps.\0", 'decoys' => true]);

    $this->get('/llms.txt', from('8.8.8.8', BOT))->assertOk()->assertContent("# Shop\n\n> Lamps.\n")->assertHeader('Content-Type', 'text/plain; charset=utf-8');
    $this->get('/', from('8.8.8.8', BOT))->assertForbidden();
    expect(app(Siteinel::class)->decoys())->not->toHaveKey('llms')
        ->and(app(Help::class)->robotsTxt())->toContain('Allow: /llms.txt')->not->toContain('Disallow: /llms.txt');

    Route::get('/llms.txt', fn (): string => 'ours');
    $this->get('/llms.txt', from('8.8.8.8', BOT))->assertOk()->assertContent('ours');
});

test('the catalog points AI clients to the MCP server of the site', function () {
    $this->get('/.well-known/ai-catalog.json', from('8.8.8.8'))->assertNotFound();
    app(Siteinel::class)->saveSettings(['mcp_path' => 'mcp/site']);
    $entry = $this->get('/.well-known/ai-catalog.json', from('8.8.8.8', BOT))->assertOk()->assertHeader('Content-Type', 'application/ai-catalog+json')->json('entries.0');
    expect($entry['data']['remotes'][0]['url'])->toBe(url('/mcp/site'));

    app(Siteinel::class)->saveSettings(['mcp_path' => 'https://elsewhere.example/<b>']);
    expect(app(Siteinel::class)->settings()['mcp_path'])->toBe('');
});

test('the help page checks the robots.txt on the server', function () {
    $file = public_path('robots.txt');
    $before = is_file($file) ? file_get_contents($file) : null;
    try {
        file_put_contents($file, "Disallow: /x\nUser-agent: *\nDisallow: /backup/\n");
        $part = collect(app(Help::class)->parts())->firstWhere('id', 'robots-check');
        expect(implode("\n", $part['steps']))->toContain('Problem, Line 1: This rule comes before')->toContain('Disallow does not hide /backup/')->toContain('GPTBot');
    } finally {
        $before === null ? unlink($file) : file_put_contents($file, $before);
    }
});

test('every finding of the check has words', function () {
    preg_match_all("/new Finding\('([a-z_]+)'/", (string) file_get_contents((new ReflectionClass(RobotsCheck::class))->getFileName()), $codes);
    expect($codes[1])->not->toBeEmpty();
    foreach (array_unique($codes[1]) as $code) {
        expect(RobotsReport::message(new Finding($code, Finding::ADVICE, null, 'x')))->not->toBe($code);
    }
});

test('the numbers of all visits last 30 days, and no hour counts twice', function () {
    $this->travelTo('2026-12-10 10:30:00');
    $this->get('/', from('8.8.8.8'));
    $this->get('/', from('8.8.8.8', BOT));
    $numbers = fn (): array => array_column(app(VisitReport::class)->periods(), 'total');
    expect($numbers())->toBe([2, 2, 2]);
    Artisan::call('siteinel:report');
    expect($numbers())->toBe([2, 2, 2]);

    $this->travelTo('2026-12-10 11:05:00');
    Artisan::call('siteinel:report');
    Artisan::call('siteinel:report');
    $this->get('/', from('8.8.8.8'));
    expect($numbers())->toBe([3, 3, 3]);

    $this->travelTo('2026-12-10 12:05:00');
    Artisan::call('siteinel:report');
    $this->travelTo('2026-12-20 11:05:00');
    Artisan::call('siteinel:report');
    expect($numbers())->toBe([0, 0, 3]);
    expect(array_values(app(VisitReport::class)->periods())[2]['counts'])->toMatchArray(['passed' => 2, 'blocked_ai' => 1]);
});

test('every text is translated, with its placeholders', function () {
    $texts = json_decode((string) file_get_contents(dirname(__DIR__).'/resources/lang/de.json'), true);
    foreach (glob(dirname(__DIR__).'/src/*.php') as $file) {
        preg_match_all("/__\('((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents($file), $found);
        foreach ($found[1] as $text) {
            expect(array_key_exists(str_replace("\\'", "'", $text), $texts))->toBeTrue($text);
        }
    }
    foreach (glob(dirname(__DIR__).'/resources/lang/*.json') as $file) {
        $lang = json_decode((string) file_get_contents($file), true);
        expect(array_keys($lang))->toBe(array_keys($texts));
        foreach ($lang as $text => $translation) {
            preg_match_all('/(?<![a-z0-9]):[a-z]+\b/', $text, $names);
            foreach ($names[0] as $name) {
                expect($translation)->toContain($name);
            }
        }
    }
    app()->setLocale('de');
    expect(__('Passed at once'))->not->toBe('Passed at once');
});
