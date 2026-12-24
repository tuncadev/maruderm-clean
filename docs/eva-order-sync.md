# EVA ↔ KeyCRM orders

Verified 2026-10-20 against the live EVA Merchant API (schema 1.1.0) and KeyCRM. EVA orders use KeyCRM
source **9** ("Eva"). Products, prices and stock reach EVA only through the XML feed (`scripts/eva/README.md`).

## EVA Merchant API

- Base `https://merchant-api.eva.ua/api/v1`; docs `https://merchant-api.eva.ua/api/docs`, schema `/api/schema`.
- `POST /token` with the seller-cabinet login returns JWT `access` (1 day) and `refresh` (7 days, rotated by
  `POST /token/refresh`). Server-only ignored env: `EVA_API_USERNAME`, `EVA_API_PASSWORD`.
- Cloudflare rejects requests without an identifiable `User-Agent` (HTTP 403); the client sends one.
- Live responses are wrapped in `{success, message, data, pagination}`; pagination is `{count, page, page_size}`.
  The published schema shows neither. No rate-limit headers or webhooks: poll with `updated_from`, ~1 request/s.
- `items[].article` is our SKU/barcode (= KeyCRM SKU); `items[].sku` is EVA's internal ID and is ignored.
- `shipping.address.city_id` / `warehouse_id` are Nova Poshta refs identical to KeyCRM `city_ref` / `warehouse_ref`.
- Payment method arrives lowercase (`cash_on_delivery`). Order IDs are strings such as `8-083089592`.

Statuses settable through the API: 1 New, 11 Confirmed by seller, 12 Confirmed by buyer (requires
`tracking_number`), 9 Cancelled by buyer, 10 Cancelled by seller (both require `reason_id`). EVA also returns
7 for received/completed deliveries; this read-only lifecycle stage permits payment reconciliation and is never pushed to EVA. Allowed: 1→9/10/11,
11→12/9/10, 12→9/10. EVA sets 5 Shipped itself from TTN tracking. Seller deadlines: confirm within 24 h,
buyer confirmation within 48 h, ship within 72 h; missed deadlines auto-cancel with commission.

## Ownership (owner decisions 2026-10-20)

| Event | Action |
| --- | --- |
| EVA order created on/after the start date, explicitly New (1) or seller-confirmed (11), with no tracking | Create KeyCRM order (source 9, `source_uuid` = EVA ID), stage New |
| Matching hand-entered source 9 order exists | Adopt: link locally, no KeyCRM write. For late/held orders require one exact nonempty TTN match; phone + SKU quantities + total is only a fallback for ordinary new imports. |
| Unlinked EVA order is already buyer-confirmed/shipped/delivered (12/5/7), already has tracking, or has an unknown status | Review in WordPress; never enter KeyCRM as New. The hold persists through retries and source status regressions. An existing KeyCRM link resumes reconciliation only once both systems agree on the tracking number. |
| KeyCRM 2, 8, 9, 10 or 12 while EVA is 1 | EVA → 11 (only with push enabled; otherwise reported as manual) |
| KeyCRM has a TTN and is 8/9/10/12 while EVA is 11 | EVA → 12 with that TTN (only with push enabled) |
| Same TTN in KeyCRM and EVA (pasted by hand) | Matched; a different TTN is reviewed |
| KeyCRM 20 (Paid) or 4 | No EVA change: only a manager confirmation confirms stock |
| EVA 9/10 while KeyCRM is 1/2/4/20, or 8/9 with a TTN not yet handed over (`shipping_status` invoice) | KeyCRM → 19; KeyCRM automation prompts deleting the TTN |
| EVA 9/10 after handover/dispatch, KeyCRM 19 while EVA is active, TTN mismatch, unknown EVA code | Manual review |
| EVA 1 for 20 h or more | Review warning (24 h deadline) |
| Carrier `cash_received` (legacy `cash_recived`), or delivered TTN with verified payment control equal to the single full unpaid COD payment | Existing KeyCRM payment → paid; stage unchanged |

- KeyCRM 19 carries no EVA cancellation reason; cancel on EVA manually with the correct reason.
- Delivery stages 10/12/19 in KeyCRM come from the existing carrier synchronizer and KeyCRM delivery rules.
- The store accepts cash on delivery only; NovaPay pays the seller directly. LiqPay orders and deliveries other than a Nova Poshta
  branch or parcel locker (courier, Ukrposhta, Meest) are not imported and appear for manual handling.
- Owner clarification 2026-11-12: new KeyCRM order lines use the published Ukrainian WooCommerce sellable name matched by exact SKU. Both the active KeyCRM offer and Ukrainian WooCommerce match must be unique; missing, ambiguous or nonlocalized names block import. English KeyCRM catalog names remain unchanged. Existing orders are not renamed.
- On 2026-11-27, the KeyCRM audit recorded SMS triggers 11/12 and TTN trigger 22 for an EVA source 9 backfill. Do not rely on older source-filter notes to suppress these actions.

