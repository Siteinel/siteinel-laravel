<?php

namespace Siteinel\Laravel\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Orchestra\Testbench\TestCase as Orchestra;
use Siteinel\Laravel\SiteinelServiceProvider;

class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [SiteinelServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'app.url' => 'https://example.com',
            'app.name' => 'Example',
            'database.default' => 'testing',
            'cache.default' => 'array',
            'siteinel.api_base' => 'https://api.siteinel.test/api/v1',
        ]);
    }

    protected function defineRoutes($router): void
    {
        $router->get('/', fn () => response('<html><body><h1>Home</h1></body></html>'));
        $router->get('/blog/{slug}', fn (string $slug) => response("<html><body>{$slug}</body></html>"));
        $router->get('/data', fn () => ['ok' => true]);
        $router->post('/contact', fn () => 'sent');
        $router->get('/login', fn () => 'login');
    }
}
