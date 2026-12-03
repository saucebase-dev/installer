<?php

namespace Saucebase\Installer\Tests\Feature;

use Illuminate\Support\Facades\Process;
use Saucebase\Installer\Tests\TestCase;

/** Every driver but Docker makes the link on this machine. */
class NativeStorageLinkTest extends TestCase
{
    public function test_a_failed_link_says_what_is_missing_and_how_to_make_it(): void
    {
        $this->assertSame([], $this->link(exitCode: 0));
        $this->assertSame(
            ['No storage link: uploaded files will not show until you run `php artisan storage:link`'],
            $this->link(exitCode: 1),
        );
    }

    /** @return string[] The warnings printed. */
    private function link(int $exitCode): array
    {
        Process::fake(['*' => Process::result(exitCode: $exitCode)]);

        $command = new class extends TestableInstallCommand
        {
            /** @var string[] */
            public array $warned = [];

            public function link(): void
            {
                $this->components = new class
                {
                    public function task(string $label, callable $task): void
                    {
                        $task();
                    }
                };

                $this->createStorageLink();
            }

            public function warn($string, $verbosity = null): void
            {
                $this->warned[] = $string;
            }
        };
        $command->fakeOptions = ['path' => sys_get_temp_dir()];
        $command->link();

        return $command->warned;
    }
}