Production: push enabled by the owner on 2026-10-21 (first push: EVA 8-083147915 → 12 with TTN). Push to EVA is off by default (`maruderm_eva_order_sync_push_enabled`): managers create the TTN in KeyCRM and
paste it into the EVA cabinet themselves. The synchronizer then only imports orders, mirrors EVA cancellations,
warns about the 24 h deadline and records COD receipts in KeyCRM.

TTNs are created, and deleted on cancellation, only inside KeyCRM by its automations (owner decision 2026-10-20);
this plugin never creates or deletes shipments through the Nova Poshta API.

Payment confirmation additionally reads Nova Poshta `TrackingDocument/getStatusDocuments` using the existing
`wcus_nova_post_api_key` option. For payment control, KeyCRM's final delivery state is `delivered`, without a later
cash-received event. The shared `Maruderm_NovaPay_COD_Receipt` helper verifies the exact TTN, carrier code 9 and
positive `AfterpaymentOnGoodsCost` equal to the order total, again before the payment write. Ordinary delivered COD,
other carriers, mismatched amounts, stale history and unavailable evidence never imply payment. This is a tracking
read, not shipment creation. No fiscal endpoint or fiscalization action is called.

Reference: https://help.keycrm.app/uk/process-automation-api-and-more/examples-of-creating-triggers-for-automation

Operational lesson (2026-10-26): inspect current KeyCRM fiscal triggers before payment repairs; the September
no-register audit is historical. The live COD fiscal trigger listens to order completion, while Kasta/Rozetka
fiscal triggers listen to payment changes. Verify their source filters. In automation rows the first unlabeled
button copies the trigger; the pencil edits it. An accidentally created disabled copy was disclosed for owner cleanup.

## Operation

MU-plugin `maruderm-eva-order-sync.php`, priority 25 on the five-minute `maruderm_keycrm_sync_new_ttn_statuses`
host hook. Disabled until `maruderm_eva_order_sync_enabled` is true; `maruderm_eva_order_sync_since` (ISO-8601 UTC)
is required. Links live in `maruderm_eva_order_sync_links`; state, retries and review rows in
`maruderm_eva_order_sync_state` (Ukrainian admin notice); log source `maruderm-eva-order-sync`.

Existing-order updates re-read both systems, abort when the decision changes, and are read back. Writes are never
retried in the same run. Failed imports are retried next run, and a lost link is recovered by `source_uuid` without duplicates.
Before a fresh order POST, the importer re-reads that exact EVA order after resolving its SKUs. It rechecks status and
tracking and compares the mapped create payload; irrelevant provider metadata or object property order does not block intake.
The importer does not
create a late order and patch tracking afterward: KeyCRM can fire its New-order SMS before any follow-up write.
A hold records only the EVA ID and reason in existing WordPress sync state; it does not create a label, send
an SMS, or replay payment on unlinked orders. Up to five unlinked holds are rechecked in rotation after normal
intake and retries, so a later exact KeyCRM match does not depend on another EVA update or block fresh orders.
Provider changes between the final read and POST cannot be made
atomic by the WordPress integration.

### Discovery completeness and interrupted collection

The importer keeps a committed `eva_cursor` separately from the `collection_pending` ID map and
`discovery_progress` diagnostic record. The observed EVA envelope uses `data` and `pagination.count`;
missing/malformed counts or rows, changed counts, duplicate IDs, short pages before the reported total,
later listing interruptions, budget exhaustion, or data beyond the ten-page cap are explicitly incomplete.
Each absolute `updated` instant must be within the requested `updated_from` lower bound and the collecting
process's response-receipt time (including fractional seconds). No undocumented clock-skew tolerance or
timezone assumption is applied; a future or earlier-than-requested value blocks discovery and leaves the
committed watermark unchanged.
The diagnostic offset is **not** a resume token: stable ordering, fixed snapshots and an authoritative
continuation contract have not been established. On incomplete discovery the importer retains validated
IDs, keeps the old watermark, and performs no order import/reconciliation actions. Do not reset or
manually advance the cursor, widen the overlap as a supposed guarantee, or blindly resume offsets.
An overflowing window therefore remains blocked pending a separately validated provider pagination contract.

On a later complete listing, retained IDs are processed even if absent from that listing. All fresh/retry
IDs are persisted and read back before any downstream action. Interrupted or exhausted intake leaves
unattempted IDs pending and failed attempts in the retry map; the watermark does not advance until
complete discovery and queue handling have succeeded (or attempted failures are durably recorded).
A failed link save leaves the pending state and old cursor available for exact source_uuid lookup, not
another blind create. The local state does not claim atomicity with an external provider POST. Existing
post-create line/time verification and provider stable-order semantics require separate evidence.

