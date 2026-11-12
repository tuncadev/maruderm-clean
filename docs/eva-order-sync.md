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
| New EVA order created on/after the start date | Create KeyCRM order (source 9, `source_uuid` = EVA ID), stage New |
| Matching hand-entered source 9 order exists (same TTN, else phone + SKU quantities + total) | Adopt: link locally, no KeyCRM write |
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
- SMS triggers 11/12 are scoped to sources 2/3/7 and do not fire for source 9.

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

Every write re-reads both systems, aborts on any change, and is read back. Writes are never retried in the same
run; failed imports are retried next run, and a lost link is recovered by `source_uuid` without duplicates.

Read-only preview (no writes, nothing persisted except the EVA token cache):

```sh
wp eva-orders preview
```

Validation: `php scripts/test-eva-order-sync.php` and `php scripts/test-novapay-cod-receipt.php` (offline),
plus `php scripts/test-rozetka-status-sync.php`.
