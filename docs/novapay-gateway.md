# NovaPay card gateway

NovaPay is a second online card method next to HUTKO (owner decision 2026-10-30).
The official plugin lives unmodified in `wp-content/plugins/novapay-gateway-plugin`
(gateway ID `novapay-gateway`); `wp-content/mu-plugins/maruderm-novapay-gateway.php`
supplies its settings.

Environment (`.env`, never the database):

- `NOVA_PAY_ENABLED`, `NOVA_PAY_TEST_MODE` (true/false; test mode uses NovaPay's sandbox API).
- `NOVA_PAY_MERCHANT_ID`.
- `NOVA_PAY_PUBLIC_KEY`: NovaPay's public key, used to verify their postbacks.
- `NOVA_PAY_SECRET_KEY`: the merchant private key that signs requests.
- Optional `NOVA_PAY_TITLE`, `NOVA_PAY_DESCRIPTION` (admin, email and KeyCRM title).

Each key is an inline PEM (quoted, may span several lines) or a path to a PEM file;
relative paths start at the WordPress root. Keep key files outside the web root.
The gateway is hidden until the merchant ID and both keys are present.

Fixed by the mu-plugin: payment type DIRECT (no hold). Order status stays pending
on session created/processing, becomes processing only on NovaPay `paid`, and
failed on expired/failed. Success returns to the Next.js
`/checkout/payment/success` via `woocommerce_get_return_url`
(`maruderm-headless-payment.php`); failures go to `/checkout/payment/declined`.
NovaPay posts status changes to `<site_url>/?wc-api=novapay-gateway`.

The plugin marks a paid session with `update_status('processing')` only, so
`class-payment-completion.php` fires `woocommerce_payment_complete` once per order
(guard meta `_maruderm_novapay_payment_completed`). Like HUTKO, the order then moves
to KeyCRM stage 20 Paid and the KeyCRM payment is marked paid, which starts the
prepaid TTN triggers.

KeyCRM: `novapay-gateway` maps to payment method 12 «Оплата карткою Visa/MasterCard»
(HUTKO uses 2), so automations can tell the two apart. NovaPay does not issue fiscal
receipts (owner 2026-10-30): KeyCRM/Checkbox fiscalizes website payments of method 12.
HUTKO issues its own receipts and must stay outside that automation.

Production rollout: activate the plugin, add the variables and key file on the
server, then map `novapay-gateway` to KeyCRM method 12 in woo-keycrm.
