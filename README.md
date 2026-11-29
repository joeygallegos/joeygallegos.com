# Joey Project

## SSH Connection and Key Hygiene

### Requirements

- Windows with OpenSSH client available (`ssh` on PATH)
- PowerShell
- Access to source key: `D:\Dropbox\Code\joey\keys\StardustPrivateOpenKey`
- Recommended: run first setup in an elevated terminal (Run as Administrator) so ownership/ACL fixes can succeed

### Connection Script

- Script: `D:\Dropbox\Code\joey\keys\connect.ps1`
- The script now:
1. Logs each step and errors
2. Checks whether it is running as Administrator
3. Repairs source key ACLs when elevated
4. Copies key to `C:\Users\Joey\.ssh\StardustPrivateOpenKey`
5. Applies strict ACLs to destination key
6. Connects with `ssh -o IdentitiesOnly=yes`

### Logging

- Log file location: `D:\Dropbox\Code\joey\keys\connect-YYYYMMDD.log`
- Includes step-by-step commands and failure points

### Key Hygiene Rules

- Keep private keys out of shared/public folders
- Use a local runtime copy in `~/.ssh`
- Do not grant broad access (`Users`, `Everyone`, `Authenticated Users`) on private key files
- Use one key per machine/user where possible
- Rotate/revoke keys if a key is exposed

### Troubleshooting

- `Access is denied` on source key:
1. Run script in elevated PowerShell at least once
2. Confirm file exists and is not locked by another process

- `Load key ... Permission denied`:
1. Confirm destination key exists in `~/.ssh`
2. Re-run script so destination ACL hardening is reapplied

- Password prompt appears instead of key auth:
1. Verify key is readable by current user only
2. Verify server has matching public key in `authorized_keys`
3. Run with `ssh -vvv` for detail

## Running Tests

This project uses Pest (with PHPUnit underneath).

### 1. Set PHP config for required extensions

PowerShell:

```powershell
$env:PHPRC = (Resolve-Path php.ini.testing)
```

### 2. Run test suite (Pest)

```powershell
composer test
```

Direct Pest command:

```powershell
php -c php.ini.testing vendor/bin/pest --colors=always
```

Direct PHPUnit command (if you need it):

```powershell
php -c php.ini.testing vendor/bin/phpunit --configuration phpunit.xml
```

### 3. Coverage commands

```powershell
composer test:coverage
composer test:coverage:gate
```

Coverage output paths:

- `build/coverage/clover.xml`
- `build/coverage/html`

Note: coverage requires a PHP coverage driver (`xdebug` or `pcov`). If no driver is installed, coverage commands will not run.

## Spotify Authorization

The `/spotify` authorization route is unavailable by default and is never registered in production. To perform an operator-initiated authorization, use an access-controlled assembly or staging environment, set `SPOTIFY_AUTH_ENABLED=true`, and configure `SPOTIFY_AUTH_USERNAME` plus a `password_hash()` value in `SPOTIFY_AUTH_PASSWORD_HASH`. Disable the setting immediately after authorization is complete.

The route accepts credentials only over HTTPS. The web server or reverse proxy must forward the `Authorization` header to PHP and preserve the HTTPS request scheme. Staging access controls are still required because this maintenance flow is not an end-user login or a complete administrator authentication system.

## Site Listener Authentication

Configure `SITE_LISTENER_TOKENS` as a comma-separated list of independently generated secrets. Callers must send a token in the `Authorization: Bearer <token>` header; query-string tokens are rejected. The three tokens previously committed to this repository must be considered compromised and must not be reused.

Migrate every caller before deployment. Missing or invalid credentials return a generic `401`, while missing server configuration fails closed with `503`.

## Request and Error Protection

Unsafe requests are protected by one-use, session-backed CSRF tokens. Contact-form validation preserves only visible form fields for the next request and never retains CSRF, honeypot, or session safeguards.

Production uses branded 404, 405, and 500 pages without exception details. The `/debug/`, `/test/`, and Spotify authorization routes are not registered in production.

## Commander Cody

Access-denied responses say `Invalid access with that chain code` and display a rejected chain-code UUID once after the clean-URL redirect. Missing or malformed UUIDs show `UUID: not provided`. Treat error-page screenshots as sensitive because they can contain a previously valid credential; successful credentials remain stored only as hashes.

The opt-in `/commandercody/` console queues the existing six remote-PC commands; it never executes OS commands. Its Slim controller and queue model preserve `INSERT INTO orders (source, command_uuid) VALUES (?, ?)` with source `66` and the supplied UUIDs. The remote executor is unchanged. The mobile console keeps the Commander Cody theme, playback-first controls, power confirmation in JavaScript, success/error feedback and optional sound. Without JavaScript, power buttons immediately submit; the page displays a warning.

Use the **existing Commander Cody database**, separate from the website database. PHP requires the PDO MySQL extension. Set `CODY_DB_HOST`, `CODY_DB_PORT`, `CODY_DB_NAME`, `CODY_DB_USER` and `CODY_DB_PASS` in server configuration or the application's protected `app/env/config.env`. Do not change the website's `DB_*` settings. The existing queue/MFA schema must include `orders(source, command_uuid)` and `mfa_settings(id, secret_base32)`. If `cody_mfa_guard` is missing, review and apply `migrations/commander-cody-mfa-guard.sql` with a migration account to that existing database. It only adds persistent MFA throttle/replay state, preserving orders and enrollment. Confirm both MFA tables are InnoDB. Runtime permissions are SELECT on both MFA tables, INSERT on `orders` and `mfa_settings`, and UPDATE on `cody_mfa_guard`; no DDL permissions are needed.

