<?php

namespace Saucebase\Installer\Tests\Feature\Environments;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Laravel\Prompts\Prompt;
use PHPUnit\Framework\Attributes\DataProvider;
use Saucebase\Installer\Console\Commands\InstallCommand;
use Saucebase\Installer\Environments\Environment;
use Saucebase\Installer\Environments\HerdEnvironment;
use Saucebase\Installer\Environments\LerdEnvironment;
use Saucebase\Installer\Tests\TestCase;

/** Herd and Lerd: a native install, then linked and secured at `<site>.test`. */
class LinkedSiteEnvironmentTest extends TestCase
{
    private string $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeFinishingSteps();
        Sleep::fake();
        $this->app = sys_get_temp_dir().'/acme-shop-'.uniqid();
        mkdir($this->app);
    }

    protected function tearDown(): void
    {
        @unlink($this->app.'/.env');
        @rmdir($this->app);
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function drivers(): array
    {
        return ['herd' => ['herd'], 'lerd' => ['lerd']];
    }

    public function test_herd_and_lerd_are_their_own_drivers(): void
    {
        $this->assertInstanceOf(HerdEnvironment::class, Environment::make('herd'));
        $this->assertInstanceOf(LerdEnvironment::class, Environment::make('lerd'));
    }

    #[DataProvider('drivers')]
    public function test_it_needs_its_tool(string $name): void
    {
        Process::fake(["'which' '{$name}'" => Process::result(''), "'which' *" => Process::result('/usr/local/bin/tool')]);

        $this->assertSame(["{$name} is not installed or not in PATH."], Environment::make($name)->missingPrerequisites());
    }

    #[DataProvider('drivers')]
    public function test_it_links_and_secures_the_app_after_installing_it(string $name): void
    {
        $command = $this->command(installs: true, domain: 'shop.test');

        $this->assertSame(Command::SUCCESS, Environment::make($name)->run($command));
        $this->assertSame(["{$name} link shop", "{$name} secure shop"], $command->ran);
        $this->assertStringContainsString('APP_URL=https://shop.test', (string) file_get_contents($this->app.'/.env'));
        $this->assertStringContainsString('APP_HOST=shop.test', (string) file_get_contents($this->app.'/.env'));
    }

    /** Linked before the build, the site answers 500 (no Vite manifest) until the build ends. */
    #[DataProvider('drivers')]
    public function test_it_links_the_app_only_once_the_frontend_is_built(string $name): void
    {
        Process::fake(["'which' 'npm'*" => Process::result('/usr/local/bin/npm'), "*'about'*" => Process::result()]);
        $command = $this->command(installs: true, domain: 'shop.test');

        Environment::make($name)->run($command);

        $this->assertSame(['npm install', 'npm run build', "{$name} link shop", "{$name} secure shop"], $command->ran);
    }

    #[DataProvider('drivers')]
    public function test_the_summary_says_the_tool_already_serves_the_app(string $name): void
    {
        $command = $this->command(installs: true, domain: 'shop.test');
        $env = Environment::make($name);
        $env->run($command);

        $steps = (fn (): array => $this->nextSteps($command))->call($env);

        $tool = ['herd' => 'Herd', 'lerd' => 'Lerd'][$name];
        $this->assertContains("{$tool} already serves your app: `https://shop.test`", $steps);
    }

    #[DataProvider('drivers')]
    public function test_without_ssl_it_only_links_and_serves_over_http(string $name): void
    {
        $command = $this->command(installs: true, options: ['ssl' => 'no']);

        Environment::make($name)->run($command);

        $site = basename($this->app);
        $this->assertSame(["{$name} link {$site}"], $command->ran);
        $this->assertStringContainsString("APP_URL=http://{$site}.test", (string) file_get_contents($this->app.'/.env'));
    }

    /** The failure box names the step; the tool's own output above it says why. */
    #[DataProvider('drivers')]
    public function test_a_failed_link_or_secure_says_why(string $name): void
    {
        $tool = ucfirst($name);

        foreach (["{$name} link shop" => "Linking the site to {$tool}", "{$name} secure shop" => "Securing the site with {$tool}"] as $failing => $step) {
            $command = $this->command(installs: true, domain: 'shop.test', failing: [$failing]);

            $this->assertSame(Command::FAILURE, Environment::make($name)->run($command));
            $this->assertSame([$step], $command->warned);
        }
    }

    /** Lerd's nginx container can miss the config `link` just wrote, so securing right after it fails. */
    #[DataProvider('drivers')]
    public function test_a_secure_that_fails_once_is_tried_again(string $name): void
    {
        $command = $this->command(installs: true, domain: 'shop.test', failingOnce: ["{$name} secure shop"]);

        $this->assertSame(Command::SUCCESS, Environment::make($name)->run($command));
        $this->assertSame(["{$name} link shop", "{$name} secure shop", "{$name} secure shop"], $command->ran);
        $this->assertSame([], $command->warned);
        Sleep::assertSleptTimes(1);
    }

    #[DataProvider('drivers')]
    public function test_a_secure_that_fails_twice_stops_the_install(string $name): void
    {
        $command = $this->command(installs: true, domain: 'shop.test', failing: ["{$name} secure shop"]);

        $this->assertSame(Command::FAILURE, Environment::make($name)->run($command));
        $this->assertSame(["{$name} link shop", "{$name} secure shop", "{$name} secure shop"], $command->ran);
    }

    #[DataProvider('drivers')]
    public function test_a_failed_install_is_not_linked(string $name): void
    {
        $command = $this->command(installs: false);

        $this->assertSame(Command::FAILURE, Environment::make($name)->run($command));
        $this->assertSame([], $command->ran);
    }

    public function test_lerd_runs_the_queue_and_scheduler_when_asked_to(): void
    {
        $command = $this->command(installs: true, domain: 'shop.test', options: ['workers' => 'yes']);

        (new LerdEnvironment)->run($command);

        $this->assertSame(['lerd link shop', 'lerd secure shop', 'lerd queue:start', 'lerd schedule:start'], $command->ran);
        $this->assertContains('Lerd runs the queue and scheduler. After you edit a job: `php artisan queue:restart`', $this->steps(new LerdEnvironment, $command));
    }

    /** `-n`, CI and night runs never see the question: the default, yes, is taken. */
    public function test_lerd_runs_them_without_asking_when_not_interactive(): void
    {
        Prompt::interactive(false);
        $command = $this->command(installs: true, domain: 'shop.test', options: ['workers' => null]);

        (new LerdEnvironment)->run($command);

        $this->assertSame(['lerd link shop', 'lerd secure shop', 'lerd queue:start', 'lerd schedule:start'], $command->ran);
    }

    public function test_declined_the_workers_become_a_next_step(): void
    {
        $command = $this->command(installs: true, domain: 'shop.test', options: ['workers' => 'no']);
        $env = new LerdEnvironment;

        $env->run($command);

        $this->assertSame(['lerd link shop', 'lerd secure shop'], $command->ran);
        $this->assertContains('Run the queue and scheduler: `lerd queue:start && lerd schedule:start`', $this->steps($env, $command));
    }

    /** The app already works without them: a worker that won't start is a next step, not a failed install. */
    public function test_a_worker_that_does_not_start_leaves_the_install_complete(): void
    {
        $command = $this->command(installs: true, domain: 'shop.test', options: ['workers' => 'yes'], failing: ['lerd schedule:start']);
        $env = new LerdEnvironment;

        $this->assertSame(Command::SUCCESS, $env->run($command));
        $this->assertContains('Run the scheduler: `lerd schedule:start`', $this->steps($env, $command));
    }

    public function test_a_resumed_lerd_install_keeps_the_workers_answer(): void
    {
        $command = $this->command(installs: false, options: ['workers' => 'no']);
        $env = new LerdEnvironment;
        $env->run($command);

        $this->assertSame(['--driver' => 'lerd', '--workers' => 'no'], (fn (): array => $this->resumeOptions())->call($env));
    }

    /** With its DNS off, Lerd serves `<site>.localhost` and can't issue certificates. */
    public function test_lerd_with_its_dns_off_serves_over_http_at_localhost(): void
    {
        $this->fakeLerdConfig("dns:\n    enabled: false\n    tld: test\nui:\n    enabled: true\n");
        $command = $this->command(installs: true, domain: 'shop.localhost');
        $env = new LerdEnvironment;

        $this->assertSame(Command::SUCCESS, $env->run($command));
        $this->assertSame(['lerd link shop'], $command->ran);
        $this->assertStringContainsString('APP_URL=http://shop.localhost', (string) file_get_contents($this->app.'/.env'));
        $this->assertStringContainsString('APP_HOST=shop.localhost', (string) file_get_contents($this->app.'/.env'));
        $this->assertContains("Lerd's DNS is off, so there is no HTTPS. For `https://shop.test`: `lerd dns:enable && lerd secure`", $this->steps($env, $command));
    }

    /** Lerd reads its config as YAML: a blank line inside `dns:` keeps the block's settings. */
    public function test_a_blank_line_in_lerds_dns_block_keeps_it_off(): void
    {
        $this->fakeLerdConfig("dns:\n\n    enabled: false\n    tld: test\n");
        $command = $this->command(installs: true, domain: 'shop.localhost');

        (new LerdEnvironment)->run($command);

        $this->assertSame(['lerd link shop'], $command->ran);
        $this->assertStringContainsString('APP_URL=http://shop.localhost', (string) file_get_contents($this->app.'/.env'));
    }

    /** Lerd allows a dotted suffix: the site is served under all of it. */
    public function test_lerd_serves_the_app_under_a_dotted_tld(): void
    {
        $this->fakeLerdConfig("dns:\n    enabled: true\n    tld: internal.example.com\n");
        $command = $this->command(installs: true, domain: 'shop.internal.example.com');

        (new LerdEnvironment)->run($command);

        $this->assertStringContainsString('APP_URL=https://shop.internal.example.com', (string) file_get_contents($this->app.'/.env'));
    }

    public function test_lerd_serves_the_app_at_its_configured_tld(): void
    {
        $this->fakeLerdConfig("dns:\n    enabled: true\n    tld: dev\n");
        $command = $this->command(installs: true, domain: 'shop.dev');

        (new LerdEnvironment)->run($command);

        $this->assertSame(['lerd link shop', 'lerd secure shop'], $command->ran);
        $this->assertStringContainsString('APP_URL=https://shop.dev', (string) file_get_contents($this->app.'/.env'));
    }

    public function test_herd_starts_no_workers(): void
    {
        $command = $this->command(installs: true, domain: 'shop.test', options: ['workers' => 'yes']);

        (new HerdEnvironment)->run($command);

        $this->assertSame(['herd link shop', 'herd secure shop'], $command->ran);
    }

    /** Herd runs no scheduler, and modules schedule their own work. */
    public function test_herds_summary_says_to_run_the_scheduler(): void
    {
        $command = $this->command(installs: true, domain: 'shop.test');
        $env = new HerdEnvironment;
        $env->run($command);

        $this->assertContains('Run the scheduler: `php artisan schedule:work`', $this->steps($env, $command));
    }

    /** @return string[] */
    private function steps(Environment $env, InstallCommand $command): array
    {
        return (fn (): array => $this->nextSteps($command))->call($env);
    }

    /**
     * @param  array<string, string|null>  $options
     * @param  list<string>  $failing  Commands that fail.
     * @param  list<string>  $failingOnce  Commands that fail the first time only.
     */
    private function command(bool $installs, string $domain = 'localhost', array $options = [], array $failing = [], array $failingOnce = []): InstallCommand
    {
        // Other tests aren't about the workers: declined, so only link and secure run.
        $options += ['workers' => 'no'];

        return new class($this->app, $installs, $domain, $options, $failing, $failingOnce) extends InstallCommand
        {
            /** @var list<string> */
            public array $ran = [];

            /** @var list<string> */
            public array $warned = [];

            /**
             * @param  array<string, string|null>  $options
             * @param  list<string>  $failing
             * @param  list<string>  $failingOnce
             */
            public function __construct(private string $app, private bool $installs, private string $site, private array $options, private array $failing, private array $failingOnce) {}

            public function targetPath(): string
            {
                return $this->app;
            }

            public function getDomain(): string
            {
                return $this->site;
            }

            public function optionOrNull(string $key): string|array|bool|null
            {
                return $this->options[$key] ?? null;
            }

            public function install(): int
            {
                file_put_contents($this->app.'/.env', "APP_URL=http://localhost:8000\nAPP_HOST=localhost\n");

                return $this->installs ? Command::SUCCESS : Command::FAILURE;
            }

            public function runProcess(array $command, int $timeout = 300): bool
            {
                $this->ran[] = $line = implode(' ', $command);

                if (in_array($line, $this->failingOnce, true)) {
                    $this->failingOnce = array_values(array_diff($this->failingOnce, [$line]));

                    return false;
                }

                return ! in_array($line, $this->failing, true);
            }

            public function warnFailed(string $label): void
            {
                $this->warned[] = $label;
            }

            public function promptForModules(): void {}

            public function info($string, $verbosity = null): void {}

            public function displaySuccess(array $steps = []): void {}

            public function displayFailure(?string $step = null, array $resumeOptions = []): void {}
        };
    }
}
