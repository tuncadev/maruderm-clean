# Shipment status rules

Workspace: https://hzlglobal2026.keycrm.app/

## Active KeyCRM delivery rules

Configured in Settings > Deliveries > Status switching rules on 2026-09-07.

| Shipment event | KeyCRM order status |
| --- | --- |
| Invoice created | 8: TTN created |
| In transit | 10: departing |
| Awaiting collection | 10: departing |
| Delivered | 12: completed |
| Delivered, COD transfer pending | 12: completed |
| Delivered, COD received | 12: completed |
| Returned to sender | 19: canceled |
| Return in progress, delivery error/refusal, disposal, unknown | Preserve order status; review manually |

These are shipment/order rules, not payment, refund, or fiscal-receipt rules. The synchronizer sends only status_id to KeyCRM. Do not infer a cancellation reason or refund from a generic delivery error.

## Production fallback and website

- Class: Maruderm_KeyCRM_TTN_Status_Synchronizer in wp-content/mu-plugins/maruderm-transactional-emails/class-keycrm-ttn-status-synchronizer.php.
- Hook: maruderm_keycrm_sync_new_ttn_statuses. The hosting cron runs it every five minutes; GitHub Actions is an additional runner, not the sole scheduler.
- Re-evaluates existing TTNs, not only new tracking numbers. Uses normalized shipping history, an atomic option lock, request pacing, fresh reads before writes, and readback verification.
- Preserves completed/canceled CRM orders and native/custom terminal WooCommerce statuses. Does not regress an order from departing to invoice created.
- Read-only preview: wp eval 'echo wp_json_encode((new Maruderm_KeyCRM_TTN_Status_Synchronizer())->preview());'
- Site source ID is 2. Reconciliation requires numeric source_uuid and an exact stored _keycrm_order_id match. Marketplace order IDs must never be treated as website IDs.
- Website reconciliation reuses the existing authenticated KeyCRM status handler and configurable mappings. A repeated event is ignored only if the actual WooCommerce status still matches.
- Existing site terminal mappings are keycrm-12 (Completed, fallback completed) and keycrm-19 (Cancelled, fallback cancelled). Preserve these configured labels/slugs.
- Logs: WooCommerce sources maruderm-keycrm-ttn-status-sync and maruderm-keycrm-status-webhook.
- Never export a local database into production. Apply any required targeted configuration changes over SSH or manually.

## Rozetka: source 7 and split ownership

Live source 7 was verified on 2026-09-23. The September 7 connection failure is historical.
KeyCRM controls preparation; Rozetka controls delivery, completion, and cancellation.
See [the complete policy and all 86 IDs](rozetka-status-sync.md).

The native source uses explicit early-stage mappings only. Delivery/terminal groups
have no outbound mapping, preventing echo writes and fabricated cancellation reasons.
Tracking transmission is limited to stages 8 and 9. Existing TTNs are preserved.
The dedicated reconciler uses the existing five-minute host hook, fresh identity/status
reads, source7 scoping, terminal-conflict protection and status-only KeyCRM updates.
The generic carrier reconciler skips source7 when the dedicated reconciler is enabled.

Run `php scripts/test-rozetka-status-sync.php` before release. Enable only after
source mappings and project credentials are verified. No database synchronization.

References:
- https://help.keycrm.app/uk/integrations-with-delivery-services/automatic-change-of-order-status-with-delivery-status
- https://help.keycrm.app/uk/getting-orders-and-goods-from-marketplaces/adding-rozetka-to-sources
- https://help.keycrm.app/en/getting-orders-and-goods-from-marketplaces/nalashtuvannia-pravil-pieriemikannia-statusiv-dlia-rozetka-v-key-crm

Validation on 2026-09-07: KeyCRM order 5 is completed (12); linked website order 6611 is Completed (keycrm-12). Canceled orders remained unchanged. Lifecycle, replay, identity, concurrent-cancellation, lock, and custom-terminal safeguards passed isolated tests. Native delivery configuration backup is retained in .agents/backups/shipment-rules-before-20260907.json.

## Bidirectional website order-stage synchronization

