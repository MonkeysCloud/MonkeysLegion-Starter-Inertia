# Starter account actions

Apply `vendor/monkeyscloud/monkeyslegion-auth/migrations/account-actions.sql` alongside your users schema. Configure a real database or Redis queue, a queue worker, and a private mail transport. The default null queue or mail driver does not deliver codes. Production needs shared Auth rate limiting and normal CSRF protection for browser clients; do not exempt cookie-authenticated routes. Test delivery with disposable accounts before enabling the feature.

## Browser signup and email verification

The users table needs a unique `email`, a `name` column (included for new installs), a password hash, and the existing account-action fields. If your schema predates `name`, add it and backfill existing users before deploying. Apply the Auth account-action migration before enabling mail delivery.

1. Open `/sign-up` and submit a name, email, and matching passwords. Signup uses the Auth password policy and does not start an authenticated session. The response does not report whether the address is already registered; duplicate signup does not change credentials.
2. Open `/verify-email` and enter the code from the email. If mail didn't arrive, request a code there. Requests use the same rate limits as the account-action API. The generic acknowledgement does not guarantee delivery.
3. A valid code marks the address verified and returns you to `/sign-in`. Expired, incorrect, and reused codes are rejected. Codes are submitted in a CSRF-protected form, never in a URL.

Verification records mailbox ownership. Configure HTTPS, secure session cookies, shared Auth state, and working queue and mail delivery before offering signup to users.

## Browser two-factor authentication

Apply `database/migrations/totp-enrollment.sql` once, after creating the users table. The flow uses the existing `two_factor_secret`, `token_version`, and nullable `remember_token` columns and the framework encrypter. Configure a stable `APP_KEY`, HTTPS, secure session cookies, and shared Redis Auth state (including rate limiting and TOTP replay protection) before using the feature. The memory Auth state is for local tests only. Do not exempt `/account/two-factor/*` from CSRF protection.

- In `/account`, enter your current password and set up an authenticator. Open the provisioning link or copy the key into a time-based authenticator, then enter its six-digit code within 10 minutes. Setup does not enable TOTP until confirmation succeeds.
- Save the eight recovery codes when shown. Each can replace an authenticator code once at sign-in. The setup key and recovery codes are rendered in uncached, server-rendered POST responses rather than Inertia page state, and codes are stored only as digests. Do not log these responses or form bodies.
- Replacing recovery codes or disabling TOTP requires your current password and a fresh authenticator code, not a recovery code. Replacement invalidates all previous recovery codes. Setup, replacement, and disable sign you out and invalidate prior sessions and tokens. A TOTP step used in one operation cannot be reused; wait for the next code if needed.

Schedule pruning of expired `auth_totp_enrollments` rows (`expires_at` is Unix time in seconds), and remove enrollment and recovery rows when deleting accounts. This migration does not import the legacy `two_factor_recovery_codes` JSON field. Existing authenticator secrets remain usable; users with those secrets can generate a new recovery set.

## Account-action API

All endpoints are POST under `/api/v2/account-actions`:

| Path | Body | Result |
| --- | --- | --- |
| `/email/request` | `email` | Generic 202, whether or not the account exists |
| `/password/request` | `email` | Generic 202, whether or not the account exists |
| `/email/confirm` | `token` | 200 on success, 422 for an invalid or expired code |
| `/password/confirm` | `token`, `password` | 200 on success, 422 for invalid input |

Rate limits apply to requests and confirmations. The queue carries the address and purpose, never the token. The worker looks up the recipient, issues a code, and sends it directly through the configured transport. Do not log confirmation bodies or email contents. Schedule pruning of expired account-action records.

Password reset increments the credential version and clears the stored `remember_token` digest in the same transaction. Ensure existing databases add the nullable `remember_token` column (64 characters) before enabling reset; the starter's entity mapping declares it for new schemas. A local SQLite guard test covers existing session and remember-me revocation. Other authentication guards and deployed starter kits still need verification. Check HTTP routing and CSRF with the real deployment configuration.

### Browser verification policy

Browser sign-in only starts a session after successful credentials (including TOTP where configured) and a verified email address. Account and authenticator pages also check current verification status. Existing users with a null `email_verified_at` must verify their address before they can sign in again. Resend and password recovery remain available to signed-out users. This policy does not change the API starter or automatically protect additional application routes.
