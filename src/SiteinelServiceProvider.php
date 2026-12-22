<?php

namespace Siteinel\Laravel;

use Composer\InstalledVersions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Siteinel\Core\Api\Transport;
use Siteinel\Laravel\Console\ConnectCommand;
use Siteinel\Laravel\Console\CountriesCommand;
use Siteinel\Laravel\Console\DisconnectCommand;
use Siteinel\Laravel\Console\ReportCommand;
use Siteinel\Laravel\Console\StatusCommand;
use Siteinel\Laravel\Console\SyncCommand;
use Siteinel\Laravel\Http\ProtectSite;
use Siteinel\Laravel\Http\SiteinelController;
use Siteinel\Laravel\Storage\DatabaseListStore;
use Siteinel\Laravel\Storage\DatabaseStateStore;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class SiteinelServiceProvider extends PackageServiceProvider
{
    /** Modules that switch the protection on themselves, when they are enabled. */
    private const HOSTS = ['siteinel/guard'];

    public function configurePackage(Package $package): void
    {
        $package
            ->name('siteinel')
            ->hasConfigFile()
            ->hasCommands([ConnectCommand::class, CountriesCommand::class, DisconnectCommand::class, ReportCommand::class, StatusCommand::class, SyncCommand::class]);
    }

    public function packageRegistered(): void
    {
        // Laravel merges no package config once the host's is cached, or when the host has a config/siteinel.php
        // of its own without these keys.
        $config = $this->app->make(Config::class);
        $config->set('siteinel', (array) $config->get('siteinel', []) + require dirname(__DIR__).'/config/siteinel.php');

        $this->app->bind(Transport::class, HttpTransport::class);
        $this->app->scoped(DatabaseStateStore::class, static fn (Application $app): DatabaseStateStore => new DatabaseStateStore($app['db'], $app['encrypter'], $app->make(Config::class)->get('siteinel.connection')));
        $this->app->scoped(DatabaseListStore::class, static fn (Application $app): DatabaseListStore => new DatabaseListStore($app->make(DatabaseStateStore::class), dirname(__DIR__).'/resources/baseline-list.json'));
        $this->app->scoped(Siteinel::class);
        $this->app->scoped(Sync::class);
    }

    public function packageBooted(): void
    {
        Blade::directive('siteinelScript', static fn (): string => '<?php echo app(\\'.Siteinel::class.'::class)->script(); ?>');
        $this->loadJsonTranslationsFrom(dirname(__DIR__).'/resources/lang');
        foreach (self::HOSTS as $module) {
            if (InstalledVersions::isInstalled($module)) {
                return; // Its migrations run when the module is enabled.
            }
        }
        $this->loadMigrationsFrom(self::migrations());
        self::protect($this->app);
    }

    public static function migrations(): string
    {
        return dirname(__DIR__).'/database/migrations';
    }

    /** Switch the protection on: the check on every request, the App's way in, and the scheduled work. */
    public static function protect(Application $app): void
    {
        // Last of the global middleware: the proxies are known by then, and routing has not started.
        /** @var HttpKernel $kernel */
        $kernel = $app->make(Kernel::class);
        $kernel->pushMiddleware(ProtectSite::class);
        if (! $app->routesAreCached()) {
            Route::get(Siteinel::SCRIPT_PATH, [SiteinelController::class, 'script'])->name('siteinel.script');
            Route::post(Siteinel::PUSH_PATH, [SiteinelController::class, 'push'])->name('siteinel.push');
        }
        $app->booted(static function () use ($app): void {
            if ($app->runningInConsole() && $app->make(Config::class)->get('siteinel.schedule', true)) {
                $schedule = $app->make(Schedule::class);
                $schedule->command('siteinel:sync')->hourly()->withoutOverlapping()->onOneServer();
                // On every server: the file is on its own disk.
                $schedule->command('siteinel:countries')->hourlyAt(7)->withoutOverlapping();
                $schedule->command('siteinel:report')->everyMinute()->withoutOverlapping()->onOneServer();
            }
        });
    }
}
