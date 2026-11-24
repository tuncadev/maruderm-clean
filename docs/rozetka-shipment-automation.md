# Rozetka Marketplace shipment automation

Owner authorized the separate automation on **2026-10-27**, overriding the former requirement that every
TTN must be created by native KeyCRM automation. Nova Poshta remains native; this module handles only
KeyCRM **source 7**, integrated Marketplace **delivery service 4**, and the corresponding Rozetka order.

## Contract and operation

`maruderm-rozetka-shipments.php` runs at priority 15 on the existing five-minute
`maruderm_keycrm_sync_new_ttn_statuses` hook. It is off until `maruderm_rozetka_shipments_enabled` is true.
`ENV=local` blocks external traffic and the scheduled writer. No separate scheduler or credentials are added.

Read-only preview: `wp rozetka-shipments preview`. Runtime checkpoint, review rows and creation attempts:
`wp option get maruderm_rozetka_shipments_state --format=json`. Never clear an uncertain attempt to retry
without checking both systems and the Marketplace shipment list first.

The official seller API documents these routes under `/apidoc/#api-Octopus`:

- GET `/delivery-rozetka/settings`: existing seller sender and insurance defaults.
- GET `/delivery-rozetka/get-user-info/{orderId}`: actual recipient, branch limits and COD eligibility.
- GET `/delivery-rozetka/ttn-list?order_id=...`: duplicate detection and recovery.
- POST `/delivery-rozetka/create-order-ttn`: one documented creation attempt.
- GET `/orders/{id}?expand=delivery,payment_type,payment_status,status_payment,purchases,item_details`: fresh identity,
  stage, tracking, payment and SKU quantities.

The client permits only these delivery routes, never arbitrary Marketplace mutations. Seller `sender` payer
and one parcel are the API's documented contract. Carrier 1 here means the seller account's Marketplace
ROZETKA carrier, not a change to the separate KeyCRM Rozetka Delivery service.

## Eligibility and quantities

Orders must be at least ten minutes old and in an early CRM stage (1/2/4/20/8/9), with no opt-out tag 3 or
manual-packing tag 7. The marketplace must be in confirmed/assembling stage 2 and have a branch delivery,
not fulfillment. Missing/unknown item dimensions, weights, SKU identity, fractional quantities, oversized
packing, partial/multiple payments and a conflicting manual box tag require review.

Both systems must agree on order identity, goods amount and SKU quantities. Rozetka's `cost_with_discount`
includes its delivery fee: it must equal the CRM total plus the explicit nonnegative `delivery.cost`.
The recipient's `amount` and the single full UAH payment must equal the CRM goods total. Missing or invalid
amounts require review; delivery is never assumed to be free. For order 46, this means **615 + 49 = 664 UAH**.
COD and declared insurance value cover the goods only, excluding the Rozetka delivery fee.
Exactly one uncanceled full UAH payment
is supported. Paid requires both CRM and Rozetka payment confirmation; it creates no COD. Unpaid COD requires
CRM method 6/13, explicit Rozetka `payment_type=cash`, no paid marketplace state and branch COD support.
The complete unpaid amount is used; unknown or mixed payment cases fail closed.

## Weight units and boxes

The official `RozetkaDeliveryParams.weight` is **kilograms**; dimensions are centimetres. Previous Nova Poshta
tracking reads for CRM 40/39/38 returned DocumentWeight **0.41/0.96/2** kg. The seller account also stores a 0.3 kg
default parcel. These confirm that multiplying catalog values by 1000 would be incorrect.

Weight is the sum of the stored catalog offer weights times quantity, with the provider's 0.1 kg minimum.
No unverified packaging allowance is invented. The existing box policy selects dimensions; a manager's
explicit small/big tag is honored only if all products fit. For order 41, the result is **0.46 kg**, **25 × 17 × 9 cm**.
Recipient branch weight, volumetric weight, side-length and declared-value limits are enforced before creation.

