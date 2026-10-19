<?php
/** Run with wp eval-file scripts/test-yonetici-access.php. No users/orders are written. */

use Maruderm\ReadOnlyAdmin\AccessPlugin;
use Maruderm\ReadOnlyAdmin\RequestPolicy;
use Maruderm\ReadOnlyAdmin\ReadOnlyOrders;
use Maruderm\Analytics\AnalyticsAccess;

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    ++$checks;
    if (! $condition) {
        throw new RuntimeException($message);
    }
};

$allowed = [
    ['admin.php', ['page' => 'wc-orders']],
    ['admin.php', ['page' => 'wc-orders', 's' => 'test', 'action' => '-1', 'action2' => '-1', 'paged' => '2']],
    ['admin.php', ['page' => 'wc-orders', 'status' => 'wc-completed', 'm' => '202610', '_customer_user' => '2']],
    ['admin.php', ['page' => 'maruderm-analytics', 'from' => '2026-10-01', 'to' => '2026-10-19', 'source' => 'google']],
    ['admin.php', ['page' => 'maruderm-analytics', 'journey' => 'example', 'days' => '90']],
    ['admin-post.php', ['action' => RequestPolicy::EXPORT_ACTION, '_wpnonce' => 'example', 'from' => '2026-10-01']],
    ['admin-ajax.php', ['action' => 'woocommerce_get_order_details', 'security' => 'example', 'order_id' => '1']],
    ['admin-ajax.php', ['action' => 'woocommerce_get_order_details', 'security' => 'example', 'order_id' => '1', 'pll_ajax_backend' => '1']],
];
foreach ($allowed as [$script, $query]) {
    $assert(RequestPolicy::allows($script, 'GET', $query), 'Denied safe read: ' . json_encode($query));
    foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
        $assert(! RequestPolicy::allows($script, $method, $query), 'Allowed unsafe method: ' . $method);
    }
}

$denied = [
    ['admin.php', ['page' => 'wc-orders', 'action' => 'edit', 'id' => '1']],
    ['admin.php', ['page' => 'wc-orders', 'action' => 'new']],
    ['admin.php', ['page' => 'wc-orders', 'action' => 'mark_completed']],
    ['admin.php', ['page' => 'wc-orders', 'action2' => 'trash']],
    ['admin.php', ['page' => 'wc-orders', 'delete_all' => '1']],
    ['admin.php', ['page' => 'wc-orders', 'id' => ['1']]],
    ['admin.php', ['page' => 'wc-orders', 'wc-ajax' => 'add_to_cart']],
    ['admin.php', ['page' => 'wc-orders', 'claim-lock' => '1']],
    ['admin.php', ['page' => 'wc-settings']],
    ['admin.php', ['page' => ['wc-orders']]],
    ['admin.php', ['page' => 'maruderm-analytics', 'action' => 'save']],
    ['admin-post.php', ['action' => 'maruderm_analytics_save_exclusions']],
    ['admin-ajax.php', ['action' => 'woocommerce_mark_order_status']],
    ['admin-ajax.php', ['action' => 'woocommerce_add_order_note']],
    ['admin-ajax.php', ['action' => 'woocommerce_refund_line_items']],
    ['admin-ajax.php', ['action' => 'save-widget']],
    ['post.php', ['post' => '1', 'action' => 'edit']],
    ['profile.php', []],
    ['users.php', []],
    ['options.php', []],
];
foreach ($denied as [$script, $query]) {
    $assert(! RequestPolicy::allows($script, 'GET', $query), 'Allowed forbidden request: ' . json_encode($query));
}

