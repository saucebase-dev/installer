<?php

namespace Saucebase\Installer\Environments;

use Saucebase\Installer\Console\Commands\InstallCommand;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

use function Laravel\Prompts\confirm;

/** Herd's flow through Lerd, which also supervises the queue worker and scheduler. */
class LerdEnvironment extends LinkedSiteEnvironment
{
    /** Lerd's worker names, with how the next steps call them. */
    private const WORKERS = ['queue' => 'queue', 'schedule' => 'scheduler'];

    private bool $workers = true;

    /** @var list<string> Workers that didn't start. */
    private array $notStarted = [];

    public function name(): string
    {
        return 'lerd';
    }

    public function label(): string
    {
        return 'Lerd';
    }

    /** `.localhost` while Lerd's DNS is off, otherwise its configured TLD. */
    public function tld(): string
    {
        return $this->dns()['enabled'] ? $this->dns()['tld'] : 'localhost';
    }

    /** Lerd issues certificates only while it manages DNS. */
    public function canSecure(): bool
    {
        return $this->dns()['enabled'];
    }

    /**
     * The `dns:` block of Lerd's config: `enabled` and `tld`. Lerd has no command that
     * prints them, so the file is read, as YAML like Lerd reads it. Missing or unreadable, Lerd's defaults: on, `test`.
     *
     * @return array{enabled: bool, tld: string}
     */
    private function dns(): array
    {
        $home = $_SERVER['HOME'] ?? (getenv('HOME') ?: sys_get_temp_dir());

        try {
            $config = Yaml::parse((string) @file_get_contents($home.'/.config/lerd/config.yaml'));
        } catch (ParseException) {
            $config = null;
        }

        $dns = is_array($config) && is_array($config['dns'] ?? null) ? $config['dns'] : [];
        $tld = is_string($dns['tld'] ?? null) ? trim($dns['tld'], " \t.") : '';

        return [
            'enabled' => ($dns['enabled'] ?? true) !== false,
            'tld' => $tld !== '' ? $tld : 'test',
        ];
    }

    /** Yes unless `--workers=no`; non-interactive runs take the default without asking. */
    protected function beforePrompts(InstallCommand $command): ?int
    {
        $option = $command->optionOrNull('workers');

        $this->workers = match (true) {
            is_string($option) && $option !== '' => filter_var($option, FILTER_VALIDATE_BOOLEAN),
            (bool) $command->optionOrNull('force') => true,
            default => confirm(
                label: 'Let Lerd run the queue and scheduler?',
                default: true,
                hint: 'Jobs and scheduled tasks run in the background while you work.',
            ),
        };

        return null;
    }

    protected function serve(InstallCommand $command): int
    {
        if (($result = parent::serve($command)) !== InstallCommand::SUCCESS || ! $this->workers) {
            return $result;
        }

        foreach (array_keys(self::WORKERS) as $worker) {
            if (! $command->runProcess(['lerd', "{$worker}:start"])) {
                $this->notStarted[] = $worker;
            }
        }

        return InstallCommand::SUCCESS;
    }

    protected function nextSteps(InstallCommand $command): array
    {
        $site = basename((string) $this->readEnvValue($command, 'APP_HOST'), '.localhost');
        $https = "https://{$site}.{$this->dns()['tld']}";
        $dnsOff = $this->canSecure() ? [] : [
            "Lerd's DNS is off, so there is no HTTPS. For `{$https}`: `lerd dns:enable && lerd secure`",
        ];
        $names = array_map(fn (string $w): string => self::WORKERS[$w], $this->notStarted);
        $starts = array_map(fn (string $w): string => "lerd {$w}:start", $this->notStarted);

        return [...parent::nextSteps($command), ...$dnsOff, match (true) {
            ! $this->workers => 'Run the queue and scheduler: `lerd queue:start && lerd schedule:start`',
            $this->notStarted === [] => 'Lerd runs the queue and scheduler. '
                .'After you edit a job: `php artisan queue:restart`',
            default => 'Run the '.implode(' and ', $names).': `'.implode(' && ', $starts).'`',
        }];
    }

    protected function resumeOptions(): array
    {
        return [...parent::resumeOptions(), '--workers' => $this->workers ? 'yes' : 'no'];
    }
}
