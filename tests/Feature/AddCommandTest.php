<?php

namespace Saucebase\Installer\Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Saucebase\Installer\Console\Commands\AddCommand;
use Saucebase\Installer\Tests\TestCase;
use Symfony\Component\Process\Process as SymfonyProcess;

class AddCommandTest extends TestCase
{
    private string $app;

    private string $previousDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app = sys_get_temp_dir().'/sb-add-'.uniqid();
        mkdir($this->app.'/vendor/saucebase/core', 0755, true);
        touch($this->app.'/artisan');

        // The command works on the app it is run in.
        $this->previousDirectory = (string) getcwd();
        chdir($this->app);
    }

    protected function tearDown(): void
    {
        chdir($this->previousDirectory);
        (new Filesystem)->deleteDirectory($this->app);

        parent::tearDown();
    }

    public function test_it_runs_the_apps_own_module_install(): void
    {
        Process::fake(['*' => Process::result()]);

        $this->artisan('add cookie-consent')->assertSuccessful();

        $this->assertRan([PHP_BINARY, 'artisan', 'saucebase:module-install', '--no-interaction', 'cookie-consent'], tty: false);
    }

    public function test_arguments_and_options_reach_it_as_typed(): void
    {
        Process::fake(['*' => Process::result()]);

        $this->artisan('add auth tenancy --state showcase --set=tenancy.mode=subdomain --set=auth.registration_enabled=false --force')
            ->assertSuccessful();

        $this->assertRan([
            PHP_BINARY, 'artisan', 'saucebase:module-install', '--no-interaction', 'auth', 'tenancy', '--state', 'showcase',
            '--set=tenancy.mode=subdomain', '--set=auth.registration_enabled=false', '--force',
        ], tty: false);
    }

    public function test_in_a_terminal_it_can_ask_its_questions(): void
    {
        $this->bindTerminal();

        $this->artisan('add')->assertSuccessful();

        $this->assertRan([PHP_BINARY, 'artisan', 'saucebase:module-install'], tty: true);
    }

    public function test_a_docker_app_installs_in_its_container(): void
    {
        Process::fake(['*' => Process::result()]);
        $this->makeDockerApp();

        $this->artisan('add billing')->assertSuccessful();

        $this->assertRan(['docker', 'compose', 'exec', '-T', 'app', 'php', 'artisan', 'saucebase:module-install', '--no-interaction', 'billing'], tty: false);
    }

    public function test_a_docker_app_that_kept_its_own_database_host_still_installs_in_its_container(): void
    {
        Process::fake(['*' => Process::result()]);
        touch($this->app.'/docker-compose.yml');
        file_put_contents($this->app.'/.env', "DB_HOST=127.0.0.1\nMAIL_HOST=mailpit\n");

        $this->artisan('add billing')->assertSuccessful();

        Process::assertRan(fn (PendingProcess $process) => $process->command[0] === 'docker');
    }

    public function test_a_docker_app_can_ask_its_questions_in_a_terminal(): void
    {
        $this->makeDockerApp();
        $this->bindTerminal();

        $this->artisan('add billing')->assertSuccessful();

        $this->assertRan(['docker', 'compose', 'exec', 'app', 'php', 'artisan', 'saucebase:module-install', 'billing'], tty: true);
    }

    public function test_docker_files_alone_do_not_make_it_a_docker_app(): void
    {
        Process::fake(['*' => Process::result()]);
        touch($this->app.'/docker-compose.yml');
        file_put_contents($this->app.'/.env', "DB_CONNECTION=sqlite\n");

        $this->artisan('add billing')->assertSuccessful();

        Process::assertRan(fn (PendingProcess $process) => $process->command[0] === PHP_BINARY);
    }

    public function test_the_output_and_exit_code_are_the_apps(): void
    {
        file_put_contents($this->app.'/artisan', '<?php echo implode(" ", array_slice($argv, 1)); fwrite(STDERR, "It broke"); exit(3);');

        // The real binary: a faked process streams no output, and a buffer has no separate stderr.
        $process = new SymfonyProcess([PHP_BINARY, dirname(__DIR__, 2).'/bin/saucebase', '--ansi', 'add', 'billing'], $this->app);
        $process->run();

        $this->assertSame('saucebase:module-install --no-interaction --ansi billing', $process->getOutput());
        $this->assertSame('It broke', $process->getErrorOutput());
        $this->assertSame(3, $process->getExitCode());
    }

    #[DataProvider('updateCommands')]
    public function test_turning_updates_off_and_on_runs_the_apps_own_command(string $command, string $artisan): void
    {
        Process::fake(['*' => Process::result()]);

        $this->artisan("{$command} blog auth")->assertSuccessful();

        $this->assertRan([PHP_BINARY, 'artisan', $artisan, '--no-interaction', 'blog', 'auth'], tty: false);
    }

    /** @return array<string, array{string, string}> */
    public static function updateCommands(): array
    {
        return [
            'off' => ['disable-updates', 'saucebase:module-disable-updates'],
            'on' => ['enable-updates', 'saucebase:module-enable-updates'],
        ];
    }

    #[DataProvider('missingFiles')]
    public function test_outside_a_saucebase_app_it_says_so(string $missing): void
    {
        (new Filesystem)->delete($this->app.'/'.$missing);
        (new Filesystem)->deleteDirectory($this->app.'/'.$missing);

        $this->artisan('add billing')
            ->assertFailed()
            ->expectsOutputToContain('is not a Saucebase app');

        Process::assertNothingRan();
    }

    /** @return array<string, array{string}> */
    public static function missingFiles(): array
    {
        return ['not a Laravel app' => ['artisan'], 'a Laravel app without Saucebase' => ['vendor']];
    }

    /** What the Docker driver leaves in an app. */
    private function makeDockerApp(): void
    {
        touch($this->app.'/docker-compose.yml');
        file_put_contents($this->app.'/.env', "DB_CONNECTION=mysql\nDB_HOST=mysql\n");
    }

    /** A terminal to hand over, also where the tests have none (CI). */
    private function bindTerminal(): void
    {
        Process::swap(new class extends Factory
        {
            public function newPendingProcess()
            {
                return (new class($this) extends PendingProcess
                {
                    // Symfony refuses a TTY without a real /dev/tty, even for a faked process.
                    protected function toSymfonyProcess(array|string|null $command)
                    {
                        [$tty, $this->tty] = [$this->tty, false];

                        return tap(parent::toSymfonyProcess($command), fn () => $this->tty = $tty);
                    }
                })->withFakeHandlers($this->fakeHandlers);
            }
        });
        Process::fake(['*' => Process::result()]);

        $this->bindCommand(new class extends AddCommand
        {
            protected function hasTerminal(): bool
            {
                return true;
            }
        });
    }

    /** @param  string[]  $command */
    private function assertRan(array $command, bool $tty): void
    {
        Process::assertRan(function (PendingProcess $process) use ($command, $tty): bool {
            $this->assertSame($command, $process->command);
            $this->assertSame($tty, $process->tty);
            // A module can take longer to install than any limit worth guessing.
            $this->assertNull($process->timeout);

            return true;
        });
    }
}