The report flags `discovery_incomplete` and `queue_incomplete`; neither may be marked a clean run or
completed observer attempt. The operator notice shows a blocked discovery and aggregate pending count;
historical verified timestamps retain their previous value. These safety controls were evaluated against
offline fake clients, not a new production order or a live 1,001-row listing.

### Post-create verification and unresolved review

The offline KeyCRM OpenAPI 1.2.0 reference documents exact `source_id`/`source_uuid` filters,
paginated order lists, product line `sku`, `name`, `price`, `quantity`, and UTC `ordered_at`.
The existing integration uses the `data`/ `last_page` list and `grand_total` response fields.
An exact unique UUID lookup accepts only a complete single page with zero or one exact identity
and valid positive IDs; multiple pages, contradictory metadata, unrelated or malformed rows are
not proof of absence. The actual live response shape remains to be independently verified before
release; missing fields are never synthesized.

Before POST the importer persists and reads back the original submitted, sanitized evidence in
`creation_reviews`: source and UUID, exact UTC instant, exact line multiset (SKU, name, whole quantity,
unit price in UAH minor units), total minor units and first-observed time. No buyer name, phone,
email or address is retained here. Linked and direct SKUs must agree when both exist. Numeric
values are accepted only when they represent exact whole units or exact cents, not rounded
sub-cent/fractional values. UTC bare timestamps and explicitly UTC second-precision timestamps
are compared without timezone guessing. Unknown or missing values are unresolved. Monetary
comparison uses the submitted source amounts, not a conversion, payout or payment-status claim.

The returned positive CRM ID is pinned when available; subsequent lookup must identify the same
source/UUID/ID. The exact detail readback must match the original submitted evidence, not a remapped
later EVA order. An uncertain POST, missing lookup, mismatch, or response error retains a durable
read-only review. An empty lookup after a possible POST never permits a blind second POST. The
review has an independent bounded recheck queue, not dependent on another EVA update; it stays
visible as an aggregate hold and prevents a clean result. Once exact readback is confirmed, the
link must be durably recorded before clearing the original review. Unresolved source IDs and
known CRM IDs are excluded from reconciliation, adoption and subsequent status/payment writes;
manual adoption and UUID-less manual-link reconciliation are also blocked when a create review
has unknown CRM identity and the manual record cannot be distinguished. A source-wide manual
candidate cache is only matching evidence, not current ownership: each adoption rechecks current
links and known creation-review reservations. A candidate already claimed by another EVA ID
remains visible as a collision instead of being filtered into permission to create. The competing
source and any existing link to the conflicting record are held for exact evidence; neither a
second adoption nor a blind create is permitted. Distinct unclaimed manual matches still adopt. A create attempt invalidates the cached listing because an unresolved UUID-less record
may have appeared after the previous read. Verify actual provider visibility and completeness
of the bounded source-wide manual search separately before rollout; this guard does not prove a
concurrent or not-yet-visible remote record cannot exist. Complete discovery can still advance independently
because the unresolved ID is durably owned by its separate review queue.

### Final dispatch and ownership guard

Write runs acquire an owner-specific, 240-second option-row lease by exclusive insert
under the unique option name. WordPress add_option is not used for acquisition:
its duplicate-key update can replace a competing writer. Lease release and stale
takeover compare the exact serialized bytes. Only stale takeover has the atomic
DB-clock expiry predicate (UNIX_TIMESTAMP() >= recorded expiry), so a faster PHP
clock cannot remove a still-valid DB lease. New lease expiry derives from DB time;
owner-only release uses the exact acquired token. The owner is verified against
the actual DB row and DB clock, not object-cache reads. Preview does not mutate
the lease. The scheduler catches storage/preflight failure, records an error in
the WooCommerce log, and returns without changing state if no lease was acquired.
State-reporting or release errors are separately contained so other callbacks on
the shared cron hook continue; a failed release remains subject to DB-clock expiry.

The 170-second run budget uses wall and monotonic clocks, with a 20-second reserve
for the configured HTTP timeout and lease expiry. The importer checks before
recording creation intent, after verified intent persistence, and again in the client
immediately before HTTP dispatch (after rate limiting and request construction).
The callback checks reconciliation status and payment writes too. An expired
deadline before intent leaves durable retry ownership; after intent, a stopped
dispatch retains the original review and never blindly POSTs on later absence.

### Draft lease-fenced persistence (real DB validation still required)

