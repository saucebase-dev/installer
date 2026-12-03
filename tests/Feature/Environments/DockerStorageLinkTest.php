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
    /** @return string[] The warnings printed. */
    private function link(): array
    {
        $command = new class extends TestableInstallCommand
        {
            /** @var string[] */
            public array $warned = [];

            public function line($string, $style = null, $verbosity = null): void {}

            public function info($string, $verbosity = null): void {}

            public function warn($string, $verbosity = null): void
            {
                $this->warned[] = $string;
            }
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

        return $command->warned;
    }

    public function test_the_storage_link_is_relative_so_the_host_can_follow_it(): void
    {
        Process::fake();

        $this->assertSame([], $this->link());

        Process::assertRan(fn ($process) => $process->command === ['docker', 'compose', 'exec', '-T', 'app', 'php', 'artisan', 'storage:link', '--relative']);
    }

    /** The app runs without it, so the install goes on, but never silently. */
    public function test_a_failed_link_says_what_is_missing_and_how_to_make_it(): void
    {
        Process::fake(['*' => Process::result(errorOutput: 'symlink(): Permission denied', exitCode: 1)]);

        $this->assertSame(
            ['No storage link: uploaded files will not show until you run `docker compose exec app php artisan storage:link --relative`'],
            $this->link(),
        );
    }
}
