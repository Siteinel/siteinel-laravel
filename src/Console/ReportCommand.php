<?php

namespace Siteinel\Laravel\Console;

use Illuminate\Console\Command;
use Siteinel\Laravel\Siteinel;
use Siteinel\Laravel\Sync;

class ReportCommand extends Command
{
    protected $signature = 'siteinel:report';

    protected $description = 'Send the collected behavior reports when they are due, and fetch a list the App announced';

    public function handle(Siteinel $site, Sync $sync): int
    {
        $site->forgetStored();
        if ($sync->pullWasAsked()) {
            $sync->pullList();
        }
        $outcome = $sync->report();
        $sync->sendVisits();
        $sync->keepVisits();
        $site->activity()->prune();
        $this->components->info('Reports: '.($outcome ?? 'nothing is due').'.');

        return $outcome === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
