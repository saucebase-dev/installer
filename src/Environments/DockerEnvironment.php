<?php

namespace Saucebase\Installer\Environments;

use Illuminate\Support\Facades\Process;
use Saucebase\Installer\Console\Commands\InstallCommand;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\select;

class DockerEnvironment extends Environment
{
    /**
     * Host ports published by docker-compose.yml: env key => [compose default, label].
     * Keep in sync with stubs/docker/docker-compose.yml.
     */
    private const PORTS = [
        'APP_PORT' => [80, 'HTTP'],
        'APP_HTTPS_PORT' => [443, 'HTTPS'],
        'FORWARD_DB_PORT' => [3306, 'MySQL'],
        'FORWARD_REDIS_PORT' => [6379, 'Redis'],
        'FORWARD_MAILPIT_PORT' => [1025, 'Mailpit SMTP'],
        'FORWARD_MAILPIT_DASHBOARD_PORT' => [8025, 'Mailpit dashboard'],
    ];

    /** Where to start scanning for a replacement port; defaults to the conflicting port + 1. */
    private const ALTERNATIVE_PORT_BASES = [
        'APP_PORT' => 8080,
        'APP_HTTPS_PORT' => 8443,
    ];

    protected bool $ssl = true;

    /** @var array<string, int> Env key => replacement port, when the defaults were taken. */
    protected array $portOverrides = [];

    public function name(): string
    {
        return 'docker';
    }

    public function label(): string
    {
        return 'Docker';
    }

    public function missingPrerequisites(): array
    {
        $missing = [];

        if (! $this->commandExists('docker')) {
            $missing[] = 'docker is not installed or not in PATH.';
        } elseif (! $this->dockerComposeAvailable()) {
            $missing[] = '"docker compose" subcommand is not available. Ensure Docker Desktop or a Compose plugin is installed.';
        }

        if (! $this->commandExists('npm')) {
            $missing[] = 'npm is not installed or not in PATH.';
        }

        return $missing;
    }

    protected function beforePrompts(InstallCommand $command): ?int
    {
        $this->promptForSsl($command);

        if ($this->ssl && ! $this->commandExists('mkcert')) {
            $command->error('mkcert is required for SSL. Install it with: brew install mkcert');
            $command->info('Official mkcert installation instructions: https://github.com/FiloSottile/mkcert');

            return InstallCommand::FAILURE;
        }

        return null;
    }

    protected function boot(InstallCommand $command): int
    {
        $this->publishStubs($command);
        $this->generateSsl($command);

        if (! $command->ensureEnvFile()) {
            return $this->fail('Preparing .env');
        }

        // APP_HOST must land before setDockerEnvDefaults(), which builds APP_URL from it.
        $command->applyAppIdentity(native: false);
        $this->setDockerEnvDefaults($command);

        // Ports are read back from .env, so this must follow setDockerEnvDefaults().
        if (! $this->checkPorts($command)) {
            return $this->fail('Checking host ports');
        }

        // Needs the host and the final port assignments, so it follows the port check.
        $this->configureNginx($command);

        if (! $this->startDocker($command)) {
            return $this->fail('Starting Docker services');
        }

        if (! $this->runComposerInContainer($command)) {
            return $this->fail('Installing PHP dependencies');
        }

        foreach ($command->coreInstallSteps() as $step) {
            if (! $this->execInContainer($command, $step, timeout: 600)) {
                return $this->fail('Installing Saucebase');
            }
        }

        $this->setTaskfilePrefix($command);
        $command->nameProject();

        if (! $this->generateAppKey($command)) {
            return $this->fail('Generating application key');
        }

        if (! $this->ensureDatabaseUser($command)) {
            return $this->fail('Preparing the database user');
        }

        if (! $this->runMigrations($command)) {
            return $this->fail('Running migrations');
        }

        $this->runStack($command);

        if (! $this->installModules($command)) {
            return $this->fail('Installing modules');
        }

        $this->createStorageLink($command);
        $this->clearCaches($command);

        return InstallCommand::SUCCESS;
    }

