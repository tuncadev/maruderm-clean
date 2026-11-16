# Wholesale price editor

The owner requested this field for the production wholesale deployment on
16 November 2026. This activates the previously stashed optional editor without
applying its stash or changing existing prices.

WooCommerce product General settings and each variation expose **Оптова ціна**.
The exact metadata key is `wholesale_price`. Empty means unset; zero is an
explicit value. WooCommerce currency and precision apply. Only an authorized
product editor can save it through WooCommerce's nonce-checked admin handlers.
Invalid, negative, non-finite or structured input preserves the previous value.
An omitted field also preserves its value; deliberately clearing removes it.

The field does not modify retail price, sale price, cost, minimum-sale-price,
existing product values or checkout. No bulk backfill or automatic pricing is
included. The public wholesale catalog remains price-free; manager-authored
quotes remain the customer pricing workflow. No public price endpoint is added.

Validation: `php scripts/test-wholesale-price-editor.php` checks input rejection,
permissions, omission/clear semantics, variation identity and retail preservation
using offline objects. It does not prove browser acceptance or live persistence.
