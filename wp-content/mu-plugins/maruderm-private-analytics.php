<?php
/**
 * Privacy-first first-party analytics for the headless Maruderm storefront.
 *
 * @package Maruderm
 */

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/maruderm-private-analytics/class-analytics-access.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-i18n.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-entry-page.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-traffic-source.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-session-filter.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-social-source.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-repository.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-checkout-attribution.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-exclusion-policy.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-rest-controller.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-heatmap-controller.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-website-report.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-order-report.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-xlsx-writer.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-session-exporter.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-admin-page.php';
require_once __DIR__ . '/maruderm-private-analytics/class-analytics-plugin.php';

(new \Maruderm\Analytics\AnalyticsI18n())->boot();
(new \Maruderm\Analytics\AnalyticsPlugin())->boot();