## Optional automatic packing confirmation

Automatic confirmation is independently **off by default**. It requires the shipment job enabled,
`maruderm_rozetka_auto_confirm_enabled=1` and an explicit positive Unix UTC activation cutoff
`maruderm_rozetka_auto_confirm_from_epoch`. A missing/invalid/future cutoff does not authorize writes.
Set the cutoff no earlier than the approved start; orders created before it remain manual. Do not backdate
it to process an existing order. Turning the confirmation option off leaves the existing shipment job intact.

The only automatic step is KeyCRM **New 1 → Packing/confirmed 2**, for source 7/service 4, when Rozetka is
actually at **manager processing 26** and the Seller API's `expand=status_available` lists the 26→2 edge
(`parent_id=26`, `child_id=2`). The existing native status mapping carries that change to Rozetka.
The confirmation gate applies the same identity, amounts, single full payment, box, branch and tracking
preflight as shipment creation. Unpaid COD stays unpaid and requires the existing strict COD checks. Online
confirmation requires a paid result on both systems and an exact reviewed payment-type/CRM-method pair: Seller
`card` with active KeyCRM card method 2, 10 or 12; `apple_pay` with 11; or `google_pay` with 14.
Direct bank transfer, installments, unknown/slugs mismatched to these methods and uncertain/split payments
need manual review. No order payment,
fulfillment or delivery field is written by confirmation.

It re-reads both systems, verifies the marketplace shipment list is empty, acquires a durable, non-autoloaded reservation keyed
by marketplace order ID using WordPress's unique option-name index, persists an audit record under
`confirmation_attempts` and sends only `status_id=2` to KeyCRM. The reservation prevents a second writer
if the scheduler lease expires or the audit record is missing. An ambiguous
write is never automatically retried. A later pass can create a TTN only after a fresh Marketplace read
independently returns **status 2**. If the native mapping does not propagate, inspect both systems and the
attempt record; do not clear it to replay. Slow delivery requests finish before the last marketplace and
CRM reads. KeyCRM exposes no documented conditional status write, so a human edit in the narrow window
between the last CRM read and status PUT cannot be ruled out; the reservation fences competing writers
in this job, not independent human edits. The existing read-only preview reports `would_confirm` only for
orders covered by the enabled option/cutoff and the current scanned page; it does not queue confirmation.
Before activation, verify the native status mapping and any status-2 automation cannot mark COD paid
or create a Nova Poshta label for service 4.

## Duplicate prevention and failures

The scheduler has an atomic lock. Before creating, it re-reads CRM and Marketplace order state, recipient
restrictions, sender settings and the shipment list. It acquires a separate durable per-order shipment-creation reservation (not the confirmation
reservation), then persists an attempt BEFORE the non-idempotent POST. A competing runner cannot repeat
the POST even when it has not observed the audit record or marketplace shipment yet.
No POST is retried, including on authentication errors, failed envelopes or timeouts. Subsequent runs only
recover an existing exact order-linked shipment; an unconfirmed result remains for manual review.

Existing tracking is never overwritten. The created shipment is verified from the Marketplace list and
fresh order before its tracking number is linked to CRM. The CRM update contains only shipping service 4 and
tracking code; payment, fiscal, product, stock and order-stage fields are not written. Existing native/dedicated
delivery lifecycle rules retain status ownership. Linking is verified through an independent CRM read.
Terminal/canceled orders and conflicting tracking require review. No shipment is automatically deleted.

## Validation

Run `php scripts/test-rozetka-shipments.php` and `php scripts/test-rozetka-status-sync.php`, plus the existing box,
EVA, bidirectional status and payment suites when shared dependencies change. Preview production with the
writer disabled, then enable only after the exact proposed order/weight/box/payment behavior is verified.
Production validation must read back both systems and repeat a preview to demonstrate no second creation.

Official schema: https://api-seller.rozetka.com.ua/apidoc/
