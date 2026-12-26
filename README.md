# MonkeysLegion Inertia Starter

A React starter using [Inertia](https://inertiajs.com/) and Vite with PHP routes and controllers. The browser uses session cookies, not bearer tokens. Built on [MonkeysLegion](https://github.com/MonkeysCloud/MonkeysLegion).

## Quick start

Requires PHP 8.4+, Composer 2, Node.js 22 with npm, and a supported database for persistence. The project requires MonkeysLegion `^2.2` and installs dependencies from Packagist.

```sh
git clone https://github.com/MonkeysCloud/MonkeysLegion-Starter-Inertia.git
cd MonkeysLegion-Starter-Inertia
composer install
npm ci
npm run build
```

Composer creates `.env` from `.env.example` if needed and generates separate random values for missing or blank `APP_KEY` and `JWT_SECRET`. Existing non-empty values are kept. If you installed with `--no-scripts` or copied an older `.env`, run `php bin/bootstrap-env.php` before starting the server.

For deployed environments, manage both secrets separately in your deployment configuration. Never commit `.env`.

Set your database credentials in `.env` and prepare your application's schema using the [database guide](docs/guides/database.md). Browser sign-in requires an existing account in that database. Run `composer serve` to start the local server on port 8000.

## What’s included

- Open `http://localhost:8000/sign-in`. The sign-in, two-factor, and account screens use CSRF-protected forms. Sign-in rotates the session and CSRF token; sign-out is a POST to `/sign-out`.
- Build the frontend before opening the account screens or running PHP tests. Vite generates `public/build/manifest.json`, which the server needs to render those pages.
- The [optional Playwright smoke tests](tests/Browser/README.md) use a disposable loopback installation.

To enable browser signup (`/sign-up`), email verification (`/verify-email`), or password reset, follow the [account-action setup guide](docs/guides/starter-account-actions.md). These flows require the account-action migration, a queue worker, and a mail transport.

Browser passkeys are off by default. See the [passkey guide](docs/guides/durable-passkeys-local.md) for the optional SQLite/MySQL schema, HTTPS configuration, and browser verification. Passkeys do not replace password-plus-TOTP for accounts with TOTP enabled.

Browser two-factor setup, recovery-code replacement, and disable are available from `/account`; see the [TOTP setup guide](docs/guides/starter-account-actions.md#browser-two-factor-authentication).

## Tests and documentation

Run `composer test` with PDO SQLite enabled for SQLite tests. See the [framework guides](docs/index.md) and [security reporting policy](SECURITY.md). This project is [MIT licensed](LICENSE).