    protected function promptForSsl(InstallCommand $command): void
    {
        $option = $command->option('ssl');

        $this->ssl = match (true) {
            $option !== null && $option !== '' => filter_var($option, FILTER_VALIDATE_BOOLEAN),
            (bool) $command->option('force') => true,
            default => confirm(
                label: 'Enable HTTPS with SSL?',
                default: true,
                hint: 'Requires mkcert. Install with: brew install mkcert',
            ),
        };
    }

    protected function publishStubs(InstallCommand $command): void
    {
        $command->info('Publishing Docker stubs...');

        // Forced non-interactive so existing files are kept silently, as the
        // install flow has always done — never prompt to overwrite here.
        $command->call('docker:publish', [
            '--path' => $command->path(),
            '--ssl' => $this->ssl ? 'yes' : 'no',
            '--no-interaction' => true,
        ]);
    }

    protected function generateSsl(InstallCommand $command): void
    {
        if (! $this->ssl) {
            return;
        }

        $certFile = $command->path('docker/ssl/app.pem');
        $keyFile = $command->path('docker/ssl/app.key.pem');
        $host = $command->getDomain();

        // Re-installing with a different domain must not keep a cert that omits it.
        if (file_exists($certFile) && file_exists($keyFile) && $this->certCoversHost($certFile, $host)) {
            return;
        }

        $command->info('Generating SSL certificates...');
        @mkdir(dirname($certFile), 0755, true);

        Process::run(['mkcert', '-install']);

        $cert = Process::run([
            'mkcert',
            '-key-file', $keyFile,
            '-cert-file', $certFile,
            ...$this->certificateHosts($host),
        ]);

        if (! $cert->successful()) {
            $command->warn('SSL generation failed. Run mkcert manually if HTTPS is needed.');
        }
    }

    /** @return string[] mkcert SANs: the chosen host and its wildcard, plus localhost. */
    protected function certificateHosts(string $host): array
    {
        $hosts = ['localhost', '*.localhost', '127.0.0.1', '::1'];

        return $host === 'localhost' ? $hosts : [$host, "*.{$host}", ...$hosts];
    }

    /**
     * Whether an existing certificate already lists the host as a SAN.
     *
     * Read via the text dump rather than `-checkhost`: macOS ships LibreSSL, which
     * does not support that flag. Any failure returns false, so we regenerate.
     */
    protected function certCoversHost(string $certFile, string $host): bool
    {
        $result = Process::timeout(15)->run(['openssl', 'x509', '-in', $certFile, '-noout', '-text']);

        if (! $result->successful()) {
            return false;
        }

        // Anchor the end so "DNS:myapp.test" does not satisfy a request for "app.test".
        return preg_match('/DNS:'.preg_quote($host, '/').'(?=[,\s]|$)/', $result->output()) === 1;
    }

    /**
     * Point the published nginx config at the chosen host and the ports actually
     * published. Both stubs ship hardcoded for localhost on 80/443.
     */
    protected function configureNginx(InstallCommand $command): void
    {
        $path = $command->path('docker/nginx.conf');
        $original = @file_get_contents($path);

        if ($original === false) {
            return;
        }

        // Read back from .env rather than $portOverrides: on a resume the ports were
        // persisted by an earlier run and nothing is overridden this time round.
        $ports = $this->resolvePorts($command);

        $modified = $this->applyNginxSettings(
            $original,
            $command->getDomain(),
            $ports['APP_PORT'],
            $ports['APP_HTTPS_PORT'],
        );

        if ($modified !== $original) {
            file_put_contents($path, $modified);
            $command->info('nginx configured for '.$command->getDomain().'.');
        }
    }

