# MonkeysLegion Inertia Starter

[![Packagist](https://img.shields.io/packagist/v/monkeyscloud/monkeyslegion-starter-inertia.svg)](https://packagist.org/packages/monkeyscloud/monkeyslegion-starter-inertia)

A React starter using [Inertia](https://inertiajs.com/) and Vite with PHP routes and controllers. The browser uses session cookies, not bearer tokens. Built on [MonkeysLegion](https://github.com/MonkeysCloud/MonkeysLegion).

## Quick start

### Create the project

Requires PHP 8.4+, Composer 2, and the required PHP extensions (including DOM and SimpleXML). This starter declares Framework `^2.5` in [`composer.json`](composer.json). For an existing project, use the upgrade steps below instead of `create-project`.

```sh
composer create-project monkeyscloud/monkeyslegion-starter-inertia my-app
cd my-app
```

Composer creates `.env` from `.env.example` if needed and generates separate random values for missing or blank `APP_KEY` and `JWT_SECRET`. Existing non-empty values are kept. If you installed with `--no-scripts` or copied an older `.env`, run `php bin/bootstrap-env.php` before starting the server.

For deployed environments, manage both secrets separately in your deployment configuration. New `.env` files are private to the installer. If PHP-FPM runs as another user, follow the [deployment guide’s permission handoff](docs/guides/deployment.md#php-fpm-env-file-permissions) before serving requests. Never commit `.env`.

### Run locally without Docker

Configure `.env` for your database if you want to use features that need persistence. Install Node.js 22.12+ (or 20.19+ on the Node 20 line) with npm for the frontend build.

```sh
npm ci
npm run build
composer serve
```

Open [http://localhost:8000](http://localhost:8000).

### Run with Docker Compose

After `composer create-project` and `cd my-app` above, start Docker Desktop (or Docker Engine with Compose v2), then run these commands instead of the local steps above:

```sh
php bin/bootstrap-env.php --docker &&
  docker compose run --rm --build node-build &&
  docker compose up -d --build
```

The bootstrap fills in missing secrets, preserves existing keys, and switches untouched host service defaults to Docker defaults. It is safe to rerun. Review customized database or cache settings in `.env` before starting the stack. Do not commit `.env`.

Open [http://localhost:8000](http://localhost:8000). If the app is still starting, run `docker compose logs -f app`. Use `docker compose down` to stop the stack without deleting data. See the [Docker guide](docker/README.md) for the service URLs and troubleshooting.

For features that use the database, prepare your schema using the [database guide](docs/guides/database.md). The account screens require an existing user.

## Where to start in the code

Start with [`resources/js/Pages/`](resources/js/Pages/) for React pages and [`app/Controller/`](app/Controller/) for PHP routes and page props. Keep browser mutations on session-backed, CSRF-protected routes.

## What’s included

- Open `http://localhost:8000/sign-in`. The sign-in, two-factor, and account screens use CSRF-protected forms. Sign-in rotates the session and CSRF token; sign-out is a POST to `/sign-out`.
- Build the frontend before opening the account screens or running PHP tests. Vite generates `public/build/manifest.json`, which the server needs to render those pages.
- The [optional Playwright smoke tests](tests/Browser/README.md) use a disposable loopback installation.

To enable browser signup (`/sign-up`), email verification (`/verify-email`), or password reset, follow the [account-action setup guide](docs/guides/starter-account-actions.md). These flows require the account-action migration, a queue worker, and a mail transport.

Browser passkeys are off by default. See the [passkey guide](docs/guides/durable-passkeys-local.md) for the optional SQLite/MySQL schema, HTTPS configuration, and browser verification. Passkeys do not replace password-plus-TOTP for accounts with TOTP enabled.

Browser two-factor setup, recovery-code replacement, and disable are available from `/account`; see the [TOTP setup guide](docs/guides/starter-account-actions.md#browser-two-factor-authentication).

## Upgrade an existing app

Work on a branch, back up persistent data, and keep your app source and configuration. Do not install a new project over an existing app.

With MonkeysLegion CLI 2.10 or newer, run `php vendor/bin/ml upgrade:check --json` for a read-only compatibility checklist. `php vendor/bin/ml about` shows the installed framework and an offline support baseline. Use the [versioned documentation index](https://monkeyscloud.github.io/MonkeysLegion-Skeleton/llms.txt) to find the 2.x upgrade guide and support windows. The starter and its framework dependency have independent versions.

For optional source rewrites, install [MonkeysLegion Rector 1.x](https://packagist.org/packages/monkeyscloud/monkeyslegion-rector) as a development dependency (`composer require --dev monkeyscloud/monkeyslegion-rector:^1.0`). Use the `rector.php` example in the [2.x set documentation](https://github.com/MonkeysCloud/MonkeysLegion-Rector/tree/1.0.0#try-the-local-candidate) for app-owned PHP, then run `vendor/bin/rector process --dry-run` and review the proposed changes. Run your application tests before deploying.

## Tests and documentation

After building the frontend, run `composer check` with PDO SQLite enabled. It runs PHP CS Fixer (`@PSR12`), PHPStan at level 9, and PHPUnit. Run `composer cs-fix` to apply formatting. CI audits and checks the lowest and highest compatible Composer dependency sets on PHP 8.4 and 8.5, alongside the existing runtime and browser checks.

The browser checks run on loopback, including checks that use production settings. This starter has not been tested in production. Hosted HTTPS verification and end-to-end testing with a production mail transport are deferred. Before deployment, verify your HTTPS URL and secure cookies, and test account email delivery with your own queue worker and mail provider.

See the [agent instructions](AGENTS.md), [local guides](docs/index.md), [versioned docs and `llms.txt`](https://monkeyscloud.github.io/MonkeysLegion-Skeleton/llms.txt) and [security reporting policy](SECURITY.md). This project is [MIT licensed](LICENSE).

## CSV, SQS, SMS, and push

- **SQS:** Install `aws/aws-sdk-php`, set `QUEUE_DEFAULT=sqs`, and configure `queue.stores.sqs` in `config/queue.mlc`. Prefer IAM role credentials. Create one standard SQS queue per application queue and one for failed jobs (by default `ml_queue-default` and `ml_queue-failed`). Set `QUEUE_VISIBILITY_TIMEOUT` higher than the worker timeout. See the [Queue guide](https://github.com/MonkeysCloud/MonkeysLegion-Queue#amazon-sqs).
- **CSV:** Inject `MonkeysLegion\Serializer\Serializer` and call `toCsv()` or `fromCsv()`. Configure the delimiter, BOM, and formula escaping in `config/serializer.mlc`. Formula escaping is enabled in this template; any apostrophe it adds remains when the CSV is read back.
- **SMS and push:** Add `"sms"` or `"push"` to `notifications.channels` in `config/notifications.mlc`. Leave credential fields `null` to read your provider’s credentials from the environment. Enable `ext-curl` (with HTTP/2 for APNs) and `ext-openssl` for push, and define `routeNotificationForSms()` or `routeNotificationForPush()` on the recipient. See the [Notifications guide](https://github.com/MonkeysCloud/MonkeysLegion-Notifications).

The queue defaults to the null store and notifications default to mail. Framework 2.5.1 also preserves raw values in explicit notification credential environment references. Never commit provider credentials.
