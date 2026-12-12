<?php

namespace Saucebase\Installer\Environments;

use Saucebase\Installer\Console\Commands\InstallCommand;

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

    /** Herd serves the app but runs no scheduler, and modules schedule their own work. */
    protected function nextSteps(InstallCommand $command): array
    {
        return [...parent::nextSteps($command), 'Run the scheduler: `php artisan schedule:work`'];
    }
}
