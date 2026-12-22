<?php

namespace Siteinel\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/** @mixin \Siteinel\Laravel\Siteinel */
class Siteinel extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Siteinel\Laravel\Siteinel::class;
    }
}
