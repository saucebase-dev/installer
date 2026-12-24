<?php

namespace Saucebase\Installer\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process as SymfonyProcess;

/**
 * Short for `php artisan saucebase:module-install` in the app it is run in. The
 * install itself, with its options and questions, is core's.
 */
class AddCommand extends Command
{
    protected $signature = 'add
                            {modules?* : Module names (billing). Omit to pick from a list}';

    protected $description = 'Add modules to the Saucebase application in the current directory';

    protected $help = 'Runs <info>php artisan saucebase:module-install</info> in the application, in its container when it runs on Docker. '
        .'Takes the same options, such as <info>--state=showcase</info>: <info>php artisan saucebase:module-install --help</info> lists them.';

    public function __construct()
    {
        parent::__construct();

        // The options are core's to know, so one it adds works here too.
        $this->ignoreValidationErrors();
    }

    public function handle(): int
    {
        $app = (string) getcwd();

        if (! is_file($app.'/artisan') || ! is_dir($app.'/vendor/saucebase/core')) {
            $this->error("{$app} is not a Saucebase app, or its Composer packages are not installed. "
                .'Run this from the root of one.');

            return self::FAILURE;
        }

        $terminal = $this->hasTerminal();

        $process = Process::path($app)->forever()->tty($terminal)->run([
            ...($this->runsOnDocker($app)
                ? ['docker', 'compose', 'exec', ...($terminal ? [] : ['-T']), 'app', 'php']
                : [PHP_BINARY]),
            'artisan',
            'saucebase:module-install',
            ...($terminal ? [] : ['--no-interaction']),
            ...($this->input instanceof ArgvInput ? $this->input->getRawTokens(strip: true) : $this->argument('modules')),
        ], $terminal ? null : fn (string $_type, string $buffer) => $this->output->write($buffer, false, OutputInterface::OUTPUT_RAW));

        return $process->exitCode() ?? self::FAILURE;
    }

    /** Whether the app's command can take over the terminal, to ask its questions there. */
    protected function hasTerminal(): bool
    {
        return $this->input->isInteractive() && SymfonyProcess::isTtySupported();
    }

    /**
     * Nothing in an app records its driver. The Docker one points the database at `mysql`, a
     * hostname only its containers resolve, so on this machine the install would stop halfway.
     */
    private function runsOnDocker(string $app): bool
    {
        return is_file($app.'/docker-compose.yml')
            && InstallCommand::readEnvLine((string) @file_get_contents($app.'/.env'), 'DB_HOST') === 'mysql';
    }
}
