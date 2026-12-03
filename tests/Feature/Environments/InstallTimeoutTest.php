<?php

namespace Saucebase\Installer\Tests\Feature\Environments;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Saucebase\Installer\Console\Commands\InstallCommand;
use Saucebase\Installer\Environments\NativeEnvironment;
use Saucebase\Installer\Tests\Feature\TestableInstallCommand;
use Saucebase\Installer\Tests\TestCase;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeoutException;
use Symfony\Component\Process\Process;

/** A step that runs out of time ends like any failed step: why, the step, and how to resume. */
class InstallTimeoutTest extends TestCase
{
    public function test_a_timed_out_step_names_the_command_and_prints_the_resume_command(): void
    {
        $command = new class extends TestableInstallCommand
        {
            /** @var string[] */
            public array $warned = [];

            public ?string $failedAt = null;

            public bool $failureShown = false;

            public function install(): int
            {
                $process = new Process(['docker', 'compose', 'exec', '-T', 'app', 'php', 'artisan', 'optimize:clear']);
                $process->setTimeout(120);

                throw ProcessTimedOutException::make(
                    new SymfonyTimeoutException($process, SymfonyTimeoutException::TYPE_GENERAL),
                    new ProcessResult($process),
                );
            }

            public function warn($string, $verbosity = null): void
            {
                $this->warned[] = $string;
            }

            public function promptForModules(): void {}

            public function displayFailure(?string $step = null, array $resumeOptions = []): void
            {
                $this->failedAt = $step;
                $this->failureShown = true;
            }
        };
        $command->fakeOptions = ['path' => sys_get_temp_dir()];

        $result = (new NativeEnvironment)->run($command);

        $this->assertSame(InstallCommand::FAILURE, $result);
        $this->assertTrue($command->failureShown);
        $this->assertSame('Running `docker compose exec -T app php artisan optimize:clear`', $command->failedAt);
        $this->assertSame(['`docker compose exec -T app php artisan optimize:clear` ran longer than 120 seconds, so it was stopped.'], $command->warned);
    }
}
