<?php

namespace Siteinel\Laravel\Console;

use Illuminate\Console\Command;
use Siteinel\Laravel\Sync;

class CountriesCommand extends Command
{
    protected $signature = 'siteinel:countries';

    protected $description = 'Fetch the file that says which country an address is in, when this site blocks countries';

    public function handle(Sync $sync): int
    {
        $outcome = $sync->pullCountries();
        $this->components->info('Countries: '.($outcome ?? 'not needed').'.');

        return $outcome === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