The `Maruderm_KeyCRM_Order_Status_Sync` adapter adds WooCommerce-to-KeyCRM order-stage writes. It inverts each explicitly included custom mapping: New1, Confirmed2, Waiting for Prepayment4, TTN Created8, Ready to Send9, Departing10, Completed12, Cancelled19, Paid20. Native aliases are pending→1, processing→1, on-hold→4, completed→12, cancelled→19; `maruderm_keycrm_native_status_map` can override explicit aliases. Processing means the checkout was accepted, including unpaid COD; it does not confirm customer details. Stage2 requires the explicit `confirmed` status. Failed and Refunded have no exact CRM stage: preserve and flag them for mapping review. Drafts are not CRM workflow stages.

Only `status_id` is sent for order-stage updates. The vendor payment-update-on-status callback and the custom payment status-change callback are removed; actual `woocommerce_payment_complete` handling remains. KeyCRM's own cancellation/automation may update its payment entry; a status API call is not a charge/refund operation. Do not promise unchanged payment metadata merely because no payment endpoint was called.

Outbound intent is stored in `_maruderm_keycrm_pending_status`; network/mapping failures add `_maruderm_keycrm_status_sync_error` and a deduplicated internal order note. The existing `maruderm_keycrm_sync_new_ttn_statuses` five-minute scheduler retries mapped pending statuses before shipment reconciliation, with bounded work and request pacing. Review unmapped statuses manually rather than cycling them through automatic retries.

Both directions require exact website source2 + source_uuid + stored CRM ID. Per-order atomic option locks and runtime incoming-event guards prevent echoes. Incoming API lookup failures preserve Woo state; never guess from webhook status_group_id. A pending local change cannot be overwritten by a stale CRM event. Terminal Woo states cannot be overwritten automatically, and active Woo states cannot reopen terminal CRM orders. Conflicts require explicit reconciliation. Equivalent native/custom terminal aliases remain equivalent without unnecessary status transitions.

Validation: `php scripts/test-bidirectional-status.php`. Cover all nine configured stages both directions, native aliases, API failures/retry, identity/terminal protection, pending-local priority, a concurrent newer change, lock ownership and payment callback isolation. Production end-to-end stage cycling must not use real paid/completed orders as test fixtures.

Payment confirmation requires a recorded WooCommerce `date_paid` as well as paid-state eligibility. Never use `is_paid()` alone: native Processing includes unpaid COD orders. An earlier unpaid status callback must not suppress a later payment-complete event in the same request. Validate with `php scripts/test-cod-payment-sync.php`. Website `cod` maps to KeyCRM payment method6 (Наложенный платеж), not method1 (Cash). Correcting payment bookkeeping does not modify an existing TTN's collection amount; verify that separately in the carrier dashboard.

## Recorded payment advances early stages to Paid

On `woocommerce_payment_complete` (priority 30, after payment-record synchronization),
linked orders with a recorded `date_paid` and paid-state eligibility advance from
New, Confirmed, Waiting for Prepayment, or their native aliases to configured
KeyCRM stage 20 / WooCommerce `keycrm-20`. The existing outbound adapter performs
identity validation, status-only writes, and retry bookkeeping. No payment is
created by this stage transition. Processing without recorded payment remains
New, which preserves unpaid COD behavior without asserting confirmed details.

TTN Created, Ready to Send, Departing, Paid, and terminal stages remain unchanged
on payment confirmation. Repeated payment callbacks do not repeat the transition.
Validate with `php scripts/test-bidirectional-status.php` and
`php scripts/test-cod-payment-sync.php`.

## COD receipt reconciliation

`keycrm-cod-payment-sync.php` runs at priority 30 on the existing five-minute
host hook. It paginates website source2 orders, including completed orders,
and checks exact Woo/CRM identity, COD method, UAH totals and the single existing
full payment. Split, missing, canceled, mismatched or partial payments require review.
Explicit carrier `cash_received` history (including legacy `cash_recived`) matching the current TTN, or a CRM
payment already marked `paid`, confirms payment automatically. For NovaPay payment control, delivered history
can also confirm payment after a fresh Nova Poshta tracking read verifies that exact TTN, code 9 and a positive
`AfterpaymentOnGoodsCost` equal to the full order/payment total. The shared `Maruderm_NovaPay_COD_Receipt`
helper uses the existing `wcus_nova_post_api_key` option. Delivery alone, missing credentials, an amount mismatch
and COD-transfer-pending shipments never assert payment. Carrier evidence is checked again before writing.

