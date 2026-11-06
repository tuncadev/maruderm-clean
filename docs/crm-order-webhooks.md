# Independent CRM order webhooks

`wp-content/mu-plugins/maruderm-crm-order-webhooks.php` loads isolated Config, Registrar, Command and Payload classes. Loading the MU-plugin registers a CLI command and an owned-payload filter: it does not create a webhook, call the CRM, save an option, alter a user or write an order.

## Read-only plan

```sh
wp maruderm-crm-webhooks plan --user-id=EXISTING_ORDER_READER_ID
```

Use an existing user with `read_private_shop_orders`. The plugin never creates a user, role, REST API key or permission. The source/destination pairs are fixed:

| WordPress source | CRM receiver |
| --- | --- |
| `https://maruderm.dev` | `https://crm.maruderm.local/api/v1/webhooks/woocommerce/orders` |
| `https://wp.maruderm.com.ua` | `https://crm.maruderm.com.ua/api/v1/webhooks/woocommerce/orders` |

Optional private WordPress `.env` configuration is `MARUDERM_CRM_WEBHOOK_URL` and `MARUDERM_CRM_WEBHOOK_USER_ID`. A delivery URL override must still match the approved environment/host/path. Credentials in URLs, query strings, fragments and cross-environment destinations are rejected.

The four native topics are `order.created`, `order.updated`, `order.deleted` and `order.restored`. One receiver handles all four; WooCommerce requires a separate native registration for each topic. The plan returns the exact destination, topics, existing webhook IDs, blockers and a `WPCRM-...` confirmation code. It contains no signing secret.

## Explicit activation

Code publication is not webhook activation. Before registration:

1. Deploy and configure the CRM receiver for that same environment. Confirm the CRM database target/schema independently. The local CRM migration is already applied; do not rerun it merely because WordPress code is published.
2. Obtain per-action approval for the signing credential, its purpose and its exact destinations. Keep local and production keys separate. Never commit a secret or pass it in command arguments. The CRM uses its private `WOOCOMMERCE_ORDER_WEBHOOK_SECRET`; the matching WordPress native webhook records hold their delivery secret.
3. Review the read-only plan and its exact confirmation code. Register only after all blockers are resolved. `register --confirm=WPCRM-... --user-id=...` accepts JSON with `secret` over stdin, or an explicitly approved private WordPress `MARUDERM_CRM_WEBHOOK_SECRET` environment value. No extra WordPress environment copy is required when stdin is used.

The receiver probe signs `{"id":0}` and requires its authenticated `422 / invalid_order` response. It cannot enqueue or mutate an order. An unavailable receiver, bad key, unexpected response, redirect or failed TLS check prevents any webhook write. Registration then creates paused native webhook records, verifies their ping and activates them. A failure leaves a sanitized receipt; read the plan before retrying. Existing matching active records are reused. Conflicting records or credentials are never overwritten automatically.

The plugin does not read/write CRM data directly. The CRM receiver verifies the raw-body HMAC and reads the canonical order with its existing Read key. An unsigned topic header alone never authorizes a CRM tombstone.

Only this integration's named order hooks have their native payload reduced to `id` and a random `event_id`. Customer fields and order metadata stay out of webhook delivery logs. The event identifier changes on later updates so raw-body deduplication does not discard subsequent changes to the same order. Other integrations' payloads remain unchanged.

## Current rollout constraints

- The production WordPress checkout is `/home/citymody/maruderm.com.ua/wp`, with home/site URL `https://wp.maruderm.com.ua`. Read-only preflight found it clean on `master` at `3c04c4ed91542eb7f66f5854b1e1c2b5c275394c`.
- Production CRM was still release `b4c6074d5942cc51f16ad721376e62b7df1f77ee`, without the new receiver or mirror migration files. Do not register an active production webhook against that release or infer a CRM deployment from a WordPress deployment.
- WordPress rejects the private local callback under its native URL-safety policy. This plugin does not add a local exception or disable validation. The existing two-minute local CRM polling remains the safe fallback. A public reachable receiver or a separately approved narrow local exception is needed for local webhook delivery.
- Publishing this MU-plugin does not generate a signing key or configure a production credential. A local-key instruction is not reused as approval for a different production key/destination.

## Database-free code deployment

The WordPress deployment workflow validates PHP and the offline safety suite before fast-forwarding the clean production `master` checkout. It checks existing `.git`/`.env` protections rather than changing permissions, refuses to overwrite host-local ignored files and retains the private-file HTTP checks. It does not run the historical sunscreen category migration, flush caches, rewrite `.htaccess`, bootstrap WordPress or register webhooks. Registration is a separately approved operator action.

Task branches can be pushed and reviewed. Production receives code from a merged pull request; a feature-branch push alone does not deploy. No direct upload or production branch switch is used to bypass that process.

## Offline validation

```sh
php scripts/test-crm-order-webhooks.php
php -l wp-content/mu-plugins/maruderm-crm-order-webhooks.php
```

The test suite uses in-memory stubs and a synthetic key only. It does not bootstrap WordPress, contact providers or connect to a database. Owner visual acceptance is not relevant to this CLI-only MU-plugin.
