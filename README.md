# Saucebase Installer

![Tests](https://github.com/saucebase-dev/installer/actions/workflows/php.yml/badge.svg)
![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4?logo=php&logoColor=white)
[![Saucebase](https://img.shields.io/packagist/v/saucebase/saucebase?color=5455c4&label=saucebase%2Fsaucebase)](https://packagist.org/packages/saucebase/saucebase)

> [!TIP]
> **Full documentation:** [docs.saucebase.dev/getting-started/installation](https://docs.saucebase.dev/getting-started/installation/)

The official CLI for creating [Saucebase](https://github.com/saucebase-dev/saucebase) applications — a globally-installed Composer package, like `laravel/installer`.

```bash
composer global require saucebase/installer
saucebase new my-app
```

`saucebase new` creates a new project and runs the full install flow (environment, database, frontend, modules) in one pass. No PHP yet? Use the one-command bootstrap at [install.saucebase.dev](https://install.saucebase.dev) (`curl -fsSL https://install.saucebase.dev | bash`, or `irm https://install.saucebase.dev/install.ps1 | iex` in Windows PowerShell).

## Requirements

- PHP ^8.4 and Composer (the only universal prerequisites — same as Laravel itself)
- Node.js 22.12+ and npm 10.5.1+ to build the frontend. Without npm, the native, Herd and Lerd drivers print `npm install` as a next step
- **Docker driver:** [Docker Desktop](https://www.docker.com/products/docker-desktop/) or Docker Engine with the Compose plugin, and npm; [mkcert](https://github.com/FiloSottile/mkcert) only if you enable SSL
- **Native driver:** a local PHP capable of running the app; the CLI points you to [php.new](https://php.new) if anything is missing
- **Herd driver:** [Laravel Herd](https://herd.laravel.com); offered in the prompt only when the `herd` command is found
- **Lerd driver:** [Lerd](https://github.com/lerd-env/lerd); offered in the prompt only when the `lerd` command is found

The CLI **checks and instructs** for prerequisites — it never installs them for you.

## Installation

```bash
composer global require saucebase/installer
```

Make sure Composer's global bin directory is on your `PATH` (`composer global config bin-dir --absolute`).

To upgrade, run `saucebase update`. It moves to the latest release, including a new major version. `saucebase new` also offers to update the installer when a newer release exists (without asking under `--no-interaction`), then carries on with it.

## Commands

### `saucebase new <name>`

Creates a new Saucebase application and installs it end to end.

```bash
saucebase new my-app
```

Runs a self-update check, then collects every choice upfront (name → driver → HTTPS if Docker → hostname → Lerd workers → stack → modules → demo content) so the install runs unattended. It creates a plain Laravel app via `laravel/installer`, then runs the full install flow against it, which installs `saucebase/core`. Your driver choice is remembered in `~/.config/saucebase/config.json` as the default for next time.

**Options**

| Option | Description |
|--------|-------------|
| `--driver=docker\|native\|herd\|lerd` | Environment driver (skips the prompt) |
| `--stack=vue\|react` | Frontend stack (skips the prompt) |
| `--ssl=yes\|no` | Docker: enable HTTPS via mkcert (skips the prompt). Herd and Lerd: `no` turns off HTTPS, which is on by default |
| `--workers=yes\|no` | Lerd only: let Lerd run the queue worker and scheduler (skips the prompt; default yes, also when non-interactive) |
| `--modules=auth,billing` | Install specific modules by name, or `none` to skip modules |
| `--all-modules` | Install every non-abandoned Packagist package of type `saucebase-module` |
| `--demo` | Load demo content and demo users |
| `--template=saucebase/chat` | Install a template with the modules it needs |
| `--state=<state>` | With `--template`: the template state to seed (`--demo` seeds its `default`) |
| `--app-name="Acme Shop"` | What the app is called (defaults to the directory name) |
| `--domain=myapp.test` | Hostname the app is served on (skips the prompt) |
| `--using=vendor/skeleton` | Start from a starter kit instead of a plain Laravel app |
| `--fresh` | Run `migrate:fresh` instead of `migrate` (destructive) |
| `--force` | Overwrite an existing directory and skip confirmations |
| `--dev` | Contributor mode (uses the skeleton's dev branch, skips modules) |

**Examples**

```bash
# Fully interactive
saucebase new my-app

# Vue + Docker with SSL, every published module
saucebase new my-app --driver=docker --ssl=yes --stack=vue --all-modules

# React + native PHP, no modules
saucebase new my-app --driver=native --stack=react --modules=none
```

---

### `saucebase install`

Runs the install flow against an **existing** app: a Saucebase app, or a plain Laravel app it adds `saucebase/core` to. This is what `new` calls under the hood; run it standalone to (re)provision an app you already have.

```bash
cd my-app
saucebase install
```

Takes an optional `stack` argument (`vue`/`react`) and the same options as `new` except `--stack` and `--using`, plus `--path` to target a directory other than the current one.

**Docker driver** — copies the Docker stubs (`docker-compose.yml`, `Dockerfile`, `nginx.conf`, …), generates SSL certs if enabled, patches `.env` with MySQL/Mailpit/`APP_URL` defaults, brings up `docker compose`, then, inside the `app` container, installs `saucebase/core`, generates `APP_KEY`, migrates, installs modules, and links storage.

**Native driver** — copies `.env.example` → `.env`, generates `APP_KEY`, installs `saucebase/core` (`php artisan saucebase:install <stack>`), migrates and seeds, installs modules with `php artisan saucebase:module-install`, and links storage.

**Herd driver** — the native install, then `herd link` and (unless `--ssl=no`) `herd secure`, so the app is served at `https://<name>.test`. The name comes from a `.test` `--domain`, otherwise the directory. With `npm run dev` running, Vite renders pages on the server. With built assets only, Herd doesn't start the renderer, so pages render in the browser until you run `php artisan inertia:start-ssr`.

**Lerd driver** — the same as Herd, with `lerd link` and `lerd secure`. It doesn't run `lerd env`, so the app keeps the SQLite database the native install set up. To move it to Lerd's MySQL or Postgres, run `lerd env` in the app. Unless `--workers=no`, it then runs `lerd queue:start` and `lerd schedule:start`, so jobs and scheduled tasks run in the background. The queue worker keeps the code it started with: after you edit a job, run `php artisan queue:restart`. A worker that doesn't start is listed as a next step; the install still completes. The domain follows Lerd's own config (`~/.config/lerd/config.yaml`): its `dns.tld`, or `http://<name>.localhost` without HTTPS when Lerd's DNS is off (`lerd dns:disable`).

Every driver ends by building the frontend (`npm install && npm run build`) when npm is available, then checks the app boots before reporting the install complete.

---

### `saucebase add <module>`

Adds modules to the Saucebase app in the current directory. Without a name, pick from a list.

```bash
cd my-app
saucebase add cookie-consent
saucebase add auth billing --state=showcase
```

Short for `php artisan saucebase:module-install` and takes the same options. In an app on the Docker driver it runs in the `app` container, which has to be running.

---

### `saucebase disable-updates <module>`

Keeps modules of the app in the current directory at their current version when Composer updates. `saucebase enable-updates <module>` undoes it.

```bash
saucebase disable-updates blog
saucebase enable-updates blog
```

Short for `php artisan saucebase:module-disable-updates` and `saucebase:module-enable-updates`. See [Turning a module's updates off](https://docs.saucebase.dev/core/modules/#turning-a-modules-updates-off).

---

### `saucebase stack <vue|react>`

Selects the frontend framework of a **contributor checkout**, one with `saucebase/core` in `vendor/`. An installed app has its framework chosen by `saucebase new` or `saucebase install` and does not use this command.

```bash
saucebase stack vue --dev
saucebase stack react --dev
```

Copies the framework's config (`package.json`, `vite.config.js`, `tsconfig.json`, …), lockfile, blade layout and CSS from `vendor/saucebase/core/stubs/stack` into place, and records the choice in `saucebase.json`. The UI source is not copied: the app reads it from `saucebase/core`.

**Options**

| Option | Description |
|--------|-------------|
| `--path=<dir>` | Target app directory (defaults to the current directory) |
| `--dev` | Contributor mode: copies the config files, runs the UI from `saucebase/core`, runs `npm install` |
| `--sync` | Copies `resources/css` edits back to `saucebase/core` |
| `--reset` | Reverts generated files to their pre-selection state |
| `--force` | With `--reset`, discards `resources/css` edits that are not in `saucebase/core` |
| `--no-skip-worktree` | Does not mark the generated files as `skip-worktree` in git |
| `--no-install` | Skips `npm install` |

---

### `saucebase docker:publish`

Copies the Docker files (`docker-compose.yml`, `Dockerfile`, nginx config, …) into an app, for example a contributor checkout. The Docker driver runs it for you.

```bash
saucebase docker:publish --ssl=no
```

Takes `--path`, `--ssl=yes|no` (default yes; `no` publishes the plain-HTTP nginx config) and `--force` to overwrite existing files without asking.

---

### `saucebase update`

Updates the `saucebase` CLI itself to the latest release, including a new major version. It doesn't touch your apps: update an app's packages with `composer update` in the app.

```bash
saucebase update
```

## How it works

`saucebase` is a standalone `Illuminate\Console\Application` (not a Laravel package — no service provider). It operates on a target directory via `--path`, running artisan steps as subprocesses (`php <path>/artisan …`). Project creation is delegated to `laravel/installer`; everything after — environment, database, frontend, modules — is the Saucebase install flow.

## Troubleshooting

### SQLite: "database is locked"

The native, Herd and Lerd drivers use SQLite. By default it doesn't wait when another request or a queue worker is writing, and the second write fails. In `config/database.php`, under `sqlite`, set:

```php
'busy_timeout' => 5000,
'journal_mode' => 'wal',
```

Writers then wait up to five seconds, and reads no longer block writes. The Docker driver uses MySQL and isn't affected.

## License

MIT
