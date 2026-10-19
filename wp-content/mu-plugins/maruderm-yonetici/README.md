# Restricted Orders and Analytics role

Owner request, 2026-10-19: `yonetici` may view only Orders and Maruderm Analytics,
and export the filtered analytics session list. No order or settings changes.

The MU-plugin creates the role idempotently on `init`. Assign it through the
normal administrator user editor. It does not create accounts or change anyone's
existing roles. A user carrying `yonetici` remains restricted even if another role
or direct user capability is also assigned.

- Orders: the native HPOS list, searching, date/status filtering and pagination;
  order details use the native preview. Order edit/new screens, bulk actions,
  refunds, notes, status changes and other AJAX actions are denied.
- Analytics: reports, date/source filters, journey details and nonce-protected
  XLSX export. Tracking exclusion settings are visible and writable only to
  existing WooCommerce managers; the viewer has no management capability.
- The two pages are the only admin menu entries. Login lands on Orders. Logout
  remains available. Direct admin URLs, REST and frontend requests are denied.
- `#results` targets Individual session journeys. Existing `#sessions` links
  retain a compatibility anchor.
- Analytics text and XLSX headings automatically use Turkish for this role.
  Other accounts follow their WordPress language. This is scoped to analytics;
  it does not change the site's or WooCommerce's language.
- The Page Title column precedes Entry in both the session list and the export.
  Titles resolve from current CMS products/categories/pages and known storefront
  routes; missing content is labeled Unknown page. Entry links open the configured
  storefront in a new tab. No historical event records are changed.

WooCommerce requires `edit_shop_orders` to display its HPOS list and preview.
The role does **not** store that capability: the filter grants only that exact
primitive check during allowlisted GET requests, never order edit meta-capability
checks. An early request allowlist blocks writes, including GET actions, before
admin/plugin handlers. UI removal is supplementary to those server restrictions.

Run `wp eval-file scripts/test-yonetici-access.php` for policy, capability, preview,
mixed-role, guest and existing-manager regressions. HTTP/browser checks must also
exercise both real pages, a filtered export, preview and rejected write requests.
Do not synchronize databases or assign the role to existing production users as
part of installation or verification.
