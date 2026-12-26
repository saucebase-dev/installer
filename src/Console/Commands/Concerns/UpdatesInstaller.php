<?php

namespace Saucebase\Installer\Console\Commands\Concerns;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Saucebase\Installer\Console\Application;

/** The installer's own version, the latest release, and moving from one to the other. */
trait UpdatesInstaller
{
    protected function currentVersion(): string
    {
        return ltrim(Application::version(), 'v');
    }

    /** Requires the new version itself: `update` keeps the global constraint, so it never crosses a major. */
    protected function updateInstaller(string $latest): ProcessResult
    {
        return Process::timeout(300)
            ->run(['composer', 'global', 'require', "saucebase/installer:^{$latest}", '--with-all-dependencies', '--no-interaction']);
    }

    /**
     * The newest published release of the installer, or null when offline.
     *
     * Packagist's p2 endpoint lists tagged releases only (dev branches live in a
     * separate ~dev.json), so index 0 is always the latest stable.
     */
    protected function latestVersion(): ?string
    {
        $package = 'saucebase/installer';

        try {
            $response = Http::timeout(2)->get("https://repo.packagist.org/p2/{$package}.json");

            if (! $response->ok()) {
                return null;
            }

            $version = $response->json("packages.{$package}.0.version");

            return is_string($version) ? ltrim($version, 'v') : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
