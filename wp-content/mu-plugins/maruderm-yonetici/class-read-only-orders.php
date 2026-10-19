<?php

namespace Maruderm\ReadOnlyAdmin;

defined('ABSPATH') || exit;

final class ReadOnlyOrders
{
    public function boot(): void
    {
        add_filter('woocommerce_shop_order_list_table_columns', [$this, 'columns'], PHP_INT_MAX);
        add_action('woocommerce_shop_order_list_table_custom_column', [$this, 'orderNumber'], 10, 2);
        add_filter('bulk_actions-admin_page_wc-orders', [$this, 'noActions'], PHP_INT_MAX);
        add_filter('bulk_actions-woocommerce_page_wc-orders', [$this, 'noActions'], PHP_INT_MAX);
        add_filter('woocommerce_admin_order_actions', [$this, 'noActions'], PHP_INT_MAX);
        add_filter('woocommerce_admin_order_preview_actions', [$this, 'noActions'], PHP_INT_MAX);
        add_filter('woocommerce_admin_order_preview_get_order_details', [$this, 'preview'], PHP_INT_MAX);
        add_action('admin_head', [$this, 'hideControls']);
        add_action('admin_enqueue_scripts', [$this, 'removeManagementApp'], PHP_INT_MAX);
        add_action('admin_print_scripts', [$this, 'removeManagementApp'], 0);
        add_action('admin_print_footer_scripts', [$this, 'removeManagementApp'], 0);
    }

    public function columns(array $columns): array
    {
        if (! AccessPlugin::isRestricted()) {
            return $columns;
        }

        $result = [];
        foreach ($columns as $name => $label) {
            if (in_array($name, ['cb', 'wc_actions'], true)) {
                continue;
            }
            $result[$name === 'order_number' ? 'yonetici_order_number' : $name] = $label;
        }
        return $result;
    }

    public function orderNumber(string $column, \WC_Order $order): void
    {
        if ($column !== 'yonetici_order_number' || ! AccessPlugin::isRestricted()) {
            return;
        }
        // Native WooCommerce preview, without ever entering the mutating edit screen.
        echo '<a href="#" class="order-preview" data-order-id="' . esc_attr((string) $order->get_id()) . '">'
            . esc_html__('Preview', 'woocommerce') . '</a> <strong>#'
            . esc_html($order->get_order_number() . ' ' . $order->get_formatted_billing_full_name()) . '</strong>';
    }

    public function noActions(array $actions): array
    {
        return AccessPlugin::isRestricted() ? [] : $actions;
    }

    public function preview(array $details): array
    {
        if (AccessPlugin::isRestricted()) {
            $details['is_editable'] = false;
            $details['actions_html'] = '';
        }
        return $details;
    }

    public function hideControls(): void
    {
        if (! AccessPlugin::isRestricted()) {
            return;
        }
        // Presentation only; RequestPolicy and capability restrictions enforce access.
        echo '<style>.page-title-action,.bulkactions,#screen-options-link-wrap,.wc-customer-search,'
            . '#contextual-help-link-wrap,.woocommerce-layout__header{display:none!important}'
            . '.column-yonetici_order_number{width:20%}.order-preview{float:right}</style>';
    }

    public function removeManagementApp(): void
    {
        if (! AccessPlugin::isRestricted()) {
            return;
        }
        // Also remove dependents: otherwise WP re-adds the management app when
        // resolving the command palette/order tracking dependencies at print time.
        $scripts = wp_scripts();
        $blocked = ['wc-admin-app', 'wp-core-commands', 'wp-preferences', 'elementor-common', 'elementor-admin'];
        do {
            $previous = count($blocked);
            foreach ($scripts->registered as $handle => $script) {
                if (! in_array($handle, $blocked, true) && array_intersect($script->deps, $blocked) !== []) {
                    $blocked[] = $handle;
                }
            }
        } while (count($blocked) !== $previous);
        foreach ($blocked as $handle) {
            wp_dequeue_script($handle);
        }
    }
}
