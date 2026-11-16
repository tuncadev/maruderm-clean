# Wholesale-safe catalog contract (W05)

This extends the isolated wholesale MU-plugin from accepted W03 commit
`b58388002806e9c6156fadeed1b953e3af45074d`. Implementation branch:
`feat/w05-wholesale-catalog`. It does not alter retail GraphQL types, retail
catalog queries, product data, pricing, customer roles or orders. It reuses the
existing multilingual MU-plugin's product identity and taxonomy presentation
resolvers without requiring the active theme's catalog classes.

## Read-only REST routes

- `GET /maruderm-wholesale/v1/catalog?language=uk`
- `GET /maruderm-wholesale/v1/products/123?language=ru`

For local nginx use `https://maruderm.dev/index.php?rest_route=` followed by the
route, with `&language=uk` or `&language=ru`. Language defaults to `uk`; only `uk`
and `ru` are accepted. Routes are public and return the same projection to
approved customers. There are no approval-specific fields or shared response
caches. Existing wholesale response headers apply: `private, no-store`, varying
on `Authorization, Cookie`. Quotes belong to separate protected endpoints under
W09/W11; these routes never add prices for staff or approved customers.

Catalog output is `{schemaVersion: 1, language, products, filters}`. It contains
all published, non-hidden canonical product identities, including unavailable
products with their real stock state. Password-protected canonical products and
variations with protected parents are excluded, even if a request has an unlock
cookie. Protected translations fall back to the public canonical copy with
explicit presentation/language/fallback flags, preserving the same commerce IDs
across languages without exposing protected title, lead or body. This also checks
the selected translated variation's own parent chain, which can differ from the
canonical commerce parent. Missing, unpublished, non-product, cyclic or wrongly
linked presentation ancestry cannot authorize localized copy. Imported translated
presentation records are intentionally hidden from retail catalog/search; this
does not make their published, unprotected copy private. Commerce visibility is
always enforced on canonical products/parents. WordPress's published product query ignores
request-language/archive filters; translation posts are deduplicated by canonical
commerce ID. Consumers can implement search/filter/sort in memory without
fetching retail product responses. The retail archive's own stock/query contract
is unchanged.

## Product projection

Each item has explicit allowlisted fields:

- `databaseId`, `sku`, `canonicalSlug`, `type`: canonical WooCommerce identity.
  SKU is read in `edit` context: a variation's empty own SKU stays empty instead
  of inheriting its parent's view-context SKU.
- `presentationDatabaseId`, `requestedLanguage`, `resolvedLanguage`,
  `fallbackUsed`, `name`, `slug`, `lead`, `description`: authored presentation.
  Existing multilingual fallback is explicit; missing Russian copy is not
  silently presented as a verified Russian translation.
- `images`: real featured/gallery media, deduplicated, with attachment ID,
  full/thumbnail URLs and product-name alt text. Missing media stays an empty list.
- `categories`, `skinTypes`, `concerns`, `hairNeeds`: terms with canonical `id`,
  `canonicalSlug`, localized `slug`/`label` and canonical `parentId`. Categories
  include ancestors so parent selection includes descendants. The matching
  `filters` groups contain unique term options and canonical-product counts.
- `availability`: live `stockStatus`, WooCommerce's `inStock`, `enquiryEligible`
  and `requiresVariation`. No fabricated stock quantity is returned.
- `minimumQuantity: 10`: the approved minimum per product, without pack rules,
  larger order minimums or quantity-price tiers.
- `variations`: published choices for a variable product, using the same safe
  projection. Each variation has its own ID/SKU, `parentId` and localized
  `variationAttributes`. Financially named variation attributes are omitted.

Simple products and exact variations need a nonempty SKU and `instock` status
to be eligible for an enquiry. A variable parent requires a variation; external
and grouped retail purchase types are not treated as exact-SKU enquiry lines.
Hidden/unpublished parents also hide their variations. This uses no price-based
`is_purchasable()` check: a product without a retail price can still be a valid
wholesale enquiry. `onbackorder` remains the real stock status, with no claim of
immediate stock eligibility. W09 must revalidate eligibility and integer quantity
at submission time rather than trusting a stale catalog response.

Password protection is based on the configured post password rather than the
request-dependent `post_password_required()` result. Public and approved users
therefore receive the same protection policy. The canonical product, selected
presentation and every parent in their post ancestry are checked for publication,
protection and valid product linkage before copy can reach this public contract.
A nonpublic localized parent causes explicit canonical fallback for its child;
an unsafe canonical chain excludes the product instead.

## Price/privacy boundary

The projection never calls the retail catalog/detail mappers, price getters,
`get_data()`, arbitrary product metadata, sale badges, pricing promotions or
rendered retail templates. No price/currency/cost/floor/wholesale-price/margin/tier
fields are copied at any nesting level. Media and term data are selected
explicitly. There are no retail-domain product URLs; clients construct their own
wholesale URLs from IDs and localized slugs.

Descriptions are informational authored text, not arbitrary rendered HTML:
registered shortcodes are stripped, tags/attributes are removed, and neither
`the_content`, `do_shortcode` nor dynamic blocks are rendered. Wholesale frontend
cards/details/structured data must consume this contract and omit retail Offers,
price widgets and online-payment actions; using retail GraphQL as a shortcut
would cross the boundary this projection establishes. No wholesale frontend is
claimed implemented by this backend card.

## Failures and checks

Missing, hidden or unpublished product lookups return generic 404. Invalid
language returns 400. Missing WooCommerce/multilingual dependencies, exceptions
or taxonomy failures return a generic 503 without backend messages or partial
catalog data. Both customer states use the same error/data contract.

Run `php scripts/test-wholesale-catalog.php` for focused privacy, canonical
identity, localization, visibility, variation and failure checks. Existing
`php scripts/test-wholesale-access.php` verifies the shared approval/cache gate.
These use in-memory fixtures and do not mutate customer/catalog records. The
relevant required build is `npm --prefix wp-content/themes/maruderm run build`.
The Maruderm build-only policy overrides broader catalog/browser test defaults;
the additional focused checks are necessary because this change defines the
customer price/privacy boundary. No browser or visual verification is claimed.