    protected function applyNginxSettings(string $conf, string $host, int $httpPort, int $httpsPort): string
    {
        // Only touch blocks that name localhost — the stub's, and the ones this method
        // wrote before (it always keeps localhost as a secondary name). A vhost the user
        // added themselves has no localhost and is left completely alone. Matching any
        // existing name, not just the stub's, is what lets a re-install with a different
        // domain replace the old one. The custom name goes first: the HTTP block
        // redirects using $server_name, which resolves to the primary name.
        $names = $host === 'localhost' ? 'localhost' : $host.' localhost';
        $conf = preg_replace(
            '/^(\s*)server_name\s+([^;]*\blocalhost\b[^;]*);/m',
            '$1server_name '.$names.';',
            $conf,
        );

        // $server_name carries no port, so a redirect would land on 443 even when
        // HTTPS was remapped. Matches an existing port so re-runs re-target cleanly.
        $conf = preg_replace_callback(
            '#https://\$server_name(:\d+)?\$request_uri#',
            fn () => 'https://$server_name'.($httpsPort !== 443 ? ':'.$httpsPort : '').'$request_uri',
            $conf,
        );

        // Laravel builds URLs from what PHP is told the port is; without this a stack
        // moved off 443 by the port check would still advertise 443. Pick the port from
        // which stub this is, not from the value already there — on a re-run that value
        // is the remapped one, and matching on it would flip the block to HTTP.
        // `listen 443 ssl` is stable: only the published host port ever moves.
        $serverPort = str_contains($conf, 'listen 443 ssl') ? $httpsPort : $httpPort;

        return preg_replace(
            '/^(\s*fastcgi_param\s+SERVER_PORT\s+)\d+(;)/m',
            '${1}'.$serverPort.'$2',
            $conf,
        );
    }

    /**
     * Verify every host port docker-compose.yml publishes is free before starting,
     * so a clash surfaces as a choice rather than as a raw daemon bind error.
     */
    protected function checkPorts(InstallCommand $command): bool
    {
        $wanted = $this->resolvePorts($command);
        $inUse = array_filter($wanted, fn (int $port) => $this->portInUse($port));

        if (empty($inUse)) {
            return true;
        }

        $owners = $this->dockerPortOwners();
        $ours = $this->ownContainers($command);

        // A resumed install finds its own containers already holding these ports.
        // Remapping them would move the whole app on every retry.
        $conflicts = array_filter(
            $inUse,
            fn (int $port) => ! in_array($owners[$port]['container'] ?? '', $ours, true),
        );

        if (empty($conflicts)) {
            return true;
        }

        $command->warn('Some host ports this app needs are already in use:');
        foreach ($conflicts as $key => $port) {
            $command->line(sprintf('  %d (%s) — %s', $port, self::PORTS[$key][1], $this->describeOwner($owners[$port] ?? null)));
        }

        $targets = $this->stoppableTargets($conflicts, $owners);

        $options = [];
        if ($targets !== []) {
            $options['stop'] = 'Stop '.$this->describeTargets($targets).' and continue';
        }
        $options['ports'] = 'Use alternative free ports for this app';
        $options['abort'] = 'Abort the install';

        // Alternative ports is the safe default: it is the only choice that resolves
        // the clash without touching containers someone else may still be using.
        $choice = $command->option('force') ? 'ports' : select(
            label: 'How would you like to continue?',
            options: $options,
            default: 'ports',
        );

        return match ($choice) {
            'stop' => $this->stopConflicting($command, $targets, $conflicts),
            'ports' => $this->useAlternativePorts($command, $wanted, $conflicts),
            default => $this->abortForPorts($command),
        };
    }

    /** @return array<string, int> Env key => the port that will be published. */
    protected function resolvePorts(InstallCommand $command): array
    {
        $ports = [];

        foreach (self::PORTS as $key => [$default]) {
            $value = $this->readEnvValue($command, $key);
            $ports[$key] = is_numeric($value) ? (int) $value : $default;
        }

        return $ports;
    }

    protected function portInUse(int $port): bool
    {
        // ponytail: connect-probe — misses a listener bound only to a non-loopback
        // interface. A bind-probe matches Docker more closely but needs root for
        // 80/443, so it would false-positive far more often. Swap if this ever bites.
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.3);

        if ($socket === false) {
            return false;
        }

        fclose($socket);