Set independent random `CODY_WRITE_NONCE` and `CODY_READ_NONCE` values, run `composer dump-autoload --no-scripts`, and set `CODY_ENABLED=true` only after configuration and staging verification. Existing bookmark links retain `/commandercody/?nonce=<credential>` and exchange the credential for a session before redirecting to a clean URL. Rotation invalidates the corresponding sessions on their next request. Redact query credentials in web/proxy logs; never commit real secrets. HTTPS is mandatory: configure TLS termination to preserve PHP's effective request scheme, without trusting arbitrary forwarded headers. The dedicated `CODYSESSID` cookie uses Secure, HttpOnly, SameSite=Strict and path `/commandercody`, covering either trailing-slash variant. Use PHP's locking file-session handler or a custom handler providing equivalent locking. The feature assumes the whole website origin is trusted; a cookie path does not isolate it from compromised same-origin scripts.

Existing SHA-1/six-digit/30-second TOTP enrollment stays compatible, with a fixed ten-minute authorization window, global five-failure/five-minute lockout and persistent accepted-step replay protection. One shared authenticator identity means lockouts and replay checks affect all operators/observers. Secrets remain in the existing plaintext database field; restrict database and backup access. Enrollment is operator-only and available only when no enrollment exists. MFA reset is an administrator maintenance procedure: disable the console, verify the administrator, remove enrollment `id=1`, reset the guard's failures/blocked_until to `0` and last_step to `-1`, revoke console sessions or rotate credentials, then re-enable and enroll. If earlier enrollment used an external QR service, schedule a controlled secret replacement.

One-use Slim CSRF and console request tokens block replay. Stale tabs receive replacement tokens without automatic retry. A lost response can still leave an uncertain queue outcome; this integration does not add database-backed idempotency. Success means queued, not executed. Haptics/audio are best-effort browser features; standard vibration is unavailable on iOS Safari. Assets are same-origin and the console has a restrictive CSP without inline/CDN scripts.

See [the test and rollout plan](docs/commander-cody-test-plan.md) for local commands, staging MySQL/concurrency/device checks and rollback. No dependency changes are required.

## Wishlist

The public **Filter by tag or price** strip includes category tags, custom tags, and price tags. Price tags can show one price band or group gifts by budget. Select **All prices** to clear the price selection. It uses the first dollar amount in each price note. The strip shows up to 20 category and custom tags, with Safe Picks first and the rest ranked by item count. Select one tag and optionally combine it with a price filter. The public tag entrance uses locally served Animate.css 4.1.1 and respects reduced-motion preferences. Gifts without a dollar amount appear in **Price not listed**.

Edit `app/config/wishlist-section-order.php` to choose the order of the public sections. Listed categories appear first in the order shown. Other categories appear alphabetically.

Share `/wishlist` for the public list. On `/wishlist/manage`, add an item by name, choose or type a category, and optionally enter a price note, an HTTPS store link, a direct HTTPS picture link, a public subtitle, and a public note about why you want the item. Add custom item tags separated by commas or pipes. Select a saved item to edit or remove it. Visitors complete purchases with the retailer. Remove a received gift from the editor. Open **Section comments**, choose a section, and save a public comment to display above that section in the category view. Clear the comment and save to remove it.

Before deployment, apply `migrations/wishlist.sql` followed by `migrations/wishlist-notes.sql` `migrations/wishlist-subtitles.sql`, `migrations/wishlist-section-comments.sql`, and `migrations/wishlist-item-tags.sql` (for an existing wishlist, apply only pending migrations) to the **website database**. Pause wishlist writes during an existing list’s migration and code cutover. The copy migrations retain their source tables for rollback. Each needs CREATE on the destination, SELECT on both tables, and INSERT on the destination. Allow the application account SELECT, INSERT, UPDATE and DELETE on `wishlist_gifts` and SELECT, INSERT and UPDATE on `wishlist_section_comments`, SELECT, INSERT, UPDATE and DELETE on `wishlist_item_tags`, and run `composer dump-autoload --no-scripts`. Serve over HTTPS and forward the Authorization header to PHP. Set `WISHLIST_PASSWORD_HASH` to a PHP `password_hash()` of your preset password in protected configuration (single-quote hashes in dotenv). Open the editor and sign in as `wishlist` with that password. When Commander Cody is enabled and the standalone wishlist password is unset, `/wishlist/manage` redirects to the Commander Cody editor. Open your existing operator bookmark, complete MFA, and select **Manage wishlist** in the console. The editor uses the existing scoped cookie, requires the operator role, and expires with the console session. Use your web server’s login rate limiting.

### Agent API

Set `WISHLIST_API_TOKEN` to an independent random secret of at least 32 characters. Send it in the Authorization bearer header over HTTPS. Rotate it to revoke agent access. The management form posts to the same API using the owner login and the site’s one-use CSRF tokens.

With `WISHLIST_API_TOKEN` available in the agent’s environment, this shell example adds an item:

```sh
curl --fail-with-body https://joeygallegos.com/wishlist/manage/api/items \
  -H "Authorization: Bearer ${WISHLIST_API_TOKEN}" \
  -H 'Content-Type: application/json' \
  -d '{"name":"Pour-over kettle","category":"Coffee","price":"Around $60","product_url":"https://example.com/kettle"}'
```

Create returns HTTP 201 with the item ID and revision. Optional fields are `category`, `price`, `product_url`, `image_url`, `subtitle` and `note`. Subtitles accept up to 240 characters and appear publicly. Notes accept up to 1,000 characters and appear publicly. On update, omitting the `subtitle` or `note` key preserves that field, and sending an empty string clears it. GET the same endpoint to list items, or append `/{id}` for one item. POST to `/{id}` with all desired fields and the current `revision` to replace it. To remove it, POST `{"action":"remove","revision":1}` with the current revision. Invalid fields return 422. A stale edit or removal returns 409. Read the current item before retrying.
