<?php

namespace Saucebase\Installer\Environments;

use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Saucebase\Installer\Console\Commands\InstallCommand;

/**
 * The native install, served at `<site>.<tld>` by a local site server (Herd, Lerd)
 * instead of `composer dev`. The driver's name is the tool's command: both take
 * `link <site>` and `secure <site>`.
 */
abstract class LinkedSiteEnvironment extends NativeEnvironment
{
    public function missingPrerequisites(): array
    {
        $missing = parent::missingPrerequisites();

        if (! $this->commandExists($this->name())) {
            $missing[] = "{$this->name()} is not installed or not in PATH.";
        }

        return $missing;
    }

    protected function boot(InstallCommand $command): int
    {
        if (($result = parent::boot($command)) !== InstallCommand::SUCCESS) {
            return $result;
        }

        $site = $this->site($command);
        $env = (string) file_get_contents($command->path('.env'));
        $env = InstallCommand::setEnvLine($env, 'APP_HOST', "{$site}.{$this->tld()}");
        $env = InstallCommand::setEnvLine($env, 'APP_URL', $this->siteUrl($site, $this->secure($command)));
        file_put_contents($command->path('.env'), $env);

        return InstallCommand::SUCCESS;
    }

    protected function serve(InstallCommand $command): int
    {
        $site = $this->site($command);

        if (! $command->runProcess([$this->name(), 'link', $site])) {
            return $this->failWithReason($command, "Linking the site to {$this->tool()}");
        }

        $secure = [$this->name(), 'secure', $site];

        if ($this->secure($command) && ! $command->runProcess($secure)) {
            // Lerd's nginx runs in a container, which can see the config `link` just wrote a moment late.
            Sleep::for(1)->second();

            if (! $command->runProcess($secure)) {
                return $this->failWithReason($command, "Securing the site with {$this->tool()}");
            }
        }

        return InstallCommand::SUCCESS;
    }

    protected function nextSteps(InstallCommand $command): array
    {
        return [
            ...($this->frontendBuilt ? [] : ['Install frontend dependencies: `npm install`']),
            $this->frontendBuilt ? 'For live reload while you edit: `npm run dev`' : 'Start Vite: `npm run dev`',
            $this->tool().' already serves your app: `'.($this->readEnvValue($command, 'APP_URL') ?? '').'`',
        ];
    }

    /** The suffix the tool serves sites under. */
    public function tld(): string
    {
        return 'test';
    }

    /** Whether the tool can issue certificates for its sites. */
    public function canSecure(): bool
    {
        return true;
    }

    /** Where the tool serves `$site`: over HTTPS when asked and it can. */
    public function siteUrl(string $site, bool $ssl = true): string
    {
        return ($ssl && $this->canSecure() ? 'https' : 'http')."://{$site}.{$this->tld()}";
    }

    /** `Herd`, `Lerd`: the tool's name in messages. */
    private function tool(): string
    {
        return ucfirst($this->name());
    }

    /** HTTPS unless `--ssl=no`: the tool trusts its own certificates, so there is nothing to install. */
    private function secure(InstallCommand $command): bool
    {
        return $this->canSecure() && $command->optionOrNull('ssl') !== 'no';
    }

    /** `shop` from a `shop.<tld>` `--domain`, otherwise the directory name. */
    private function site(InstallCommand $command): string
    {
        $domain = $command->getDomain();
        $suffix = '.'.$this->tld();

        return str_ends_with($domain, $suffix)
            ? substr($domain, 0, -strlen($suffix))
            : Str::slug(basename($command->targetPath()));
    }
}
