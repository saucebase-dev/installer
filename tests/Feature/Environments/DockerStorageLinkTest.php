<?php

namespace Saucebase\Installer\Tests\Feature\Environments;

use Illuminate\Support\Facades\Process;
use Saucebase\Installer\Console\Commands\InstallCommand;
use Saucebase\Installer\Environments\DockerEnvironment;
use Saucebase\Installer\Tests\Feature\TestableInstallCommand;
use Saucebase\Installer\Tests\TestCase;

/**
 * The link is made in the container, but the host serves the app too (the E2E server, `artisan
 * serve`): an absolute link points at /var/www, which only the container has.
 */
class DockerStorageLinkTest extends TestCase
{
    public function test_the_storage_link_is_relative_so_the_host_can_follow_it(): void
    {
        Process::fake();

        $command = new class extends TestableInstallCommand
        {
            public function line($string, $style = null, $verbosity = null): void {}

            public function info($string, $verbosity = null): void {}
        };
        $command->fakeOptions = ['path' => sys_get_temp_dir()];

        $docker = new class extends DockerEnvironment
        {
            public function link(InstallCommand $command): void
            {
                $this->createStorageLink($command);
            }
        };

        $docker->link($command);

        Process::assertRan(fn ($process) => $process->command === ['docker', 'compose', 'exec', '-T', 'app', 'php', 'artisan', 'storage:link', '--relative']);
    }
}
