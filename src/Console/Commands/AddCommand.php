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
            ...$this->typed(),
        ], $terminal ? null : function (string $type, string $buffer): void {
            ($type === SymfonyProcess::ERR ? $this->output->getErrorStyle() : $this->output)
                ->write($buffer, false, OutputInterface::OUTPUT_RAW);
        });

        return $process->exitCode() ?? self::FAILURE;
    }

    /** @return string[] Everything typed but `add` itself, options before it included. */
    private function typed(): array
    {
        if (! $this->input instanceof ArgvInput) {
            return $this->argument('modules');
        }

        $tokens = $this->input->getRawTokens();
        array_splice($tokens, (int) array_search($this->input->getFirstArgument(), $tokens, true), 1);

        return $tokens;
    }

    /** Whether the app's command can take over the terminal, to ask its questions there. */
    protected function hasTerminal(): bool
    {
        // Symfony looks at stdout only, and would ask in the terminal behind a redirected stdin.
        return $this->input->isInteractive() && stream_isatty(STDIN) && SymfonyProcess::isTtySupported();
    }

    /**
     * Nothing in an app records its driver. The Docker one points the database and mail at
     * hostnames only its containers resolve, and leaves alone those the app had set itself.
     */
    private function runsOnDocker(string $app): bool
    {
        $env = (string) @file_get_contents($app.'/.env');

        return is_file($app.'/docker-compose.yml')
            && (InstallCommand::readEnvLine($env, 'DB_HOST') === 'mysql'
                || InstallCommand::readEnvLine($env, 'MAIL_HOST') === 'mailpit');
    }
}
