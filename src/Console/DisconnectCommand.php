<?php

namespace Siteinel\Laravel\Console;

use Illuminate\Console\Command;
use Siteinel\Laravel\Sync;

class DisconnectCommand extends Command
{
    protected $signature = 'siteinel:disconnect {--force : Do not ask}';

    protected $description = 'Forget the Siteinel account of this site; protection goes on with the bundled list';

    public function handle(Sync $sync): int
    {
        if (! $this->option('force') && ! $this->confirm('Disconnect this site from its Siteinel account?')) {
            return self::FAILURE;
        }
        $sync->disconnect();
        $this->components->info('Disconnected.');

        return self::SUCCESS;
    }
}
