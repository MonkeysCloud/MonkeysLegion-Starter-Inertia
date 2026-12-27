# Inertia passkeys

Inertia supports opt-in browser enrollment, sign-in, credential removal, and account deletion cleanup with `monkeyscloud/monkeyslegion-webauthn` from Packagist. Passkeys remain disabled by default; Composer does not apply the optional schema.

## Verify locally

After installing dependencies with `composer install`, run:

```sh
vendor/bin/phpunit --do-not-cache-result tests/Integration/DurablePasskeyVerifierFactoryTest.php
```

SQLite uses a temporary file. To test MySQL too, set `WEBAUTHN_MYSQL_TEST_DSN`, `WEBAUTHN_MYSQL_TEST_USER`, and `WEBAUTHN_MYSQL_TEST_PASSWORD` for an **empty, disposable test database**. The test creates and drops the two WebAuthn tables and uses native prepares. Use `--fail-on-skipped` if both engines must run. Do not use an application database.

The factory test uses the WebAuthn package's stock SQLite/MySQL credential and challenge schemas. The service stays off by default and only accepts a started session, trusted deployment scope and canonical RP hostname. Configure the exact HTTPS origin with `PASSKEYS_ORIGIN` (defaults to `https://<rp_id>`); its hostname must equal the configured RP ID. The RP and origin are never inferred from request headers. PostgreSQL and in-memory fallback are not implemented. Each request must build a new verifier; its database connection must be in autocommit mode.

## Owner-scoped account deletion

In a **disposable** rehearsal with no existing WebAuthn tables, apply `database/optional/passkey-ownership/sqlite.sql` or `mysql.sql` after the starter's account tables, **instead of** the verifier's stock credential and challenge DDL. The stock tables have no Inertia ownership constraint and do not provide this cleanup. These files do not upgrade or backfill an existing WebAuthn database. Use InnoDB on MySQL, with `users.id` defined as `BIGINT UNSIGNED`; use `users.id INTEGER PRIMARY KEY` on SQLite. Enforce foreign keys on every connection, including autocommit verifier connections. Do not enable `PASSKEYS_ENABLED` to try cleanup; it does not control the database cascade.

The existing authorized hard delete removes that user's ownership rows, credentials, and owner-bound registration and authentication challenges in the same SQL transaction, across all of the user's stored tenant/RP scopes. Other owners are preserved. No second connection or verifier call participates in deletion. The owner row links the trusted user ID to an opaque handle scoped by tenant and RP. The stock PDO stores use the raw handle for challenges and standard padded Base64 for credentials, so the owner row stores both forms. Enrollment creates a random, immutable owner handle and writes both forms from the same bytes. This flow is email-first; discoverable/userless challenges are unsupported.

With the local dependencies installed, verify cleanup on SQLite and an empty disposable MySQL database (use the same three `WEBAUTHN_MYSQL_TEST_*` variables above):

```sh
vendor/bin/phpunit --do-not-cache-result --fail-on-skipped tests/Integration/PasskeyAccountCleanupTest.php
```

The tests assert that failed proof and rejected account deletion preserve data, that successful deletion preserves other accounts even when their handles match in different scopes, and that separate storage connections cannot commit owner-bound writes through or after deletion. These are database-level write/deletion checks, not end-to-end enrollment or browser verification.

## Inertia HTTPS acceptance

Build the Inertia assets with `npm ci && npm run build`. Install Playwright and its Chromium or set `ML_PLAYWRIGHT_MODULE` and `ML_CHROMIUM_PATH` to existing installations. Both variants require `ext-redis` and Docker for the disposable Redis instance. The MySQL variant also requires `pdo_mysql`.

```sh
python3 tests/Browser/run-passkeys-inertia.py --database sqlite
python3 tests/Browser/run-passkeys-inertia.py --database mysql
```

This runs the real Inertia routes and UI in a disposable application copy with production CSP enforced, a disposable SQLite file or Docker-managed MySQL 8.4 instance, self-signed loopback TLS, and Chromium. Both runs apply the optional schema to a populated starter without stock verifier tables and check that existing account and browser-session rows remain unchanged. The browser also obtains a real assertion, waits for a separate connection to commit the TOTP account transition, and verifies that finish cannot start a session. Verified accounts without TOTP can enroll or remove passkeys after password proof and can sign in with an assertion that requires authenticator user verification. Accounts with TOTP retain the existing password-plus-TOTP flow; passkeys do not replace either factor for those accounts. A successful passkey sign-in rotates the browser session and rechecks current account policy and the credential under the session-write transaction.

## Release work remaining

- Before enabling the feature, verify the deployment's HTTPS origin (including `APP_URL`), shared rate-limit store, and ingress request-size limit. Set `PASSKEYS_RP_ID`, `PASSKEYS_RP_NAME`, `PASSKEYS_TENANT_ID`, and, if needed, `PASSKEYS_ORIGIN` before setting `PASSKEYS_ENABLED=true`.
- The additive migration is for Inertia installations without WebAuthn tables. Do not run it against installations with stock verifier tables; no automatic backfill or ownership mapping is provided. Verify supported operating procedures in a clean staged deployment before enabling this feature.
- This flow does not issue API tokens. API passkeys require a separate trusted ceremony context and MFA/token-issuance policy.
