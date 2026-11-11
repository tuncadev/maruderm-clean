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

## Duplicate prevention and failures

The scheduler has an atomic lock. Before creating, it re-reads CRM and Marketplace order state, recipient
restrictions, sender settings and the shipment list. It persists an attempt BEFORE the non-idempotent POST.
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
