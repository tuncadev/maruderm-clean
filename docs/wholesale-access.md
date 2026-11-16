# Wholesale applications and approval (W03)

Implementation branch: `feat/w03-wholesale-approvals`, based on retail backend
commit `1148042d`. The isolated `maruderm-wholesale.php` MU-plugin adds no roles,
tables, login mechanism, scheduled jobs or provider calls. It uses existing
WordPress identities, including the headless Application Password authentication
already provided by `maruderm-headless-auth.php`. There is no data migration or
database synchronization. Existing retail routes, sessions, customer roles and
orders are unchanged by this plugin.

## Customer contract

Authenticated `GET /maruderm-wholesale/v1/application` returns only the current
user's application. `POST` to the same route accepts a JSON object with required
`company`, `contactName`, `phone` and optional `website`, `taxId`. No other input
keys are accepted; every value must be a string of at most 500 bytes. Optional
website URLs must be valid HTTP(S) URLs. Empty required values are rejected.
The endpoint does not fetch the supplied website.

The public result contains `status`, `business`, `submittedAt` and `reviewedAt`
when applicable. It never returns the internal revision or staff user ID.
Responses in this namespace carry `private, no-store` and vary on authorization
and cookie. Stable error codes support Ukrainian/Russian frontend translations;
the W04 storefront must supply its authored copy. WordPress cookie clients need
the normal REST nonce; headless server requests reuse Application Passwords.
No user ID or approval value comes from customer input.

States:

- `not_applied`: no wholesale record, no wholesale access.
- Submission creates `pending`; pending/approved details cannot be overwritten.
- Authorized staff can change `pending` to `approved` or `rejected`.
- Authorized staff can change `approved` to `revoked`.
- A rejected/revoked user can submit a fresh pending application. This never
  restores approval automatically. Retail access remains available.

Application data and decision attribution are stored as one protected user-meta
record, `_maruderm_wholesale_application`, without REST meta exposure. Staff
decisions record the actor and UTC time. Updates compare the previous record and
revision; stale forms and concurrent writes return conflicts. Invalid/duplicate
records fail closed and require administrator investigation.

Initial creation additionally takes a nonblocking per-user MySQL/MariaDB named
lock and re-reads metadata inside it. WordPress's `add_user_meta(..., true)` checks
then inserts without a unique user/key index, so it cannot guarantee uniqueness
between workers on its own. WordPress has no equivalent atomic lock API; this
guard uses only `GET_LOCK`/`RELEASE_LOCK` through the injected database connection,
while all record reads/writes still use WordPress metadata APIs. Lock names include
the database, user-meta table and user ID. A busy or unavailable lock returns 409
without writing; retries see the committed application. `finally` releases the
lock, and a dead connection releases it automatically. Existing-record updates
retain the compare-and-swap check. No lock rows, scheduled cleanup or migrations
are created.

## Staff review

WooCommerce → **Оптові заявки / Оптовые заявки** lists 50 applicants per page,
with business details, current state, submission/review times and the available
decisions. UI language follows the administrator's locale (Russian or Ukrainian).
Every decision requires POST, the user-specific WordPress nonce and the custom
`maruderm_review_wholesale` capability, mapped to existing `manage_woocommerce`
authority. No new permission is assigned to a role or customer. The existing
read-only `yonetici` restrictions continue stripping management rights, including
on mixed-role accounts. The service also checks the reviewer capability before
persisting a decision.

## Required integration for W09/W11

The namespace is `maruderm-wholesale/v1`. The pre-dispatch gate covers all methods
and nested paths under `/enquiries` and `/quotes`, including mixed-case route
matches. It checks current backend metadata on each call, clearing the user-meta
cache first. A locally cached frontend approval flag is never sufficient.
Guests, customers without an application, pending, rejected and revoked accounts
are denied; authorized reviewers can reach the staff handlers.

This card does not create enquiries, quotes or their persistence. W09/W11 must
use these resource paths and add route permission callbacks that enforce owner
identity for each private object and reviewer authority for each staff operation.
`AccessPolicy::approved()` supplies the fresh customer approval check;
`AccessPolicy::reviewer()` supplies staff authorization. Enquiry submission should
require `approved()` even for a staff account. The namespace gate alone does not
grant access to another customer's quote or permission to edit a quote.

## Validation and owner acceptance

Run `php scripts/test-wholesale-access.php` for focused offline permission,
tampering, stale-review, revocation, input and nonce checks. These use in-memory
fixtures and do not mutate WordPress accounts, orders or application records.
Run the required theme build with `npm --prefix wp-content/themes/maruderm run build`.
Keep reference-integrity gates enabled. An unrelated reference consumer failure
must be reported; do not force a missing-source fallback to bypass it.

After the build passes and independent review is authorized and passes, owner
acceptance should inspect the staff page, both UI languages, application details,
approve/reject/revoke actions, stale-tab feedback and pagination. Confirm retail
login/account/order behavior remains available after wholesale rejection or
revocation. Browser/visual acceptance belongs to the owner. W03 does not publish
code, authorize live decisions on customers or mark later enquiry/quote cards done.

The current local backend vhost is `https://maruderm.dev`; the workspace toolkit's
`maruderm.local` hint is stale. With an existing local admin session, use
`https://maruderm.dev/wp-admin/admin.php?page=maruderm-wholesale` for acceptance.
