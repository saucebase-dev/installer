<?php

namespace Saucebase\Installer\Console\Commands;

/** Short for `php artisan saucebase:module-disable-updates` in the app it is run in. */
class DisableUpdatesCommand extends AppCommand
{
    protected string $artisan = 'saucebase:module-disable-updates';

    protected $signature = 'disable-updates
                            {modules?* : Module names (billing)}';

    protected $description = 'Keep modules of the Saucebase application in the current directory at their current version';
}
