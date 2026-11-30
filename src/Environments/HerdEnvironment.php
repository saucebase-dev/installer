<?php

namespace Saucebase\Installer\Environments;

class HerdEnvironment extends LinkedSiteEnvironment
{
    public function name(): string
    {
        return 'herd';
    }

    public function label(): string
    {
        return 'Laravel Herd';
    }
}
