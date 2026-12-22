<?php

namespace Siteinel\Laravel\Console;

use Illuminate\Console\Command;
use InvalidArgumentException;
use Siteinel\Core\Api\ApiException;
use Siteinel\Laravel\Siteinel;
use Siteinel\Laravel\Sync;

class ConnectCommand extends Command
{
    protected $signature = 'siteinel:connect {code? : The setup code from your Siteinel account, such as BCDF-2345}';

    protected $description = 'Connect this site to your Siteinel account';

    public function handle(Siteinel $site, Sync $sync): int
    {
        $code = $this->argument('code') ?? $this->ask('Setup code for '.$site->domain());
        try {
            $sync->connect((string) $code);
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } catch (ApiException $e) {
            $this->components->error($e->isUnreachable() ? 'Could not reach Siteinel. Please try again in a moment.' : $e->getMessage());

            return self::FAILURE;
        }
        $this->components->info("Connected as {$site->domain()} ({$site->plan()->value}).");

        return $this->call('siteinel:status');
    }
}