$originalUser = wp_get_current_user();
$originalGet = $_GET;
$originalServer = $_SERVER;
try {
    // Unsaved user with intentionally excessive additional permissions tests the hard ceiling.
    $viewer = new WP_User();
    $viewer->roles = ['yonetici', 'administrator'];
    $viewer->allcaps = ['manage_options' => true, 'manage_woocommerce' => true, 'edit_users' => true, 'edit_shop_orders' => true];
    $GLOBALS['current_user'] = $viewer;
    $_SERVER['SCRIPT_NAME'] = '/wp-admin/admin.php';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = ['page' => 'wc-orders'];
    $assert(current_user_can('read'), 'Viewer cannot read');
    $assert(current_user_can('edit_shop_orders'), 'Native list unavailable');
    $assert(AnalyticsAccess::canView() && AnalyticsAccess::canExport(), 'Analytics unavailable');
    foreach (['manage_woocommerce', 'manage_options', 'edit_users', 'edit_posts', 'edit_others_shop_orders', 'publish_shop_orders', 'delete_shop_orders', 'edit_shop_order', 'edit_post'] as $cap) {
        $assert(! current_user_can($cap, 1), 'Viewer has write capability: ' . $cap);
    }

    $_SERVER['REQUEST_METHOD'] = 'POST';
    $assert(! current_user_can('edit_shop_orders'), 'Edit capability on POST');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET['action'] = 'edit';
    $assert(! current_user_can('edit_shop_orders'), 'Edit capability on edit screen');
    $_GET = ['page' => 'maruderm-analytics'];
    $assert(! current_user_can('edit_shop_orders'), 'Edit capability outside Orders');

    $orders = new ReadOnlyOrders();
    $columns = $orders->columns(['cb' => '', 'order_number' => 'Order', 'order_status' => 'Status', 'wc_actions' => 'Actions']);
    $assert(array_keys($columns) === ['yonetici_order_number', 'order_status'], 'Unsafe order columns');
    $assert($orders->noActions(['complete' => []]) === [], 'Unsafe order actions');
    $preview = $orders->preview(['is_editable' => true, 'actions_html' => 'unsafe']);
    $assert(! $preview['is_editable'] && $preview['actions_html'] === '', 'Unsafe preview');
    $assert(is_wp_error((new AccessPlugin())->blockRest(null)), 'REST access allowed');
    $assert(! (new AccessPlugin())->allowRestrictedAdmin(true), 'WooCommerce redirects viewer away from admin');
    $assert(str_contains((new AccessPlugin())->loginRedirect('', '', $viewer), 'page=wc-orders'), 'Viewer login destination');

    global $wpdb;
    $page = new \Maruderm\Analytics\AnalyticsAdminPage(
        new \Maruderm\Analytics\AnalyticsRepository($wpdb),
        new \Maruderm\Analytics\AnalyticsExclusionPolicy()
    );
    ob_start();
    $page->render();
    $html = ob_get_clean();
    $assert(substr_count($html, 'id="results"') === 1, 'Missing/duplicate results anchor');
    $assert(str_contains($html, 'id="sessions"'), 'Old anchor removed');
    $assert(! str_contains($html, __('Tracking exclusions', 'maruderm-analytics')), 'Viewer can see settings form');
    $assert(str_contains($html, 'Excel olarak dışa aktar (.xlsx)'), 'Viewer export not Turkish');
    $assert(str_contains($html, 'Bireysel oturum yolculukları'), 'Viewer heading not Turkish');
    $assert(strpos($html, 'Sayfa Başlığı') < strpos($html, '>Giriş<'), 'Page Title must precede Entry');
    $assert(\Maruderm\Analytics\AnalyticsEntryPage::title('/') === 'Ana sayfa', 'Turkish homepage title');
    $assert(\Maruderm\Analytics\AnalyticsEntryPage::title('/ru/catalog') === 'Katalog', 'Localized catalog title');
    $assert(\Maruderm\Analytics\AnalyticsTrafficSource::label('direct') === 'Doğrudan', 'Direct source not Turkish');
    $assert(array_keys(\Maruderm\Analytics\AnalyticsTrafficSource::options()) === ['google', 'facebook', 'instagram', 'direct', 'other'], 'Source identifiers translated');
    foreach (['https://example.invalid', '//example.invalid', '/\\example.invalid', '/%2fexample.invalid', "/\nexample.invalid", '/path?redirect=bad'] as $unsafe) {
        $assert(\Maruderm\Analytics\AnalyticsEntryPage::url($unsafe) === '', 'Unsafe entry link');
    }
    $assert(str_ends_with(\Maruderm\Analytics\AnalyticsEntryPage::url('/catalog'), '/catalog'), 'Valid entry link rejected');
    $assert(get_user_locale($viewer) === get_user_locale($originalUser), 'Viewer changes global locale');
    $products = get_posts(['post_type' => 'product', 'post_status' => 'publish', 'numberposts' => 1]);
    if ($products !== []) {
        $assert(\Maruderm\Analytics\AnalyticsEntryPage::title('/tovar/' . $products[0]->post_name) === $products[0]->post_title, 'Product title does not resolve from CMS');
    }
    $categories = get_terms(['taxonomy' => 'product_cat', 'number' => 1, 'hide_empty' => false]);
    if (! is_wp_error($categories) && $categories !== []) {
        $assert(\Maruderm\Analytics\AnalyticsEntryPage::title('/catalog/' . $categories[0]->slug) === $categories[0]->name, 'Category title does not resolve from CMS');
    }

    $manager = new WP_User();
    $manager->roles = ['shop_manager'];
    $manager->allcaps = ['manage_woocommerce' => true];
    $GLOBALS['current_user'] = $manager;
    $assert(AnalyticsAccess::canView() && AnalyticsAccess::canExport(), 'Manager analytics access changed');
    $assert(current_user_can('manage_woocommerce'), 'Manager permissions changed');
    $assert($orders->noActions(['complete' => []]) === ['complete' => []], 'Manager actions changed');
    $assert((new AccessPlugin())->allowRestrictedAdmin(true), 'Manager admin policy changed');
    ob_start();
    $page->render();
    $html = ob_get_clean();
    $assert(str_contains($html, 'Tracking exclusions'), 'Manager settings removed');
    $assert(str_contains($html, 'Save exclusions'), 'Manager save removed');
    $assert(str_contains($html, 'Individual session journeys'), 'Non-Turkish manager language changed');
    $assert(\Maruderm\Analytics\AnalyticsEntryPage::title('/') === 'Home', 'Title cache leaks viewer language');
    $turkishLocale = static fn (): string => 'tr_TR';
    add_filter('locale', $turkishLocale);
    $assert(__('Sessions', 'maruderm-analytics') === 'Oturumlar', 'Turkish manager locale ignored');
    remove_filter('locale', $turkishLocale);

    $catalog = require ABSPATH . 'wp-content/mu-plugins/maruderm-private-analytics/languages/tr.php';
    foreach (glob(ABSPATH . 'wp-content/mu-plugins/maruderm-private-analytics/*.php') as $file) {
        preg_match_all("/(?:__|esc_html_e)\\('([^']+)', 'maruderm-analytics'\\)/", file_get_contents($file), $matches);
        foreach ($matches[1] as $source) {
            $assert(isset($catalog[$source]), 'Missing Turkish translation: ' . $source);
            preg_match_all('/%[ds]/', $source, $sourceTokens);
            preg_match_all('/%[ds]/', $catalog[$source], $translatedTokens);
            $assert($sourceTokens[0] === $translatedTokens[0], 'Translation placeholders differ: ' . $source);
        }
    }

    define('XMLRPC_REQUEST', true);
    $assert(is_wp_error((new AccessPlugin())->blockXmlRpc($viewer)), 'XML-RPC viewer authentication allowed');
    $assert((new AccessPlugin())->blockXmlRpc($manager) === $manager, 'Manager XML-RPC changed');

    $GLOBALS['current_user'] = new WP_User();
    $assert(! AnalyticsAccess::canView() && ! AnalyticsAccess::canExport(), 'Guest analytics access allowed');
} finally {
    $GLOBALS['current_user'] = $originalUser;
    $_GET = $originalGet;
    $_SERVER = $originalServer;
}

echo $checks . " access checks passed.\n";
