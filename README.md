# MonkeysLegion Inertia starter (private candidate)

This project is a private review baseline, not a released starter. It carries the skeleton examples and the Phase 3 account-action integration. The latter requires the unpublished Auth candidate and its migration. Do not use this candidate with production data.

```sh
cp .env.example .env
composer install --no-scripts
composer test
```

The browser preview uses React/Inertia for `/sign-in`, `/sign-in/two-factor`, and `/account` and uses standard form POSTs with session CSRF tokens. Build assets with `npm ci && npm run build` before starting the app. Sign-in rotates the session and CSRF token and does not send bearer tokens to the browser.

`tests/Browser/session.cjs` is an opt-in Playwright Chromium smoke test. Point `ML_BROWSER_URL` at a disposable `127.0.0.1` instance configured with the Phase 3 candidate packages and a fixture user (`member@example.test` / `fixture-password`, no TOTP). The test requires Playwright and installed Chromium; run `node tests/Browser/session.cjs`. Do not use these fixture credentials in staging or production. `tests/Browser/recovery.cjs` separately checks TOTP and password reset using local HTTPS, Redis, a queue worker, and Mailpit. See the [recovery smoke setup](tests/Browser/README.md). Hosted staging verification remains open.

Use [the account-action setup guide](docs/guides/starter-account-actions.md) for database and delivery prerequisites. For release, verify the final package constraints in a clean Composer install and run protected staging security, browser, mail, and queue checks. Never commit local environment or Composer overrides.
