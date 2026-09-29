# EVA XML feed

The MU-plugin at `wp-content/mu-plugins/maruderm-eva-feed.php` generates a YML feed from the live production WordPress catalog and KeyCRM available stock (`quantity - reserve`) matched by unique SKU. Product IDs are WordPress sellable IDs; category IDs are WordPress term IDs. The feed deliberately omits `eva_id`, discount prices, and EVA attribute IDs until those marketplace mappings are reviewed.

Open **WooCommerce → EVA XML** to generate XML, enable the fixed URL, and optionally refresh every 15 minutes. The URL is `https://wp.maruderm.com.ua/eva-feed/products.xml`. The XML file is stored privately beside the WordPress root and served only through that exact route. CLI generation uses the same source and validation:

```bash
wp --path=/home/citymody/maruderm.com.ua/wp eva-feed generate
```

The generator excludes never-exported products with no regular price and zero KeyCRM availability. It fails on a missing price with available stock, SKU/category ambiguity, invalid required text or media, or a previously exported offer that disappears. A failed generation preserves the last valid XML. The endpoint returns 503 when XML is missing or stale. An EVA fetch failure does not itself clear inventory on EVA.

The category override file resolves products assigned to multiple deepest WordPress categories; its IDs must be reviewed if product taxonomy changes. EVA category and parameter mappings still require review in the seller cabinet. The primary product image and gallery must meet EVA's square 512px, 10 MB, and 15-image limits.

Read-only catalog comparison against the current WordPress database and live KeyCRM:

```bash
wp --path=/home/citymody/maruderm.com.ua/wp eval-file scripts/eva/audit-catalog.php /private/path/report.json
```

The report lists SKU, barcode, regular-price, stock-state, and linkage differences. WordPress names are Ukrainian while KeyCRM names are English by project rule, so direct name equality is not expected. Keep the audit output private because it contains the complete SKU set.
