# Isolated wholesale authentication (W01)

The wholesale frontend reuses existing WordPress identities, but must not reuse
the retail session issuer. Retail's `maruderm-headless-auth.php` deliberately
prunes `Maruderm Headless Session` passwords to five. A separate frontend cookie
would not stop wholesale logins from evicting retail passwords in that group.

W01 adds `AuthController` to the existing wholesale MU-plugin. Retail routes,
group, cap and success payload remain intact; thin issuer/logout wrappers use a
neutral shared storage guard to prevent concurrent credential loss. The new routes are:

- `POST /maruderm-wholesale/v1/login`: JSON `identifier`, `password`.
- `POST /maruderm-wholesale/v1/register`: JSON `email`, `password`, optional
  `firstName`, `lastName`.
- `POST /maruderm-wholesale/v1/logout`: authenticated JSON `uuid`.

Only expected string fields are accepted, with length bounds. Registration uses
WooCommerce's existing customer creation and the shared username convention. It
does not assign staff/wholesale roles or approval. Standard existing-user login
uses WordPress authentication and requires Application Password support/HTTPS.

Successful login/register returns the existing user-shaped response and a fresh
Application Password in the **Maruderm Wholesale Session** group. Only older
passwords in that group are pruned to retain at most five. Issuance/pruning and
wholesale logout use the neutral Application Password guard. Failed creation does
not preemptively prune valid sessions. Retail and unrelated application groups
are excluded by the precise prefix check.

Logout requires the requested UUID to match `rest_get_authenticated_app_password()`
and that stored password's name to belong to the wholesale group. A retail token,
cookie-only authentication or a different UUID cannot revoke retail/other sessions
through this endpoint. The frontend clears only its own encrypted cookie even if
best-effort backend logout fails. Passwords remain normal WordPress user credentials;
resource permissions still rely on the existing fresh approval/ownership checks.

## Shared native storage boundary

`maruderm-application-password-guard.php` and its `maruderm-session-guard` class
are independent of either storefront. WordPress's Application Password API stores
all groups in one `_application_passwords` user-meta array. A mutex on wholesale
routes alone cannot protect that array from retail create/delete or native
last-used writes. The guard intercepts that exact metadata key before native
reads/writes, waits up to five seconds for its per-user database lock, and clears
the request's user-meta cache only after acquisition. This also handles identity
authentication that warmed a stale cache before waiting.

The lock remains held until PHP shutdown, covering an entire issuance/pruning
sequence and any later native usage/deletion in the request. Shutdown releases
it; a disconnected database connection releases its named locks automatically.
Failed acquisition prevents further password reads/writes in that request, so
an unavailable lookup cannot be saved as an empty replacement. Native auth failure
is marked503 on contention rather than401: existing retail clients clear session
cookies on401, whereas a busy store does not prove revocation. Unrelated user-meta
keys retain their behavior. Native per-user delete-all remains covered; unscoped
cross-user raw metadata deletion is rejected because one user lock cannot cover it.
Custom code must use the native targeted-key APIs, not direct SQL writes.

The existing wholesale response policy supplies no-store/private headers. Errors
are stable generic codes; internal WordPress authentication/provider text is not
returned. The frontend supplies authored Ukrainian/Russian error messages and
never exposes credentials to its customer components.

Run `php scripts/test-wholesale-auth.php` for offline security/group-isolation
fixtures. It executes the **actual wrapped retail issuer** alongside the new
controller, including repeated wholesale logins, pruning, matching logout,
malformed input, registration role/approval exclusion and failure preservation.
No real customer/password records are created. Existing wholesale access checks
remain required for the bootstrap integration, plus the relevant theme build.
`php scripts/test-application-password-concurrency.php` additionally uses the
installed WordPress password class, hook dispatcher and error class with in-memory
storage. Two request/connection fixtures interleave both login orders, native
deletion, retail logout and last-used writes, including pre-warmed metadata caches.
Successful credentials remain present, deletions are not resurrected, both group
caps remain five, locks release, and busy auth remains503. No real records are written.

W01's composite review includes this backend addition and the new app. No source
publication, credential migration, database synchronization or existing customer
changes are performed by implementation. A future authorized deployment must make
these routes available before enabling wholesale frontend auth. This does not
authorize changing the optional wholesale_price editor or its publication gate.
