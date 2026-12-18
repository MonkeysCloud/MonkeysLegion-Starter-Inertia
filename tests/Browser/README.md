# Browser account smoke tests

Use a fresh, disposable loopback instance with the framework and its dependencies installed from Packagist, SQLite and `ext-redis`. Run `npm ci && npm run build` before starting the app. Apply `vendor/monkeyscloud/monkeyslegion-auth/migrations/account-actions.sql`, `database/migrations/totp-enrollment.sql`, `database/migrations/browser-sessions.sql`, and an SQLite equivalent of the starter's users schema (including `name` and nullable `remember_token`). Use a fresh database, Redis state, and inbox.

- Serve the app with `APP_ENV=testing`, `APP_DEBUG=false`, disposable random application and JWT keys, and an SQLite database file. Terminate TLS on a loopback reverse proxy at `https://127.0.0.1:19443`; a self-signed test certificate is sufficient. Set `APP_URL` to that origin, `SESSION_COOKIE_NAME=__Host-session`, and `SESSION_COOKIE_SECURE=true`. Keep the cookie domain unset.
- Use isolated Redis for both `auth.state.driver = redis` and `QUEUE_DEFAULT=redis`. Start a separate queue worker with the same application config and SQLite path. Use `php -d max_execution_time=0` for a long-running CLI worker if the local PHP configuration imposes a time limit.
- Run Mailpit with its HTTP API on `127.0.0.1:19225` and SMTP on `127.0.0.1:19125`. Set `MAIL_DRIVER=smtp`, `MAIL_HOST=127.0.0.1`, `MAIL_PORT=19125`, and `MAIL_ENCRYPTION=none` for this loopback inbox only.
- With Playwright and Chromium installed, run `node tests/Browser/signup.cjs` against the running stack. Override `ML_BROWSER_URL` and `ML_MAILPIT_URL` for different loopback ports. `ML_PLAYWRIGHT_MODULE` and `ML_CHROMIUM_PATH` can point to an existing installation.

Signup creates its own address and checks real browser form submission, CSRF rejection, duplicate safety, Redis-to-SMTP delivery and resend, invalid and reused codes, and sign-in with the original password after verification.

## Password recovery fixture

To run `node tests/Browser/recovery.cjs` with the same stack, seed `member@example.test` with a hash of `fixture-password`, a positive token version, a non-null `email_verified_at`, and TOTP secret `GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ` (RFC fixture key only). The test changes this password; reset the fixture and use fresh Redis state for each run.

The run checks Secure/HttpOnly/SameSite and host-only cookie settings, TOTP with CSRF, actual queue-to-SMTP delivery, single-use recovery, revocation of the previous session, and continued TOTP enforcement after reset. It does not validate a hosted certificate or deployment configuration. Never use these credentials, the fixture TOTP key, or the local SMTP settings on a real deployment.

## Authenticator enrollment and recovery codes

Seed `member@example.test` with a hash of `fixture-password` and a non-null `email_verified_at`, but **without** a TOTP secret. Run `node tests/Browser/totp.cjs` with the same HTTPS and isolated Redis configuration; no inbox or worker is required for this test. It exercises the real forms, CSRF, old-session revocation, recovery-code replacement, sign-in using recovery codes, and disable. Reset the fixture and Auth state before rerunning it.

## Browser session lifecycle and deletion

Seed a disposable verified account `member@example.test` with a hash of `fixture-password` and no TOTP enrollment. With all three account migrations applied, run `node tests/Browser/lifecycle.cjs` on the loopback instance. The test uses three independent browser contexts and permanently deletes that fixture account. No inbox or worker is needed. The PHP suite separately exercises deletion with TOTP and transaction rollback.
