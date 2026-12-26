<?php

namespace Saucebase\Installer\Console\Commands;

use Illuminate\Console\Command;
use Saucebase\Installer\Console\Commands\Concerns\UpdatesInstaller;

/** Updates the CLI itself. `new` offers the same before it creates an app. */
class UpdateCommand extends Command
{
    use UpdatesInstaller;

    protected $signature = 'update';

    protected $description = 'Update the saucebase installer itself to the latest release';

    public function handle(): int
    {
        $current = $this->currentVersion();

        if ($current === '' || str_contains($current, 'dev')) {
            $this->error('This is a development version of the installer. Update it with git.');

            return self::FAILURE;
        }

        $latest = $this->latestVersion();

        if ($latest === null) {
            $this->error('Could not get the latest version from Packagist. Check your connection and try again.');

            return self::FAILURE;
        }

        if (version_compare($current, $latest, '>=')) {
            $this->info("Installer {$current} is already the latest version.");

            return self::SUCCESS;
        }

        $this->line("Updating the installer from {$current} to {$latest}...");

        $update = $this->updateInstaller($latest);

        if ($update->failed()) {
            $this->error('The update failed.');
            $this->line($update->errorOutput());
            $this->line("Run it yourself: <fg=yellow>composer global require saucebase/installer:^{$latest} --with-all-dependencies</>");

            return self::FAILURE;
        }

        $this->info("Updated the installer from {$current} to {$latest}.");

        return self::SUCCESS;
    }
}
