# Daily Checkbox shift opening

Owner scope (2026-11-02): use production WordPress, open **every day at 00:30 Europe/Kyiv**, and leave existing Checkbox automatic closing untouched. Owner follow-up (2026-11-10) authorizes deployment after review passes. Publication still follows the human-reviewed pull-request workflow. Activation requires the cashier API configuration below; never use portal credentials as substitutes.

## Configuration and operation

The MU-plugin `maruderm-checkbox-shifts.php` exposes `wp checkbox-shifts run`. It has no web endpoint, admin action or WordPress-Cron hook. A real server cron must explicitly invoke it. It starts disabled and needs the register license key, cashier PIN, exact expected fiscal number and explicit `ENV=prod` in the production project's ignored environment. Do not reuse portal login credentials. See `checkbox-shifts.env.example` for blank fields; do not copy local/CRM credentials or databases to production.

Environment precedence: process environment, then `.env.local`, `env.local`, `.env`. Live API requests also require `home_url()` to equal `https://wp.maruderm.com.ua` and reject `Maruderm_Environment::isLocal()`. No production bypass/force flag exists.

Offline preview (no provider requests, authentication, locks, logs or state writes):

```sh
wp --path=/path/to/wordpress checkbox-shifts run --dry-run
```

Proposed server cron, to install only after approval and confirmation of the server's PHP/WP-CLI paths:

```cron
*/5 * * * * /path/to/php /path/to/wp --path=/home/citymody/maruderm.com.ua/wp checkbox-shifts run
```

Run via the server's normal cron output/error monitoring; do not discard nonzero exits. The PHP code uses Europe/Kyiv explicitly and handles DST independently of the server/cron timezone. It opens only from 00:30 inclusive to 01:00 exclusive (a 30-minute recovery window). Before 00:30 it skips. After a missed window it reports `opening_window_missed` and requires operator attention instead of opening at an arbitrary late time. Cron executes repeatedly but opens at most once per day.

## Safety and verification

- A local file lock prevents concurrent workers; no expiring lock can release while another worker is still making an API request.
- The license key resolves the register; its fiscal number must match the configured expected number. Offline/test/ambiguous register states fail closed.
- Today's register shift history is checked, including already closed shifts. An existing shift is never reopened. A previous day's still-open shift requires operator attention.
- A deterministic register/day UUID and pending state are persisted and read back **before** the single opening POST. If a request times out or a response is lost, later runs only query that exact shift ID. They never blindly repeat the opening POST. A confirmed `OPENED` status on the same register marks success. `CREATED` remains pending until a later cron run confirms it; still pending at 01:00 or on a later day returns `opening_confirmation_overdue`. `CLOSED` without `opened_at` is a rejected opening, persists as `opening_rejected`, and remains an error without another opening attempt. A previously opened, subsequently closed shift is reconciled without reopening.
- A rejected or uncertain opening request remains pending. The operator must inspect the exact saved shift ID and Checkbox status before any deliberate repair of the plugin's option. There is no automatic reset/retry-write command. This favors missed opening over duplicate or wrongly targeted fiscal operations.
- No close, receipt, refund, settings, offline or signing-configuration operations are implemented. No `auto_close_at` or `X-Device-ID` is sent. Existing Checkbox closing settings remain the owner's configured source of truth.
- Credentials stay in the ignored environment, and tokens live only in process memory. HTTPS certificate verification is enabled and redirects are refused. Provider payloads, token values and raw exceptions are never logged. Sanitized outcome/error codes use WooCommerce log source `maruderm-checkbox-shifts`; CLI failures return nonzero for monitoring. Pending state is stored in one non-autoloaded option per register license fingerprint.

## Review and release (2026-11-10)

- Current Checkbox OpenAPI `2.112.0+18891fbf` confirms the endpoints, license/PIN authentication and asynchronous HTTP 202 opening contract.
- 41 offline fiscal-safety/transport checks and all five PHP syntax checks passed. The theme build and its reference-integrity/handoff checks passed in the isolated worktree using the verified 16-asset checked-in snapshot. No frontend/reference changes are included. The previous build blocker came from importing newer unrelated HTML assets; this release uses its existing committed snapshot.
- Review fixed rejected openings being mistaken for success and added an overdue-signing error. PR checks and production CI validate the fiscal code before updating production. The feature remains disabled by default; publication does not install a cron or set credentials.
- Read-only production preflight: clean `master` at `a38a8f5d`, PHP 8.3.36, WP-CLI `/usr/local/bin/wp`, scheduler absent, no matching cron, no `CHECKBOX_SHIFT_*` or `ENV` keys in the ignored production `.env`. Do not claim live cashier/signing readiness from offline checks.

Release sequence:

1. Publish the feature branch and review its PR checks. A human merges the PR to `master`; the existing production workflow fast-forwards the server. Verify the deployed SHA, plugin file checksums, and clean worktree.
2. Add `CHECKBOX_SHIFT_LICENSE_KEY`, `CHECKBOX_SHIFT_PIN_CODE` and the intended `CHECKBOX_SHIFT_FISCAL_NUMBER` to `/home/citymody/maruderm.com.ua/wp/.env`, with `CHECKBOX_SHIFT_ENABLED=false`. Set `ENV=prod` explicitly without duplicating or replacing unrelated environment values. Preserve private file permissions. Confirm the intended register and existing native automatic closing/cloud signing setup.
3. Run the production dry run with `/usr/local/php83/bin/php /usr/local/bin/wp --path=/home/citymody/maruderm.com.ua/wp checkbox-shifts run --dry-run`. It must report production true, no missing fields and the intended Kyiv schedule; it makes no Checkbox calls or state changes.
4. Back up the existing ignored environment and crontab privately outside the document root. Enable the feature and append exactly one cron entry, preserving all other jobs. Use the confirmed PHP/WP-CLI paths above, every five minutes; the code controls Kyiv/DST and the opening window. Direct output to a private monitored log outside the document root. Read back the configuration and count the matching cron entries. Enabling must not manually open a shift outside the scheduled window.
5. Confirm the first scheduled opening is `OPENED`, subsequent ticks do not create duplicates, and native closing still works. A live fiscal operation is required to establish these results; a dry run cannot prove them.

To disable future openings, set `CHECKBOX_SHIFT_ENABLED=false` and remove only its cron entry. This does not close or alter an already open shift. A rejected or ambiguous opening is never automatically retried. Investigate its exact saved shift ID with Checkbox before any manual state repair. No database synchronization is part of setup or deployment.

References: [Checkbox OpenAPI](https://api.checkbox.in.ua/api/openapi.json), verified version `2.112.0+18891fbf` on 2026-11-10; [native automatic closing](https://wiki.checkbox.ua/portal/settings/auto_closing).
