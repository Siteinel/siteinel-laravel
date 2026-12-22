<?php

namespace Siteinel\Laravel\Console;

use Illuminate\Console\Command;
use Siteinel\Laravel\Siteinel;
use Siteinel\Laravel\Sync;

class SyncCommand extends Command
{
    protected $signature = 'siteinel:sync {--now : Also when no update is due}';

    protected $description = 'Refresh the account and fetch the IP and user agent list when an update is due';

    public function handle(Siteinel $site, Sync $sync): int
    {
        rescue(static fn () => $site->failedCaptchas()->prune(now()->getTimestamp())); // No reason to miss an update.
        $outcome = $sync->run();
        if ($this->option('now') && $site->connected()) {
            $outcome = $sync->refreshAccount() ? $sync->pullList(true) : 'error';
        }
        if ($outcome === 'error') {
            $this->components->error('Siteinel answered: '.($site->status()['last_error'] ?? 'nothing').'. Protection goes on with the list this site has.');

            return self::FAILURE;
        }
        $this->components->info($site->connected() ? 'List: '.($outcome ?? 'no update is due').'.' : 'No account: the list that comes with the package is in use.');

        return self::SUCCESS;
    }
}