        return true;
    }

    /** @return string[] Names of the containers belonging to this app's own Compose project. */
    protected function ownContainers(InstallCommand $command): array
    {
        $result = Process::path($command->targetPath())
            ->timeout(15)
            ->run(['docker', 'compose', 'ps', '--format', '{{.Name}}']);

        if (! $result->successful()) {
            return [];
        }

        return array_values(array_filter(array_map('trim', preg_split('/\R/', $result->output()) ?: [])));
    }

    /** @return array<int, array{container: string, project: string|null}> Host port => owner. */
    protected function dockerPortOwners(): array
    {
        $result = Process::timeout(15)->run([
            'docker', 'ps', '--format', '{{.Ports}}|{{.Names}}|{{.Label "com.docker.compose.project"}}',
        ]);

        return $result->successful() ? $this->parseDockerPortOwners($result->output()) : [];
    }

    /** @return array<int, array{container: string, project: string|null}> */
    protected function parseDockerPortOwners(string $psOutput): array
    {
        $owners = [];

        foreach (preg_split('/\R/', trim($psOutput)) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            [$ports, $container, $project] = array_pad(explode('|', $line, 3), 3, '');

            // Only published bindings carry a "host:port->" prefix. A bare "9000/tcp"
            // is merely exposed to the container network and binds nothing on the host.
            preg_match_all('/:(\d+)->/', $ports, $matches);

            foreach ($matches[1] as $port) {
                $owners[(int) $port] ??= [
                    'container' => $container,
                    'project' => $project !== '' ? $project : null,
                ];
            }
        }

        return $owners;
    }

    /** @param  array{container: string, project: string|null}|null  $owner */
    protected function describeOwner(?array $owner): string
    {
        if ($owner === null) {
            return 'held by another process on this machine (not Docker, so the installer cannot stop it)';
        }

        return $owner['project'] !== null
            ? sprintf('held by Docker project "%s" (container %s)', $owner['project'], $owner['container'])
            : sprintf('held by Docker container "%s"', $owner['container']);
    }

    /**
     * Docker stacks whose shutdown would clear *every* conflict. Stopping a subset
     * would leave the install blocked anyway, so it is not offered.
     *
     * @param  array<string, int>  $conflicts
     * @param  array<int, array{container: string, project: string|null}>  $owners
     * @return array<int, array{container: string, project: string|null}>
     */
    protected function stoppableTargets(array $conflicts, array $owners): array
    {
        $targets = [];

        foreach ($conflicts as $port) {
            if (! isset($owners[$port])) {
                return [];
            }

            $targets[$owners[$port]['project'] ?? $owners[$port]['container']] = $owners[$port];
        }

        return array_values($targets);
    }

    /** @param  array<int, array{container: string, project: string|null}>  $targets */
    protected function describeTargets(array $targets): string
    {
        return implode(', ', array_map(
            fn (array $target) => $target['project'] !== null
                ? sprintf('Docker project "%s"', $target['project'])
                : sprintf('Docker container "%s"', $target['container']),
            $targets,
        ));
    }

    /**
     * @param  array<int, array{container: string, project: string|null}>  $targets
     * @param  array<string, int>  $conflicts
     */
    protected function stopConflicting(InstallCommand $command, array $targets, array $conflicts): bool
    {
        // Stopping someone else's containers is destructive — never without an explicit yes.
        $confirmed = confirm(
            label: 'Stop '.$this->describeTargets($targets).'?',
            default: false,
            hint: 'This shuts down containers that another app may still be using.',
        );

        if (! $confirmed) {
            $command->warn('Nothing was stopped.');

            return $this->abortForPorts($command);
        }

        foreach ($targets as $target) {
            $command->info('Stopping '.($target['project'] ?? $target['container']).'...');

            $result = Process::timeout(120)->run($target['project'] !== null
                ? ['docker', 'compose', '-p', $target['project'], 'stop']
                : ['docker', 'stop', $target['container']]);

            if (! $result->successful()) {
                $command->error('Failed to stop '.($target['project'] ?? $target['container']).': '.$result->errorOutput());
            }
        }

        $remaining = array_filter($conflicts, fn (int $port) => $this->portInUse($port));

        if ($remaining !== []) {
            $command->error('Still in use after stopping: '.implode(', ', $remaining));

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, int>  $wanted
     * @param  array<string, int>  $conflicts
     */
    protected function useAlternativePorts(InstallCommand $command, array $wanted, array $conflicts): bool
    {
        // Seed with the ports we are already keeping so two services cannot collide.
        $taken = array_values(array_diff_key($wanted, $conflicts));

        foreach ($conflicts as $key => $port) {
            $free = $this->freePort(self::ALTERNATIVE_PORT_BASES[$key] ?? $port + 1, $taken);

            if ($free === 0) {
                $command->error(sprintf('Could not find a free port to replace %d (%s).', $port, self::PORTS[$key][1]));

                return false;
            }

            $taken[] = $free;
            $this->portOverrides[$key] = $free;
            $command->line(sprintf('  %s: %d → %d', self::PORTS[$key][1], $port, $free));
        }

        // Re-run the single .env writer, now carrying the overrides.
        $this->setDockerEnvDefaults($command);

        return true;
    }

    /** @param  int[]  $taken */
    protected function freePort(int $base, array $taken = []): int
    {
        for ($port = $base; $port < $base + 100; $port++) {
            if (! in_array($port, $taken, true) && ! $this->portInUse($port)) {
                return $port;
            }
        }

        return 0;
    }

    protected function abortForPorts(InstallCommand $command): bool
    {
        $command->error('Aborted: the ports Docker needs are in use.');
        $command->line('Free them (or stop the other app), then re-run the install.');

        return false;
    }

    protected function startDocker(InstallCommand $command): bool
    {
        return $this->startServices($command) && $this->ensureWebPortPublished($command);
    }

    /**
     * Not the queue, scheduler and SSR: until the app is migrated and built they crash and restart.
     * startWorkers() starts them once it is.
     */
    protected function startServices(InstallCommand $command): bool
    {
        $command->info('Starting Docker services (this may take a few minutes while pulling images and starting containers)...');

        // No `docker compose restart` first: it stop/starts the existing containers, and
        // a container that comes back up can lose its host port bindings. `up` then sees
        // an unchanged config hash, considers it up to date, and never repairs it.
        // `up -d` alone already creates what is missing and recreates what changed.
        if (! $this->runQuietly($command, ['docker', 'compose', 'up', '-d', '--wait', '--build', 'app', 'nginx', 'mysql', 'redis', 'mailpit'], 30 * 60)) {
            $command->error('Docker failed to start.');

            return false;
        }

        return true;
    }

    /** The SSR container serves the bundle this builds, so the workers start after it. */
    protected function buildFrontend(InstallCommand $command): bool
    {
        $built = parent::buildFrontend($command);
        $this->startWorkers($command, $built);

        return $built;
    }

    /** Without a build, SSR has no bundle to serve: nextSteps() says to start it after one. */
    protected function startWorkers(InstallCommand $command, bool $built): void
    {
        // `install` also runs on existing apps, whose older compose file (docker:publish keeps it) has no scheduler.
        // ponytail: reads docker-compose.yml only, not override files; use `docker compose config --services` if apps start adding services there.
        try {
            $compose = Yaml::parse((string) @file_get_contents($command->targetPath().'/docker-compose.yml'));
        } catch (ParseException) {
            $compose = null;
        }
        $scheduler = is_array($compose) && is_array($compose['services'] ?? null) && array_key_exists('scheduler', $compose['services']);

        if (! $scheduler) {
            $command->warn('Your docker-compose.yml has no scheduler service. Get it with `saucebase docker:publish --force` (overwrites the Docker files), or run `docker compose exec app php artisan schedule:work`.');
        }

        $services = ['queue', ...($scheduler ? ['scheduler'] : []), ...($built ? ['ssr'] : [])];
        $command->info('Starting '.implode(', ', $services).'...');

        // Not fatal: the app serves pages without them.
        if (! $this->runQuietly($command, ['docker', 'compose', 'up', '-d', ...$services], 300)) {
            $command->warn('They did not start. Start them with `docker compose up -d '.implode(' ', $services).'`.');
        }
    }

    /**
     * Confirm the web container is actually reachable on its published port.
     *
     * Every other install step runs through `docker compose exec`, which works fine
     * against a container whose port bindings were dropped — so without this the whole
     * install reports success while the site refuses connections.
     */
    protected function ensureWebPortPublished(InstallCommand $command): bool
    {
        $ports = $this->resolvePorts($command);
        $port = $this->ssl ? $ports['APP_HTTPS_PORT'] : $ports['APP_PORT'];

        if ($this->waitForPort($port)) {
            return true;
        }

        $command->warn("Nothing is listening on port {$port}; recreating the web container...");
        $this->recreateWebContainer($command);

        if ($this->waitForPort($port)) {
            return true;
        }

        $command->error("The web container is not publishing port {$port}.");
        $command->line('  Reset the stack with: <fg=yellow>docker compose down && docker compose up -d</>');

        return false;
    }

    protected function waitForPort(int $port, int $attempts = 10): bool
    {
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            if ($this->portInUse($port)) {
                return true;
            }

            if ($attempt < $attempts - 1) {
                usleep(500_000);
            }
        }

        return false;
    }

    protected function recreateWebContainer(InstallCommand $command): void
    {
        // --force-recreate is the only thing that fixes an already-running container
        // with dropped bindings; a plain `up` leaves it alone.
        Process::path($command->targetPath())
            ->timeout(120)
            ->run(['docker', 'compose', 'up', '-d', '--force-recreate', 'nginx']);
    }

    protected function runComposerInContainer(InstallCommand $command): bool
    {
        $command->info('Installing PHP dependencies...');

        if (! $this->runQuietly($command, ['docker', 'compose', 'exec', '-T', 'app', 'composer', 'install'], 300)) {
            $command->error('composer install failed inside container.');

            return false;
        }

        return true;
    }

    /** Prints the output only when the command fails, or as it runs with -v. */
    protected function runQuietly(InstallCommand $command, array $args, int $timeout): bool
    {
        $verbose = (bool) $command->getOutput()?->isVerbose();
        $result = Process::path($command->targetPath())
            ->timeout($timeout)
            ->run($args, $verbose ? fn ($_type, $buffer) => $command->line(trim($buffer)) : null);

        if (! $verbose && ! $result->successful()) {
            $command->line(trim($result->output().$result->errorOutput()));
        }

        return $result->successful();
    }

    /** `$quiet` holds the output back unless the command fails, so a task line stays clean. */
    protected function execInContainer(InstallCommand $command, array $args, int $timeout = 120, bool $quiet = false): bool
    {
        $result = Process::path($command->targetPath())
            ->timeout($timeout)
            ->run(
                array_merge(['docker', 'compose', 'exec', '-T', 'app'], $args),
                $quiet ? null : fn ($_type, $buffer) => $command->line(trim($buffer)),
            );

        if ($quiet && ! $result->successful()) {
            $command->line(trim($result->output().$result->errorOutput()));
        }

        return $command->remember($result);
    }

    protected function generateAppKey(InstallCommand $command): bool
    {
        $command->info('Generating application key...');

        if ($command->envHasAppKey()) {
            return true;
        }

        return $this->execInContainer($command, ['php', 'artisan', 'key:generate', '--force']);
    }

    /**
     * Create the database and user this app expects, if MySQL never did.
     *
     * MYSQL_USER / MYSQL_DATABASE are only honoured when MySQL initialises an *empty*
     * data directory. A volume left over from an earlier install keeps whatever user it
     * was first created with, so an app whose slug has since changed authenticates as a
     * user that does not exist. Root still works (compose seeds MYSQL_ROOT_PASSWORD
     * from DB_PASSWORD), so fix it up rather than making the user destroy the volume.
     */
    protected function ensureDatabaseUser(InstallCommand $command): bool
    {
        $database = (string) $command->envValue('DB_DATABASE');
        $user = (string) $command->envValue('DB_USERNAME');
        $password = (string) $command->envValue('DB_PASSWORD');

        $sql = $this->databaseRepairSql($database, $user, $password);

        if ($sql === null) {
            return true;
        }

        $result = Process::path($command->targetPath())
            ->timeout(60)
            ->run(['docker', 'compose', 'exec', '-T', 'mysql', 'mysql', '-uroot', '-p'.$password, '-e', $sql]);

        if ($result->successful()) {
            return true;
        }

        // Root did not work either, so the volume predates this password too.
        $command->error("Could not prepare database user \"{$user}\".");
        $command->line('  The MySQL volume was created with different credentials.');
        $command->line('  Reset it (this destroys local database data):');
        $command->line('    <fg=yellow>docker compose down -v && docker compose up -d</>');

        return false;
    }

    /**
     * The idempotent SQL that creates this app's database and user, or null when the
     * names are not plain identifiers — those are the user's own arrangement, and
     * interpolating them would be an injection.
     */
    protected function databaseRepairSql(string $database, string $user, string $password): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $database) !== 1 || preg_match('/^[A-Za-z0-9_-]+$/', $user) !== 1) {
            return null;
        }

        $quoted = str_replace("'", "''", $password);

        return "CREATE DATABASE IF NOT EXISTS `{$database}`; "
            ."CREATE USER IF NOT EXISTS '{$user}'@'%' IDENTIFIED BY '{$quoted}'; "
            ."ALTER USER '{$user}'@'%' IDENTIFIED BY '{$quoted}'; "
            ."GRANT ALL PRIVILEGES ON `{$database}`.* TO '{$user}'@'%'; "
            .'FLUSH PRIVILEGES;';
    }

    protected function runMigrations(InstallCommand $command): bool
    {
        $fresh = $command->option('fresh');
        $command->info($fresh ? 'Running fresh migrations...' : 'Running migrations...');

        return $this->execInContainer(
            $command,
            ['php', 'artisan', $fresh ? 'migrate:fresh' : 'migrate', '--seed', '--force'],
            timeout: 300,
        );
    }

    protected function runStack(InstallCommand $command): void
    {
        // File operations on the host — the app directory is volume-mounted,
        // and the stack command does not exist inside the container.
        $command->runStack();
    }

    protected function installModules(InstallCommand $command): bool
    {
        $modules = $this->resolveModules($command);
        $run = fn (array $args, int $timeout): bool => $this->execInContainer($command, $args, $timeout, quiet: true);

        $installed = ($modules === [] && ! $command->optionOrNull('template')) || $command->doInstallModules($modules, $run);

        return $installed && (! $command->optionOrNull('make-template') || $command->makeTemplate($run));
    }

    protected function nextSteps(InstallCommand $command): array
    {
        $appUrl = $this->readEnvValue($command, 'APP_URL') ?? ($this->ssl ? 'https://localhost' : 'http://localhost');
        $mailpit = $this->readEnvValue($command, 'FORWARD_MAILPIT_DASHBOARD_PORT') ?? '8025';

        return [
            ...($this->frontendBuilt ? [] : ['Compile frontend assets: `npm install && npm run dev`', 'After `npm run build`, start SSR: `docker compose up -d ssr`']),
            'Open your app: `'.$appUrl.'`',
            'Email testing (Mailpit): `http://localhost:'.$mailpit.'`',
            'Run artisan in the container: `docker compose exec app php artisan …`',
        ];
    }

    protected function createStorageLink(InstallCommand $command): void
    {
        $command->info('Creating storage link...');
        // Relative: made in the container, but the host serves the app too (E2E, `artisan serve`),
        // and an absolute link points at /var/www, which only the container has.
        if (! $this->execInContainer($command, ['php', 'artisan', 'storage:link', '--relative'])) {
            $command->warnNoStorageLink($this->printedArtisan().' storage:link --relative');
        }
    }

    protected function printedArtisan(): string
    {
        return 'docker compose exec app php artisan';
    }

    protected function printedComposer(): string
    {
        return 'docker compose exec app composer';
    }

    /** Inside the app container: on the host, `.env` points at hostnames only Docker resolves. */
    protected function artisan(InstallCommand $command, array $args): bool
    {
        return $this->execInContainer($command, ['php', 'artisan', ...$args], quiet: true);
    }

    protected function artisanOutput(InstallCommand $command, array $args): ?string
    {
        $result = Process::path($command->targetPath())->timeout(120)->run(['docker', 'compose', 'exec', '-T', 'app', 'php', 'artisan', ...$args]);

        return $result->successful() ? $result->output() : null;
    }

    protected function clearCaches(InstallCommand $command): void
    {
        $command->info('Clearing caches...');
        $this->execInContainer($command, ['php', 'artisan', 'optimize:clear']);
    }

    protected function setDockerEnvDefaults(InstallCommand $command): void
    {
        $path = $command->path('.env');
        $original = file_get_contents($path);

        if ($original === false) {
            return;
        }

        $modified = $this->applyDockerEnvDefaults($original, $this->ssl, $this->portOverrides);

        if ($modified !== $original) {
            file_put_contents($path, $modified);
            $command->info('Docker settings written to .env.');
        }
    }

    /** Core's Taskfile stub ships an empty APP prefix; under Docker, tasks run in the app container. */
    protected function setTaskfilePrefix(InstallCommand $command): void
    {
        $path = $command->path('Taskfile.yml');

        if (! is_file($path)) {
            return;
        }

        $original = (string) file_get_contents($path);
        $modified = $this->applyDockerTaskPrefix($original);

        if ($modified !== $original) {
            file_put_contents($path, $modified);
        }
    }

    protected function applyDockerTaskPrefix(string $taskfile): string
    {
        return preg_replace("/^(\s*APP:\s*)''/m", "$1'docker compose exec app'", $taskfile, 1) ?? $taskfile;
    }

    /** @param  array<string, int>  $ports  Env key => port, forced over any existing value. */
    protected function applyDockerEnvDefaults(string $env, bool $ssl = true, array $ports = []): string
    {
        // Both bind $env by reference so a read always sees the writes before it;
        // an arrow function would capture it by value and go stale after the first set.
        $read = function (string $key) use (&$env): ?string {
            return InstallCommand::readEnvLine($env, $key);
        };
        $set = function (string $key, string $value) use (&$env): void {
            $env = InstallCommand::setEnvLine($env, $key, $value);
        };

        $slug = $read('APP_SLUG') ?: 'saucebase';

        // The identity pass (InstallCommand::applyAppIdentity) always runs first, so
        // APP_HOST carries the domain that was chosen for this app.
        $host = $read('APP_HOST') ?: 'localhost';

        // Docker always needs mysql rather than sqlite, and routes mail through the
        // Mailpit container over SMTP.
        foreach (['DB_CONNECTION' => 'mysql', 'MAIL_MAILER' => 'smtp'] as $key => $required) {
            if ($read($key) !== $required) {
                $set($key, $required);
            }
        }

        // Point mail at the Mailpit container. Compose interpolates ${MAIL_HOST} from
        // this file, so a stale "localhost" here is what the app container actually
        // receives — and inside that container localhost is the app itself, not Mailpit.
        // A real SMTP host the user configured is left alone.
        if (in_array((string) $read('MAIL_HOST'), ['', 'localhost', '127.0.0.1', '::1'], true)) {
            $set('MAIL_HOST', 'mailpit');
            // The container-internal port, not the published one (FORWARD_MAILPIT_PORT).
            $set('MAIL_PORT', '1025');
        }

        // APP_URL follows the chosen host and SSL mode, carrying the published port
        // whenever it is not the scheme's default. With no override this run, fall back
        // to a port an earlier run persisted — otherwise a resume drops :8443.
        $portKey = $ssl ? 'APP_HTTPS_PORT' : 'APP_PORT';
        $appPort = $ports[$portKey] ?? (is_numeric($read($portKey)) ? (int) $read($portKey) : null);
        $suffix = ($appPort !== null && $appPort !== ($ssl ? 443 : 80)) ? ':'.$appPort : '';

        // Correct a URL for localhost or for the chosen host (scheme and port may have
        // changed); leave a genuinely custom one alone.
        $url = $read('APP_URL');

        if ($url === null || preg_match('#^https?://(localhost|'.preg_quote($host, '#').')(:\d+)?/?$#', $url)) {
            $set('APP_URL', ($ssl ? 'https' : 'http').'://'.$host.$suffix);
        }

        // Set missing or blank values; respect anything the user has already configured.
        $defaults = [
            'DB_HOST' => 'mysql',
            'DB_PORT' => '3306',
            'DB_DATABASE' => $slug,
            'DB_USERNAME' => $slug,
            'DB_PASSWORD' => 'secret',
        ];

        foreach ($defaults as $key => $value) {
            if (($read($key) ?? '') === '') {
                $set($key, $value);
            }
        }

        // Port overrides are forced, not defaulted: the value already there is the one
        // that clashed.
        foreach ($ports as $key => $port) {
            $set($key, (string) $port);
        }

        return $env;
    }

    protected function resumeOptions(): array
    {
        return array_merge(parent::resumeOptions(), ['--ssl' => $this->ssl ? 'yes' : 'no']);
    }

    protected function dockerComposeAvailable(): bool
    {
        return trim(Process::run(['docker', 'compose', 'version'])->output()) !== '';
    }
}