The existing payment is updated and read back before recording Woo `date_paid`.
Fulfillment stage, stock and transaction IDs are preserved. Shared per-order locks,
fresh reads and idempotent retries recover API failures without creating payments.
The batch cursor is `maruderm_keycrm_cod_payment_sync_state`; warnings use
`maruderm-keycrm-cod-payment-sync`. Explicitly owner-confirmed completed-order repairs
can use `reconcileOrder($wooId, true)` via targeted WP-CLI after a before-state backup.
The scheduler never supplies that override. No refund, receipt or TTN is created.

Validate with `php scripts/test-cod-payment-reconciliation.php` and `php scripts/test-novapay-cod-receipt.php`.

## Order acceptance and SMS rules

Live settings corrected on 2026-10-12. Website native Processing maps to New1;
only explicit Confirmed2 asserts checked customer details. Payment confirmation
still advances eligible early stages to Paid20. Existing orders are not restaged.

KeyCRM triggers 11 and 12 use the active TurboSMS channel4, and both are limited
to website2, Prom3 and Rozetka7. Trigger11 uses New1 only, template3 and the
absence of guard tag1 (`SMS: прийняття — оброблено`). Trigger12 uses ReadyToSend9
only, requires `shipping.tracking_code` to be present, uses template4 and the
absence of guard tag2 (`SMS: готовність до відправлення — оброблено`). Its existing
template says the parcel is ready to ship, so TTNCreated8 alone must not send it.
Both triggers dispatch the message and add their respective guard tag. These
tags suppress subsequent ordinary stage re-entry; they record automation
processing, not a carrier/SMS delivery receipt. Investigate failed messages in
KeyCRM/TurboSMS before removing a guard tag for a deliberate retry. Native
multiple-action triggers do not provide a verified cross-service atomic
exactly-once delivery guarantee. Do not backfill messages or cycle customer
orders to test this configuration.

Website status trigger1 posts to the WordPress backend at
`https://wp.maruderm.com.ua/wp-json/keycrm/v1/webhook`, with its existing secret.
Both event selection and status conditions include 1/2/4/8/9/10/12/19/20 and
remain scoped to source2. Storefront domains must never be webhook receivers.
Never put the secret-bearing URL in documentation or logs.

Rozetka source7 has explicit mappings 1→26, 2→2, 4→55, 20→2, 8→2 and 9→3;
all group defaults and delivery/terminal outbound mappings are empty. TTN
transmission is enabled only at 8/9. Source3's existing Prom mappings remain
unchanged. Read-back verification must compare effective mappings: KeyCRM may
omit groups whose only value is an empty default.

Native configuration reference:
https://help.keycrm.app/uk/process-automation-api-and-more/avutomation-in-keycrm

## Manual «Оплачено» records the payment

Owner request 2026-10-21: a manager who receives a bank transfer sets the Woo order to «Оплачено» (`keycrm-20`).
`keycrm-order-payment-sync.php` treats `keycrm-20` as a paid status, records `date_paid` if missing, and marks the
existing KeyCRM payment paid directly from the `woocommerce_order_status_keycrm-20` hook. This is the only
stage that writes a payment; the general status-change payment callback stays removed (see above). KeyCRM's «ТТН авто: оплата отримана» triggers then create the TTN after 10 minutes.
Validate with `php scripts/test-cod-payment-sync.php`.

## Unpaid payment kept in step with WooCommerce

`keycrm-payment-details-sync.php` (owner request 2026-10-21): woo-keycrm creates the KeyCRM payment on the first
checkout attempt and never updates it, so a buyer switching from card to bank transfer left KeyCRM on the card.
After checkout, admin edits and status changes, a linked website order whose single active KeyCRM payment is unpaid
and differs in method or amount gets a new unpaid payment (current method and total) and the old one is set
`canceled`. Nothing is deleted; paid, split and missing payments are never touched; cancelled/refunded/failed
orders, and any order past pending/on-hold/processing/New/Confirmed/awaiting payment, are skipped. KeyCRM's public API ignores `payment_method_id` on payment update, hence the replacement.
All payment readers (payment sync, COD reconciliation, EVA, notification e-mail) ignore cancelled payments.
Validate with `php scripts/test-keycrm-payment-details-sync.php` plus the payment and COD suites.
