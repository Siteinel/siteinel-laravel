<?php

namespace Siteinel\Laravel\Console;

use Illuminate\Console\Command;
use Siteinel\Core\Api\ApiException;
use Siteinel\Laravel\Siteinel;
use Siteinel\Laravel\StatusReport;
use Siteinel\Laravel\Sync;

class StatusCommand extends Command
{
    protected $signature = 'siteinel:status {--push : Also ask Siteinel for a test push (paid plans)}';

    protected $description = 'Show how this site is protected';

    public function handle(Siteinel $site, StatusReport $report, Sync $sync): int
    {
        foreach ($report->rows() as $label => $value) {
            $this->components->twoColumnDetail($label, $value);
        }
        foreach ($site->activity()->totals() as $kind => $count) {
            $this->components->twoColumnDetail('Last 30 days, '.$kind, (string) $count);
        }
        if (($lines = $site->missingRobotsLines()) !== '') {
            $this->components->warn('Add these lines to public/robots.txt, so that well-behaved crawlers stay away from the decoys:');
            $this->line($lines);
        }

        return $this->option('push') ? $this->testPush($sync) : self::SUCCESS;
    }

    private function testPush(Sync $sync): int
    {
        try {
            $sync->testPush();
        } catch (ApiException $e) {
            $this->components->error('The test push did not get through: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->components->info('Asked Siteinel for a test push. "Last push" shows when it arrives.');

        return self::SUCCESS;
    }
}
