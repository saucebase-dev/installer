<?php

namespace Saucebase\Installer\Tests\Feature\Environments;

use Saucebase\Installer\Console\Commands\InstallCommand;
use Saucebase\Installer\Environments\DockerEnvironment;
use Saucebase\Installer\Environments\NativeEnvironment;
use Saucebase\Installer\Tests\TestCase;

/**
 * The helpers every environment shares: reading the new app's .env, parsing
 * --modules, and telling the user where to cd.
 */
class EnvironmentHelpersTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/sb-env-helpers-'.uniqid();
        mkdir($this->tmp, 0755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->tmp).' '.escapeshellarg($this->tmp.'-sibling'));
        parent::tearDown();
    }

    public function test_an_env_value_is_read_without_its_quotes(): void
    {
        file_put_contents($this->tmp.'/.env', "APP_URL=\"https://shop.test\"\nDEMO_PASSWORD='s3cret'\n");

        $this->assertSame('https://shop.test', $this->readEnv('APP_URL'));
        $this->assertSame('s3cret', $this->readEnv('DEMO_PASSWORD'));
    }

    /** APP_URL must not match APP_URL_PREFIX or a commented-out line. */
    public function test_an_env_value_is_matched_by_its_whole_key(): void
    {
        file_put_contents($this->tmp.'/.env', "APP_URL_PREFIX=/admin\n# APP_URL=http://old.test\nAPP_URL=https://shop.test\n");

        $this->assertSame('https://shop.test', $this->readEnv('APP_URL'));
    }

    public function test_a_key_with_regex_characters_is_matched_literally(): void
    {
        file_put_contents($this->tmp.'/.env', "AXB=wrong\nA.B=right\n");

        $this->assertSame('right', $this->readEnv('A.B'));
    }

    public function test_a_missing_env_or_key_reads_as_null(): void
    {
        $this->assertNull($this->readEnv('APP_URL'));

        file_put_contents($this->tmp.'/.env', "APP_NAME=Shop\n");

        $this->assertNull($this->readEnv('APP_URL'));
    }

    public function test_module_names_are_lowercased_and_empty_entries_dropped(): void
    {
        $this->assertSame(
            ['saucebase/auth', 'saucebase/billing', 'acme/reports'],
            $this->modules('Auth,, BILLING ,acme/reports,'),
        );
    }

    public function test_none_selects_no_modules(): void
    {
        $this->assertSame([], $this->modules('none'));
    }

    /** /tmp/app-sibling starts with /tmp/app but is not inside it. */
    public function test_a_sibling_sharing_the_folder_name_prefix_is_given_as_an_absolute_path(): void
    {
        mkdir($this->tmp.'-sibling');
        $cwd = getcwd();
        chdir($this->tmp);

        try {
            $steps = $this->cdStep($this->tmp.'-sibling');
        } finally {
            chdir($cwd);
        }

        $this->assertSame(['cd '.realpath($this->tmp.'-sibling')], $steps);
    }

    public function test_a_demo_install_tells_the_user_the_demo_password(): void
    {
        file_put_contents($this->tmp.'/.env', "DEMO_PASSWORD=s3cret\n");

        $steps = $this->environment()->exposedDemoStep($this->command(demo: true));

        $this->assertCount(1, $steps);
        $this->assertStringContainsString('`s3cret`', $steps[0]);
    }

    /** The accounts come from the app: what the state's seeders declare (`modules:demo-accounts`). */
    public function test_a_demo_names_its_featured_accounts_to_sign_in_with(): void
    {
        file_put_contents($this->tmp.'/.env', "DEMO_PASSWORD=s3cret\n");
        $environment = $this->environment([
            ['module' => 'auth', 'email' => 'chef@saucebase.dev', 'description' => 'admin, sees everything', 'featured' => true],
            ['module' => 'auth', 'email' => 'support@saucebase.dev', 'description' => 'support staff', 'featured' => false],
            ['module' => 'tenancy', 'email' => 'owner@saucebase.dev', 'description' => 'owns Acme and Globex', 'featured' => true],
        ]);

        $steps = $environment->exposedDemoStep($this->command(demo: true));

        $this->assertSame(['--state=showcase'], array_values(array_filter($environment->asked, fn (string $arg) => str_starts_with($arg, '--state'))));
        $this->assertSame(['Sign in as `chef@saucebase.dev` (admin, sees everything) or `owner@saucebase.dev` (owns Acme and Globex) with the password `s3cret`, saved in .env as DEMO_PASSWORD. Every demo account: `php artisan modules:demo-accounts --state=showcase`'], $steps);
    }

    /** A template's demo is its default state, and names the template's own account. */
    public function test_a_template_demo_names_the_templates_own_account(): void
    {
        file_put_contents($this->tmp.'/.env', "DEMO_PASSWORD=s3cret\n");
        $environment = $this->environment([
            ['module' => 'uptime', 'email' => 'uptime@saucebase.dev', 'description' => 'owns the demo sites', 'featured' => true],
        ]);

        $steps = $environment->exposedDemoStep($this->command(demo: true, template: 'saucebase/uptime'));

        $this->assertContains('--state=default', $environment->asked);
        $this->assertSame(['Sign in as `uptime@saucebase.dev` (owns the demo sites) with the password `s3cret`, saved in .env as DEMO_PASSWORD. Every demo account: `php artisan modules:demo-accounts --state=default`'], $steps);
    }

    public function test_a_demo_that_features_no_account_gives_the_password_only(): void
    {
        file_put_contents($this->tmp.'/.env', "DEMO_PASSWORD=s3cret\n");

        $steps = $this->environment([])->exposedDemoStep($this->command(demo: true, template: 'saucebase/uptime'));

        $this->assertSame(['Demo accounts use the password `s3cret`, saved in .env as DEMO_PASSWORD'], $steps);
    }

    /** Without a demo nothing was seeded: no accounts to look up, only the password. */
    public function test_a_template_without_demo_content_names_no_account(): void
    {
        file_put_contents($this->tmp.'/.env', "DEMO_PASSWORD=s3cret\n");
        $environment = $this->environment([['module' => 'auth', 'email' => 'chef@saucebase.dev', 'description' => 'admin', 'featured' => true]]);

        $steps = $environment->exposedDemoStep($this->command(template: 'saucebase/uptime'));

        $this->assertSame([], $environment->asked);
        $this->assertSame(['Demo accounts use the password `s3cret`, saved in .env as DEMO_PASSWORD'], $steps);
    }

    public function test_without_demo_content_no_password_is_shown(): void
    {
        file_put_contents($this->tmp.'/.env', "DEMO_PASSWORD=s3cret\n");

        $this->assertSame([], $this->environment()->exposedDemoStep($this->command()));
    }

    /** A clean install has no accounts: the owner signs up, then makes that account the admin. */
    public function test_without_demo_content_auth_says_how_to_become_admin(): void
    {
        mkdir($this->tmp.'/modules/auth', recursive: true);

        $this->assertSame(
            ['Sign up, then make your account the admin: `php artisan auth:make-admin you@example.com`'],
            $this->environment()->exposedDemoStep($this->command()),
        );
    }

    /** On Docker, `.env` names hosts only the containers resolve: the commands it prints run in the app container. */
    public function test_docker_prints_its_artisan_commands_for_the_container(): void
    {
        $docker = new class extends DockerEnvironment
        {
            protected function artisanOutput(InstallCommand $command, array $args): ?string
            {
                return (string) json_encode([['email' => 'chef@saucebase.dev', 'description' => 'admin', 'featured' => true]]);
            }

            public function exposedDemoStep(InstallCommand $command): array
            {
                return $this->demoStep($command);
            }
        };
        mkdir($this->tmp.'/modules/auth', recursive: true);

        $this->assertStringContainsString('`docker compose exec app php artisan auth:make-admin you@example.com`', $docker->exposedDemoStep($this->command())[0]);

        file_put_contents($this->tmp.'/.env', "DEMO_PASSWORD=s3cret\n");
        $this->assertStringContainsString('`docker compose exec app php artisan modules:demo-accounts --state=showcase`', $docker->exposedDemoStep($this->command(demo: true))[0]);
    }

    /** Without auth the app has no sign-in pages, and the dashboard and the admin panel need them. */
    public function test_without_auth_the_next_steps_say_how_to_add_it(): void
    {
        $this->assertSame(
            ['Add sign-in pages, which the dashboard and the admin panel need: `php artisan saucebase:module-install auth`'],
            $this->environment()->exposedAuthStep($this->command()),
        );
    }

    public function test_with_auth_no_step_asks_to_add_it(): void
    {
        mkdir($this->tmp.'/modules/auth', recursive: true);

        $this->assertSame([], $this->environment()->exposedAuthStep($this->command()));
    }

    public function test_docker_adds_auth_in_the_container(): void
    {
        $docker = new class extends DockerEnvironment
        {
            public function exposedAuthStep(InstallCommand $command): array
            {
                return $this->authStep($command);
            }
        };

        $this->assertStringContainsString('`docker compose exec app php artisan saucebase:module-install auth`', $docker->exposedAuthStep($this->command())[0]);
    }

    public function test_docker_sets_up_the_ai_agent_in_the_container(): void
    {
        $docker = new class extends DockerEnvironment
        {
            public function exposedAgentStep(): array
            {
                return $this->agentStep();
            }
        };

        $this->assertSame(
            ['Set up your AI agent: `docker compose exec app php artisan boost:install`, then `docker compose exec app php artisan modules:boost && docker compose exec app php artisan boost:update --discover`'],
            $docker->exposedAgentStep(),
        );
    }

    private function command(?string $modules = null, ?string $target = null, bool $demo = false, ?string $template = null): InstallCommand
    {
        return new class($target ?? $this->tmp, $modules, $demo, $template) extends InstallCommand
        {
            public function __construct(private string $target, private ?string $modules, private bool $demo, private ?string $template)
            {
                parent::__construct();
            }

            public function targetPath(): string
            {
                return $this->target;
            }

            public function option($key = null): string|array|bool|null
            {
                return match ($key) {
                    'modules' => $this->modules,
                    'demo' => $this->demo ?: null,
                    'template' => $this->template,
                    default => null,
                };
            }

            public function getSelectedStack(): ?string
            {
                return null;
            }

            public function getSelectedModules(): array
            {
                return [];
            }
        };
    }

    /** @param  list<array<string, mixed>>  $accounts  What `modules:demo-accounts --json` answers. */
    private function environment(array $accounts = []): NativeEnvironment
    {
        return new class($accounts) extends NativeEnvironment
        {
            /** @var string[] The artisan arguments asked for. */
            public array $asked = [];

            /** @param  list<array<string, mixed>>  $accounts */
            public function __construct(private array $accounts) {}

            protected function artisanOutput(InstallCommand $command, array $args): ?string
            {
                $this->asked = $args;

                return (string) json_encode($this->accounts);
            }

            public function exposedReadEnvValue(InstallCommand $command, string $key): ?string
            {
                return $this->readEnvValue($command, $key);
            }

            public function exposedResolveModules(InstallCommand $command): array
            {
                return $this->resolveModules($command);
            }

            public function exposedDemoStep(InstallCommand $command): array
            {
                return $this->demoStep($command);
            }

            public function exposedAuthStep(InstallCommand $command): array
            {
                return $this->authStep($command);
            }

            public function exposedCdStep(InstallCommand $command): array
            {
                return $this->cdStep($command);
            }
        };
    }

    private function readEnv(string $key): ?string
    {
        return $this->environment()->exposedReadEnvValue($this->command(), $key);
    }

    /** @return string[] */
    private function modules(string $raw): array
    {
        return $this->environment()->exposedResolveModules($this->command($raw));
    }

    /** @return string[] */
    private function cdStep(string $target): array
    {
        return $this->environment()->exposedCdStep($this->command(target: $target));
    }
}
