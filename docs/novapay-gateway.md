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

NovaPay issues fiscal receipts for these payments; Checkbox is not used for them.

Production rollout: activate the plugin, add the variables and key file on the
server, then map `novapay-gateway` to a KeyCRM payment method in woo-keycrm.
