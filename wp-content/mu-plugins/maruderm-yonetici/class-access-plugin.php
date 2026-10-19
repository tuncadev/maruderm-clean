<?php

namespace Maruderm\ReadOnlyAdmin;

defined('ABSPATH') || exit;

final class AccessPlugin
{
    public const ROLE = 'yonetici';
    public const VIEW_ANALYTICS = 'maruderm_view_analytics';
    public const EXPORT_ANALYTICS = 'maruderm_export_analytics';

    public function boot(): void
    {
        add_action('init', [$this, 'registerRole'], -3000);
        add_action('init', [$this, 'guardRequest'], -2500);
        add_filter('user_has_cap', [$this, 'capabilities'], PHP_INT_MAX, 4);
        add_filter('login_redirect', [$this, 'loginRedirect'], 10, 3);
        add_filter('woocommerce_prevent_admin_access', [$this, 'allowRestrictedAdmin']);
        add_action('admin_menu', [$this, 'menus'], PHP_INT_MAX);
        add_action('admin_bar_menu', [$this, 'adminBar'], PHP_INT_MAX);
        add_filter('rest_pre_dispatch', [$this, 'blockRest'], PHP_INT_MAX);
        add_filter('authenticate', [$this, 'blockXmlRpc'], PHP_INT_MAX);
        (new ReadOnlyOrders())->boot();
    }

    public function registerRole(): void
    {
        // Idempotent, additive role installation. Never reassign existing users.
        if (! get_role(self::ROLE)) {
            add_role(self::ROLE, 'yonetici', [
                'read' => true,
                self::VIEW_ANALYTICS => true,
                self::EXPORT_ANALYTICS => true,
            ]);
        }
    }

    public static function isRestricted(?\WP_User $user = null): bool
    {
        return in_array(self::ROLE, ($user ?? wp_get_current_user())->roles, true);
    }

    public function capabilities(array $caps, array $required, array $args, \WP_User $user): array
    {
        if (! self::isRestricted($user)) {
            return $caps;
        }

        // Apply even to accounts with additional roles or individual capabilities.
        // WooCommerce unfortunately requires edit_shop_orders to READ its HPOS list/preview.
        // Grant it for those exact GET requests only, never an order's edit meta-capability.
        $allowed = ['read' => true, self::VIEW_ANALYTICS => true, self::EXPORT_ANALYTICS => true];
        if (($args[0] ?? '') === 'edit_shop_orders'
            && RequestPolicy::allowsOrderRead($this->script(), $_SERVER['REQUEST_METHOD'] ?? '', $_GET)
        ) {
            $allowed['edit_shop_orders'] = true;
        }
        return $allowed;
    }

    public function guardRequest(): void
    {
        if (! self::isRestricted() || (defined('WP_CLI') && WP_CLI)) {
            return;
        }

        $script = $this->script();
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        // The private headless login entry must still handle logout and reauthentication.
        $loginPath = wp_parse_url(wp_login_url(), PHP_URL_PATH);
        $path = wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if ($path === $loginPath) {
            return;
        }

        if (is_admin() && $method === 'GET'
            && in_array($script, ['load-scripts.php', 'load-styles.php'], true)
        ) {
            return;
        }

        if (is_admin() && RequestPolicy::allows($script, $method, $_GET) && $_POST === []) {
            return;
        }

        if (is_admin() && $script === 'index.php' && $method === 'GET' && $_GET === []) {
            wp_safe_redirect(admin_url('admin.php?page=wc-orders'));
            exit;
        }

        wp_die(esc_html__('You do not have permission to perform this action.'), '', ['response' => 403]);
    }

    public function loginRedirect(string $redirect, string $requested, $user): string
    {
        return $user instanceof \WP_User && self::isRestricted($user)
            ? admin_url('admin.php?page=wc-orders') : $redirect;
    }

    public function allowRestrictedAdmin(bool $prevent): bool
    {
        // WooCommerce otherwise redirects non-editors to My Account before page rendering.
        return self::isRestricted() ? false : $prevent;
    }

    public function menus(): void
    {
        if (! self::isRestricted()) {
            return;
        }
        global $menu, $submenu;
        // Keep WooCommerce's admin_page_wc-orders hook intact. Registering another
        // top-level plugin page would change its hook and skip the native loader.
        $menu[] = [__('Orders', 'woocommerce'), 'read', 'admin.php?page=wc-orders', __('Orders', 'woocommerce'), 'menu-top', 'yonetici-orders', 'dashicons-cart'];
        foreach ($menu as $key => $item) {
            if (! in_array($item[2], ['admin.php?page=wc-orders', 'maruderm-analytics'], true)) {
                unset($menu[$key]);
            }
        }
        $submenu = [];
    }

    public function adminBar(\WP_Admin_Bar $bar): void
    {
        if (! self::isRestricted()) {
            return;
        }
        foreach ($bar->get_nodes() as $node) {
            $bar->remove_node($node->id);
        }
        $bar->add_node(['id' => 'yonetici-logout', 'title' => __('Log Out'), 'href' => wp_logout_url()]);
    }

    public function blockRest($result)
    {
        return self::isRestricted()
            ? new \WP_Error('maruderm_read_only', __('You do not have permission to perform this action.'), ['status' => 403])
            : $result;
    }

    public function blockXmlRpc($user)
    {
        // XML-RPC authenticates after init, so the early HTTP guard alone cannot cover it.
        return defined('XMLRPC_REQUEST') && XMLRPC_REQUEST
            && $user instanceof \WP_User && self::isRestricted($user)
            ? new \WP_Error('maruderm_read_only', __('You do not have permission to perform this action.'))
            : $user;
    }

    private function script(): string
    {
        return basename($_SERVER['SCRIPT_NAME'] ?? '');
    }
}
