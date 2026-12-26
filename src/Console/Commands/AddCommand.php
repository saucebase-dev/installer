<?php

namespace Saucebase\Installer\Console\Commands;

/**
 * Short for `php artisan saucebase:module-install` in the app it is run in. The
 * install itself, with its options and questions, is core's.
 */
class AddCommand extends AppCommand
{
    protected string $artisan = 'saucebase:module-install';

    protected $signature = 'add
                            {modules?* : Module names (billing). Omit to pick from a list}';

    protected $description = 'Add modules to the Saucebase application in the current directory';

    protected $help = 'Runs <info>php artisan saucebase:module-install</info> in the application, in its container when it runs on Docker. '
        .'Takes the same options, such as <info>--state=showcase</info>: <info>php artisan saucebase:module-install --help</info> lists them.';
}
