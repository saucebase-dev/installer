<?php

namespace Saucebase\Installer\Console\Commands;

/** Short for `php artisan saucebase:module-enable-updates` in the app it is run in. */
class EnableUpdatesCommand extends AppCommand
{
    protected string $artisan = 'saucebase:module-enable-updates';

    protected $signature = 'enable-updates
                            {modules?* : Module names (billing)}';

    protected $description = 'Let Composer update modules of the Saucebase application in the current directory again';
}
