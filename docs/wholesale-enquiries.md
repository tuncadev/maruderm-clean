# Private wholesale enquiries (W09)

Based on accepted W03/W05 backend source `83a192e5a2fab7644ac7530f01c77d7456a47a59`.
Task branch: `feat/w09-wholesale-enquiries`. This extends the isolated wholesale
MU-plugin. It does not create WooCommerce orders, prices, payments, stock
reservations/deductions, CRM orders, shipping labels or fiscal receipts.

## Customer API

All routes require the existing authenticated WordPress identity and a freshly
approved wholesale application, including staff accounts using these customer
routes. Normal REST cookie clients need the WordPress REST nonce; headless
server requests reuse the existing Application Password mechanism. No client
customer ID, company details or approval flag is trusted.

- `POST /maruderm-wholesale/v1/enquiries`
- `GET /maruderm-wholesale/v1/enquiries?page=1`
- `GET /maruderm-wholesale/v1/enquiries/123`

For the local nginx backend use `https://maruderm.dev/index.php?rest_route=` plus
the route (and `&page=1` for pagination). Existing wholesale no-store headers and
the namespace permission gate remain active. Every route callback also checks
approval. Native WordPress post editing, search, REST and GraphQL do not expose
the new private record type.

Submission requires an `Idempotency-Key` header: 16–128 ASCII letters, digits,
underscore, hyphen, period or colon. A random UUID reused for the same attempted
submission is suitable. JSON example:

```json
{
  "language": "uk",
  "lines": [{"productId": 123, "sku": "8682397000000", "quantity": 11}],
  "supportRequest": "Потрібна консультація щодо асортименту."
}
```

Use real canonical IDs/SKUs from W05, not this illustrative ID. `language` defaults
to `uk`; `uk` and `ru` are supported. The optional support request is plain text
up to 2,000 bytes. Every line requires an integer canonical product ID, its exact
SKU and integer quantity **at least 10**. Eleven units is valid; no pack multiplier,
price tier or larger order minimum exists. Duplicate product IDs, translated
presentation IDs, changed SKUs, missing/hidden/protected/unavailable products,
variable parents requiring a variant, and unsupported types are rejected using
the W05 eligibility contract. There is no partial acceptance: one invalid line
rejects the entire new submission before persistence.

Unknown fields, including client financial values, are rejected and never used
or stored. Product identities, titles, stock state and presentation flags come
from fresh server catalog projections. Company/contact fields and account email
are snapped from the approved application/WordPress identity. Technical request
bounds are 1–200 distinct lines, quantities up to signed 32-bit integer maximum,
and SKUs up to 200 bytes. These bounds protect storage/input size; they do not
add a commercial order minimum or pack rule.

## Persistence, ownership and retries

An enquiry is a dedicated `maruderm_enquiry` private custom post, with one complete
JSON document in its content. It is never a payable `shop_order`. Registration
is nonpublic, excluded from search, has no generic editor or REST/GraphQL exposure,
and denies native post capabilities. There are no tables, role migrations or
post-meta fragments. The stable post ID is the enquiry ID; the author is always
the server-authenticated customer.

The immutable initial lifecycle is `submitted`. The document stores schema
version, customer identity, company/contact snapshot, canonical product/SKU and
quantity lines, authored names/presentation flags, point-in-time stock status,
optional support request, language and UTC submission time. W11 owns later staff
review/quote operations and lifecycle extensions. Customer mutation/deletion
routes are not provided. The snapshot is not a stock reservation or a promise
that stock remains unchanged while a manager prepares a quote.

The existing per-user database advisory lock serializes lookup and creation.
Only a key hash and a normalized request fingerprint are persisted; raw keys are
not stored or returned. Lines are sorted by product ID for fingerprinting:
reordering the same lines does not create a different request. Identical retries
return the original enquiry, even if product copy/stock later changes. Reusing a
key with different quantities, language or support text returns `409`. The same
key used by another customer is a separate request. Revoked approval still blocks
a retry or history read; an old local session flag does not grant access.

Each new request validates all lines, then re-reads approval before the single
insert. Storage failure returns a generic `503`; no partial line records exist.
If a post-insert hook fails after the complete document was persisted, the caller
may see `503`; retrying the same key reconciles to that complete record. Never
retry with a new key just because a response was lost. Busy/unavailable locks
return `409` without writing. Corrupt or ambiguous records fail closed.
Idempotency/history lookups bypass query-result caches and detect database read
errors through the injected WordPress connection. A failed lookup returns `503`,
never an apparently unused key that could create a duplicate.

Reads are scoped to both private record type and author. Missing and foreign IDs
return the same `404`; clients cannot pass a different customer ID. Lists contain
20 own records per page plus a `hasMore` flag, not a global count. Customer
responses expose only `id`, `schemaVersion`, `status`, `company`, `lines`,
`language`, `supportRequest` and `submittedAt`; internal customer/key/fingerprint
fields are omitted. W11 must add separately authorized staff routes rather than
weakening this customer ownership boundary.

## Validation and orchestration

`php scripts/test-wholesale-enquiries.php` exercises approval, tampering, per-line
minimums, product/SKU eligibility, ownership, no partial persistence, concurrency,
idempotent retry and uncertain-write reconciliation with in-memory fixtures.
W05's catalog is a mocked boundary in this suite; its own accepted catalog checks
cover the actual multilingual/protection/variation implementation. Integration
checks include existing access/catalog suites after bootstrap wiring, PHP lint,
read-only native registration/anonymous endpoint checks and the required theme
build. These narrow checks are necessary because this API accepts durable private
requests. No validation creates real customer/application/enquiry/order records.

The owner authorized independent review and automatic workflow acceptance after
PASS for this WholeSale loop. That is not a claim of manual visual inspection.
No push, merge to main, deployment or database synchronization is authorized.
