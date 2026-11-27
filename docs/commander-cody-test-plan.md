# Commander Cody verification and rollout

## Local automated checks

Run `composer dump-autoload --no-scripts` after adding these classmapped classes.

```powershell
php -c php.ini.testing vendor/bin/phpunit --configuration phpunit.xml
node --check public/assets/scripts/commandercody.js
node --test tests/commandercody.test.cjs
```

`CommanderCodyTest` runs real Slim routing, CSRF, form middleware, Twig and console code with an in-memory PDO protocol double. It checks the six exact UUIDs and source `66`, operator/observer access, clean redirects, credential rotation, fixed MFA expiry, secret reset, logout, malformed input, replay, stale-tab recovery, generic failures and encoded route protection. TOTP includes the SHA-1 test vector from [RFC 6238 Appendix B](https://www.rfc-editor.org/rfc/rfc6238#appendix-B), truncated to the six digits used by the existing enrollment. Node tests exercise request serialization, power cancellation, token replacement, uncertain outcomes and expiry against a DOM/fetch double. These doubles do not establish real MySQL locking or device behavior.

## Staging with the existing database schema

Use a staging copy, with its executor disconnected. Never test power commands against the live consumer.

1. Back up the existing database and current deployed page. Inspect `SHOW CREATE TABLE orders`, `mfa_settings` and any existing `cody_mfa_guard`. Confirm `orders(source, command_uuid)` and `mfa_settings(id, secret_base32)` match the existing contract and both MFA tables use InnoDB. Preserve enrollment and order rows. If the guard table already exists, verify its schema and row `id=1`; do not reset its state.
2. If missing, run `migrations/commander-cody-mfa-guard.sql` against that existing staging queue database with a migration account. Check row counts and enrollment before/after. The migration creates only the guard table and seeds a missing guard row; it never creates a replacement database or changes `orders`.
3. Configure dedicated `CODY_*` settings, regenerate the Composer autoloader, then enable the feature. Confirm the application's effective PHP HTTPS scheme through the actual trusted reverse proxy. Test that plain HTTP is denied, including encoded paths. Verify `CODYSESSID` is Secure, HttpOnly, SameSite=Strict and scoped to `/commandercody`; the public site cookie and contact form must still work independently. Confirm the production session handler locks concurrent requests.
4. Test operator and observer links, invalid/array-valued credentials, token rotation and clean redirected URLs. Verify the token never appears in page source; redact initial query strings from server/proxy/access logs. Confirm restrictive CSP, no external scripts or QR requests, and no cached console or error responses. Check both `/commandercody` and `/commandercody/` links.
5. Verify existing TOTP enrollment. In a separate empty MFA test fixture, verify operator-only enrollment; race two enrollment confirmations and confirm only one succeeds without overwriting the first. Test wrong/malformed codes, a previously accepted step, five failures across different sessions, the five-minute global lockout and successful recovery. Force a write failure inside the MFA transaction and confirm rollback preserves state. Synchronize server/authenticator clocks.
6. With the executor still disconnected, check each control adds exactly one row with its unchanged UUID and source `66`. Confirm cancel adds none, sequential volume taps work, replay adds none, refresh adds none, and stale tabs recover only on a deliberate next submission. Exercise rapid cross-button requests and concurrent requests across tabs/sessions. Check permission failures remain generic. Confirm database failures never produce a success toast.
7. Verify MFA expires ten minutes after verification, including continued activity, background tabs and a request at expiry. Test lock console, secret rotation and credential rotation. Simulate a lost response after an insert: the UI must not retry or imply the executor completed. Refresh before deciding whether to send another order.
8. Test mobile Safari/Android at narrow widths, two-column controls, safe-area toast, no scroll jumps on success, keyboard/VoiceOver focus and announcements, reduced motion, optional sound preference and vibration where supported. Standard vibration is not available on iOS Safari. Disable JavaScript and verify normal POST/303 behavior; power controls then enqueue immediately, as the visible warning explains.

## Production activation and rollback

Provision least-privilege runtime access and confirm the existing executor still reads the same orders. Resolve staging failures before enabling production. Do not deploy or send real power orders as part of local verification.

To roll back, disable `CODY_ENABLED` and restore the previous application version/page. Keep the additive guard table and existing orders/enrollment; removing it is unnecessary. Orders already queued remain queued and may still be consumed. Preserve the old site's routing/configuration backup until activation is verified.
