<?php

namespace Maruderm\Analytics;

final class AnalyticsPlugin
{
    private const CLEANUP_HOOK = 'maruderm_analytics_cleanup';

    public function boot(): void
    {
        global $wpdb;
        $repository = new AnalyticsRepository($wpdb);
        $checkoutAttribution = new AnalyticsCheckoutAttribution($repository);
        add_action('woocommerce_store_api_checkout_update_order_from_request', [$checkoutAttribution, 'capture'], 20, 2);
        $exclusionPolicy = new AnalyticsExclusionPolicy();
        $restController = new AnalyticsRestController($repository, $exclusionPolicy);
        $heatmapController = new AnalyticsHeatmapController($repository);
        $adminPage = new AnalyticsAdminPage($repository, $exclusionPolicy);
        $sessionExporter = new AnalyticsSessionExporter($repository);

        add_action('init', function () use ($repository): void {
            if (get_option(AnalyticsRepository::SCHEMA_VERSION_OPTION) !== AnalyticsRepository::SCHEMA_VERSION && $repository->install()) {
                update_option(AnalyticsRepository::SCHEMA_VERSION_OPTION, AnalyticsRepository::SCHEMA_VERSION, false);
            }

            if (! wp_next_scheduled(self::CLEANUP_HOOK)) {
                wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK);
            }
        });
        add_action('rest_api_init', [$restController, 'registerRoutes']);
        add_action('rest_api_init', [$heatmapController, 'registerRoutes']);
        add_action('admin_menu', [$adminPage, 'register']);
        add_action('admin_post_maruderm_analytics_save_exclusions', [$adminPage, 'saveExclusions']);
        add_action('admin_post_' . AnalyticsSessionExporter::ACTION, [$sessionExporter, 'export']);
        add_action(self::CLEANUP_HOOK, static fn () => $repository->purgeExpired());
    }
}
