# Staff review and manager-authored wholesale quotes (W11)

Backend branch `feat/w11-manager-quotes`, based on accepted W01/W03/W05/W09
commit `885a3a9a5af2c23eb4cedc414d810bb59daa308a`. The owner approved
**Draft → Sent**, with revisions creating a new Draft and earlier Sent versions
retained. Source decision: ClickUp W11 comment `1500520000141424` and workspace
`tmp/wholesale-orchestration/w11-owner-decision.json`.

## Staff workflow

The WooCommerce submenu **Оптові запити та пропозиції / Оптовые запросы и
предложения** lists private submitted enquiries, with pagination and customer
company/contact context. Open an enquiry to see its immutable original product,
SKU, quantity and requested materials/consultation. Staff can enter each unit
price manually, choose the currency, add customer terms, an optional validity
date, customer-visible notes and a separate internal note.

A save appends a new Draft revision. It never changes the customer-visible offer.
A separate **Send saved draft** action appends a Sent snapshot of the exact saved
Draft; edits in an unsaved form are not sent. Every earlier revision remains in
the private document, including earlier Drafts and Sent offers. A stale form or
replayed action fails with conflict rather than replacing a manager's newer work.
After Send, another save creates a new Draft. Only explicit Send publishes that
revision to the customer's private quote read endpoint.

“Sent” means available in the approved customer's account API. W13 owns email or
other notifications; this implementation sends no external message. W12 owns the
customer frontend quote/history pages. No acceptance/decline/expiry transition,
order, payment, inventory reservation, shipment, CRM mutation or automatic price
calculation is introduced. Validity is manager-authored offer metadata and does
not cause an automatic status transition. Terms remain plain text; managers must
state any applicable commercial/tax/delivery conditions explicitly.

Prices are exact decimal strings with up to two input decimal places, stored with
two places. The technical input bound is 0–999999999.99 per unit. Currency is an
explicit three-letter uppercase code; it has no default. The original enquiry
identities and quantities are copied server-side, not accepted from a price form.
No pack rule, automatic tier, retail price, wholesale reference or margin is used.

The optional unpublished `wholesale_price` editor remains untouched and unused.
Its separate validation/publication dependency is still required before any
future internal-reference use; this card does not waive or satisfy that gate.
Core manual manager offers do not depend on that optional reference.

## Access and persistence

All staff listing, detail and mutations require the existing
`maruderm_review_wholesale` capability mapped to WooCommerce authority, retaining
existing role restrictions. POST actions additionally use enquiry-specific core
WordPress nonces. GET requests never mutate quote records. Staff authorization is
checked again under the existing per-customer database advisory lock. Sending
also requires the customer's freshly approved application under that same lock.
W11 adds the shared lock to the actual existing-application review and resubmission paths, with fresh permission/state checks and the existing whole-record CAS retained. Original enquiry ownership and
customer association cannot be changed by quote input.

Each enquiry has at most one `maruderm_quote` private post containing a complete
JSON document with all revisions. It is not a WooCommerce order and has no native
admin editor, REST or GraphQL serialization. Writes replace that single document;
no partial per-line fragments are saved. A successful save is acknowledged only
after reading back the matching complete document. A post-write hook/network
failure may leave a complete newer version persisted: refresh and inspect history
before retrying. Optimistic version checks prevent duplicate append on retries.
Storage errors, ambiguous containers and corrupt documents fail closed.

## Customer contract

`GET /maruderm-wholesale/v1/enquiries/{id}/quotes`

Existing wholesale no-store headers, namespace guard, native authentication and
fresh approved-account gate apply. The callback also checks approval and the
enquiry's authenticated customer ownership. Foreign and missing enquiries share
404; anonymous is 401 and revoked/unapproved is 403. There is no customer write
route and no arbitrary customer ID parameter.

The response is `{schemaVersion: 1, enquiryId, quotes: [...]}`. Each sent quote
contains only `version`, `status: "sent"`, `lines`, `currency`, `terms`,
`customerNote`, `validUntil`, `recordedAt`. Each line contains only `productId`,
`sku`, `name`, `quantity`, `unitPrice`. `quotes` is empty before the first send.
Drafts, internal notes, staff identity and the internal container/customer IDs are
excluded. Sent versions remain ordered oldest first, including earlier offers
while a later draft is being prepared. Frontends should identify a sent offer by
its enquiry ID plus version and must not treat version numbers as contiguous
sent-only indexes.

Local staff preview uses the existing authenticated backend admin session at
`https://maruderm.dev/wp-admin/admin.php?page=maruderm-wholesale-enquiries`.
No customer records were created to populate that page. Owner visual acceptance
covers both languages, list/detail layout, form/error feedback and version history.

## Validation

The required theme build passed with its reference synchronization/integrity
pipeline intact and no generated tracked changes. Focused offline W11 checks
cover authorization, exact prices, enquiry linkage, save/send separation, stale
writes, revoked approval, customer ownership, nested privacy, revisions, lock and
storage failures, uncertain-write reconciliation, real ApplicationStore review interleaving and absence of retail side
effects. The existing W09 enquiry integrity suite was rerun because its repository
received new staff-only readers. PHP syntax checks cover touched/new PHP files.
No agent browser, visual, broad or production checks were performed.

The standing WholeSale-loop instruction authorizes independent review and
workflow acceptance after PASS; it does not assert manual owner inspection.
This local implementation grants no push, main merge, publication, deployment,
price population or database synchronization authority.
