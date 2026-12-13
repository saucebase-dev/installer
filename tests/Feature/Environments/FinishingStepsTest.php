<?php

namespace Saucebase\Installer\Tests\Feature\Environments;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Process;
use Saucebase\Installer\Console\Commands\InstallCommand;
use Saucebase\Installer\Environments\NativeEnvironment;
use Saucebase\Installer\Tests\TestCase;

/** What every driver does once its own install steps succeeded: build the frontend, then check the app boots. */
class FinishingStepsTest extends TestCase
{
    /** The app's folder: empty and its own, so no file on the host decides a step. */
    private string $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->target = sys_get_temp_dir().'/saucebase-finishing-'.uniqid();
        mkdir($this->target);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->target);

        parent::tearDown();
    }

    public function test_the_frontend_is_built_so_the_app_works_straight_away(): void
    {
        Process::fake([
            "'which' *" => Process::result('/usr/local/bin/npm'),
            "'npm' 'install'*" => Process::result(),
            "'npm' 'run' 'build'*" => Process::result(),
            "*'about'*" => Process::result(),
        ]);
        $command = $this->command();

        $this->assertSame(Command::SUCCESS, $this->environment()->run($command));

        Process::assertRan(fn ($process) => $process->command === ['npm', 'install']);
        Process::assertRan(fn ($process) => $process->command === ['npm', 'run', 'build']);
        $this->assertNotContains('Install frontend dependencies: `npm install`', $command->steps);
    }

    public function test_without_npm_the_build_is_left_to_the_next_steps(): void
    {
        Process::fake([
            "'which' *" => Process::result(''),
            "*'about'*" => Process::result(),
        ]);
        $command = $this->command();

        $this->assertSame(Command::SUCCESS, $this->environment()->run($command));

        Process::assertDidntRun(fn ($process) => $process->command === ['npm', 'install']);
        $this->assertContains('Install frontend dependencies: `npm install`', $command->steps);
    }

    public function test_a_failed_build_warns_but_keeps_the_install(): void
    {
        Process::fake([
            "'which' *" => Process::result('/usr/local/bin/npm'),
            "'npm' 'install'*" => Process::result(),
            "'npm' 'run' 'build'*" => Process::result(errorOutput: 'boom', exitCode: 1),
            "*'about'*" => Process::result(),
        ]);
        $command = $this->command();

        $this->assertSame(Command::SUCCESS, $this->environment()->run($command));

        $this->assertNotEmpty($command->warnings);
        $this->assertContains('Install frontend dependencies: `npm install`', $command->steps);
    }

    /** Boost comes with core but is set up per agent, and the modules' guidance reaches the agent only after it. */
    public function test_the_next_steps_say_how_to_set_up_the_ai_agent(): void
    {
        Process::fake([
            "'which' *" => Process::result(''),
            "*'about'*" => Process::result(),
        ]);
        $command = $this->command();

        $this->assertSame(Command::SUCCESS, $this->environment()->run($command));

        $this->assertContains('Set up your AI agent: `php artisan boost:install`, then `php artisan modules:boost && php artisan boost:update --discover`', $command->steps);
    }

    /** An app installed without auth (`--modules=none`) is told how to add sign-in pages. */
    public function test_the_next_steps_say_how_to_add_auth_when_it_is_missing(): void
    {
        Process::fake([
            "'which' *" => Process::result(''),
            "*'about'*" => Process::result(),
        ]);
        $command = $this->command();

        $this->assertSame(Command::SUCCESS, $this->environment()->run($command));

        $this->assertContains('Add sign-in pages, which the dashboard and the admin panel need: `php artisan saucebase:module-install auth`', $command->steps);
    }

    public function test_an_app_that_does_not_boot_is_not_reported_as_installed(): void
    {
        Process::fake([
            "'which' *" => Process::result(''),
            "*'about'*" => Process::result(errorOutput: 'Class "App\Providers\ModuleServiceProvider" not found', exitCode: 1),
        ]);
        $command = $this->command();

        $this->assertSame(Command::FAILURE, $this->environment()->run($command));

        $this->assertNull($command->steps, 'no success callout');
        $this->assertSame('Checking the app boots', $command->failedStep);
        $this->assertSame(['Checking the app boots: Class "App\Providers\ModuleServiceProvider" not found'], $command->warnings);
    }

    private function environment(): NativeEnvironment
    {
        return new class extends NativeEnvironment
        {
            protected function boot(InstallCommand $command): int
            {
                return InstallCommand::SUCCESS;
            }
        };
    }

    private function command(): InstallCommand
    {
        return new class($this->target) extends InstallCommand
        {
            /** @var string[]|null */
            public ?array $steps = null;

            public ?string $failedStep = null;

            /** @var string[] */
            public array $warnings = [];

            public function __construct(private string $target) {}

            public function targetPath(): string
            {
                return $this->target;
            }

            public function promptForModules(): void {}

            public function displaySuccess(array $steps = []): void
            {
                $this->steps = $steps;
            }

            public function displayFailure(?string $step = null, array $resumeOptions = []): void
            {
                $this->failedStep = $step;
            }

            public function warnFailed(string $label): void
            {
                $this->warnings[] = "{$label}: {$this->lastFailure}";
            }

            public function warn($string, $verbosity = null): void
            {
                $this->warnings[] = $string;
            }

            public function line($string, $style = null, $verbosity = null): void {}

            public function info($string, $verbosity = null): void {}
        };
    }
}