A PHP ownership precheck followed by update_option is unsafe if the old process
pauses before writing and a successor acquires the lease in between.
The candidate replaces state and link saves with a single conditional
INSERT ... SELECT ... FOR UPDATE ... ON DUPLICATE KEY UPDATE statement. It selects
the exact binary serialized lease row, requires its DB-clock expiry to be in the
future, and intends to lock the lease row through completion of the state upsert.
It never falls back to update_option. Direct DB reads verify state/link content;
only their option keys and WordPress's alloptions/notoptions caches are invalidated.
An SQL failure or missing/changed lease aborts the old writer.

Fail-closed prerequisites are an InnoDB options table, a one-column unique
option_name index, autocommit enabled, and a proven inactive session transaction.
The candidate deliberately rejects an unknown explicit-transaction status
(@@session.in_transaction unsupported, NULL or nonzero). Autocommit alone would
not prove a durable commit if WordPress is inside an explicit transaction. A
separate verified session-status method is required for engines without that
capability. DB and PHP clock behavior must be validated together.

The PHP fixture models the exact review interleaving (former writer pauses after
the precheck; successor acquires lease and commits newer state/links; former
statement resumes), stale cache and statement failure, PHP/DB clock skew and
expiry boundary, and shared cron callback failure containment. It proves the expected
control flow, **not** InnoDB locking/isolation semantics. The disposable private
Unix-socket MySQL initialization was blocked by host permission (errno 13);
no real SQL engine test ran. Before release run these acceptance tests against a
fresh synthetic schema on the same engine/version/isolation used in staging:

1. Validate the exact SQL syntax, unique index, DB clock, autocommit and explicit
   transaction-state capability. Unknown capability must reject write work.
2. On independent connections, pause former writer after PHP precheck, expire/
   replace lease and commit successor's intent/link rows, then resume former's
   exact statement. It must affect zero rows and preserve both newer rows
   byte-for-byte. No fallback ordinary option update may occur.
3. Hold target state row on connection A; start fenced insert/update on B, wait
   for confirmed lock contention, then attempt lease replacement from C. Verify
   C cannot replace lease after B has selected/locked it until B commits/rolls back;
   after takeover, B must not overwrite successor state. Repeat under deployed
   isolation settings for both existing and absent state/link rows.
4. Induce a statement error/rollback and DB reconnect during persistence: prior
   durable state must survive, no transport call, safe retry or original review.
   Verify primary-consistent authoritative readback and eviction of the scoped
   option cache keys under the host's actual persistent-cache configuration.

This is not an atomic distributed transaction. Even with verified local SQL,
process suspension between the last DB check and external HTTP dispatch,
provider-side fencing/idempotency and whether the HTTP timeout bounds remote
completion remain unresolved. Never infer that an unobserved remote action
did not occur. A persisted original intent requires verified readback or
explicit operator resolution.

### Remaining release blockers

This candidate does not prove historical imports or source mapping are correct: original evidence
describes the submitted payload, and older links/attempts may lack this evidence. Do not recreate
expectation from changed source data or retrospectively adjust their payment or time. Verify
documented actual KeyCRM lookup/readback fields and currency semantics against authorized sanitized
read-only evidence before rollout, including any source mapping anomalies. The initial native
KeyCRM New-order automations may fire on a POST even if subsequent verification fails; this
review does not prevent or undo that initial effect. The new deadline/lease guards and
mocked fenced-statement cases require independent review and real database/staging
checks above before release. Stable EVA provider continuation remains unverified and overflowing discovery blocks.
No live rollout, historical replay or order/payment/shipment actions are authorized by an offline test result.

The existing WooCommerce Orders admin notice (capability `manage_woocommerce`) shows the local count of
open import holds, the oldest hold age when known, the count of retries not already counted as holds, and the last
successfully completed scheduler check in UTC. That timestamp is not proof of full provider or queue coverage.
Before a verified check, missing data is unknown, not zero. Older holds
without their first-observed timestamp have unknown age until resolved; the health display never retries or
changes an order. The existing order-specific review warnings remain in the same protected notice.

For offline evaluation, `observerSummary()` provides the same sanitized aggregates and the last completed
attempt timestamp, which can advance even when the attempt reported errors. The pure
`Maruderm_Eva_Hold_Observer::evaluate()` accepts that snapshot, the caller's previous returned state, and the
current UNIX time. It classifies 30-minute holds, retry-only work across three distinct sampled completed checks,
and observer evidence older than 15 minutes. Samples are not proof that every intervening scheduler run was seen.
Partial or malformed reports do not count as completed samples. It emits each incident/recovery transition once per episode while
the caller carries state forward. Missing or stale data never clears an incident, and a different hold cannot
be identified from counts alone. There is no runtime hook, stored observer state, external message, or retry added.

Read-only preview (no writes, nothing persisted except the EVA token cache):

```sh
wp eva-orders preview
```

Validation: `php scripts/test-eva-order-sync.php` and `php scripts/test-novapay-cod-receipt.php` (offline),
plus `php scripts/test-rozetka-status-sync.php`.
