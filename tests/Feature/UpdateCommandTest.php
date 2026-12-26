<?php

namespace Saucebase\Installer\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Saucebase\Installer\Console\Commands\UpdateCommand;
use Saucebase\Installer\Tests\TestCase;

/** `saucebase update` updates the CLI itself, without creating an app. */
class UpdateCommandTest extends TestCase
{
    #[DataProvider('olderVersions')]
    public function test_an_older_installer_updates_to_the_latest_release(string $current): void
    {
        $this->installed($current);
        $this->latest('v3.5.0');
        Process::fake(["'composer' *" => Process::result()]);

        $this->artisan('update')
            ->assertSuccessful()
            ->expectsOutputToContain("Updated the installer from {$current} to 3.5.0.");

        Process::assertRan(fn ($process) => $process->command === ['composer', 'global', 'require', 'saucebase/installer:^3.5.0', '--with-all-dependencies', '--no-interaction']);
    }

    /** @return array<string, array{string}> */
    public static function olderVersions(): array
    {
        return ['a minor behind' => ['3.2.2'], 'a major behind' => ['2.9.0']];
    }

    public function test_an_up_to_date_installer_runs_nothing(): void
    {
        $this->installed('3.5.0');
        $this->latest('v3.5.0');

        $this->artisan('update')->assertSuccessful()->expectsOutputToContain('already the latest');

        Process::assertNothingRan();
    }

    public function test_a_failed_update_shows_why_and_how_to_run_it_by_hand(): void
    {
        $this->installed('3.2.2');
        $this->latest('v3.5.0');
        Process::fake(["'composer' *" => Process::result(errorOutput: 'Your requirements could not be resolved', exitCode: 2)]);

        $this->artisan('update')
            ->assertFailed()
            ->expectsOutputToContain('Your requirements could not be resolved')
            ->expectsOutputToContain('composer global require saucebase/installer:^3.5.0');
    }

    public function test_it_fails_when_packagist_cannot_be_reached(): void
    {
        $this->installed('3.2.2');
        Http::fake(fn () => throw new ConnectionException('offline'));

        $this->artisan('update')->assertFailed()->expectsOutputToContain('Packagist');

        Process::assertNothingRan();
    }

    /** Requiring a release would replace the checkout a contributor works on. */
    public function test_a_development_version_is_left_alone(): void
    {
        $this->installed('dev-main');

        $this->artisan('update')->assertFailed()->expectsOutputToContain('development version');

        Process::assertNothingRan();
    }

    private function installed(string $version): void
    {
        $this->bindCommand(new class($version) extends UpdateCommand
        {
            public function __construct(private string $current)
            {
                parent::__construct();
            }

            protected function currentVersion(): string
            {
                return $this->current;
            }
        });
    }

    private function latest(string $version): void
    {
        Http::fake(['repo.packagist.org/p2/saucebase/installer.json' => Http::response([
            'packages' => ['saucebase/installer' => [['version' => $version]]],
        ])]);
    }
}
