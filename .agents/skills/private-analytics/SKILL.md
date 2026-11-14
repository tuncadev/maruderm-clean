---
name: private-analytics
description: Maintain the existing first-party analytics aggregate reader used by the CRM Reports visits/order heatmap.
---

The existing mu-plugin is `wp-content/mu-plugins/maruderm-private-analytics/`.
`AnalyticsHeatmapController` exposes GET `/maruderm/v1/analytics/heatmap?from=YYYY-MM-DD&to=YYYY-MM-DD` using a separate bearer key, `MARUDERM_ANALYTICS_READ_KEY`, from the environment or the ignored project-root `.env` (64 lowercase hex characters). It does not accept the CRM branding key or expose visitor/session identifiers. No database synchronization, source order writes or schema migration is needed.

The repository counts a session once at its earliest retained event and returns a 7×24 matrix grouped in Europe/Kyiv. Raw events retain 90 days; older requested ranges are marked partial. The CRM compares these consented sessions with all orders in its selected currency; this is an aggregate order/visit ratio, not attributed website conversion. Zero visits have no ratio, and partial ranges disable ratio shading.

Validation: PHP syntax on edited plugin files, `php scripts/test-analytics-heatmap.php`, and targeted authenticated/anonymous local reads for credential changes. Do not print credentials, response headers, redirect locations, or session records. Owner performs visual acceptance.

Lesson (2026-11-13): chmod(0600) on an existing `.env` masked named PHP ACL entries and returned 503. Preserve existing ACLs; restore the existing PHP read entry/mask when necessary, without world access. Use absolute paths for cross-project env operations. Local secrets/configuration are not production configuration; publish both the WP reader and CRM consumer only through their separately approved Git workflows.

- **2026-11-13, private analytics publication (Codex):** the WordPress pre-commit hook blocks all root `.env.*` paths, including a blank template. Moved the safe template to `docs/analytics-reader.env.example` to follow the existing repository convention; did not bypass the hook. Discover the configured hooks directory with `git config --get core.hooksPath` before reading hooks.
