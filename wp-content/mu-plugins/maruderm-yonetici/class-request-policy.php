<?php

namespace Maruderm\ReadOnlyAdmin;

defined('ABSPATH') || exit;

/** An allowlist: GET is not sufficient, since several admin actions mutate on GET. */
final class RequestPolicy
{
    public const EXPORT_ACTION = 'maruderm_analytics_export_sessions';

    public static function allows(string $script, string $method, array $query): bool
    {
        if ($method !== 'GET') {
            return false;
        }

        // Reject nested/ambiguous input and unrecognized action parameters.
        foreach ($query as $value) {
            if (! is_scalar($value)) {
                return false;
            }
        }

        if ($script === 'admin-post.php') {
            return ($query['action'] ?? '') === self::EXPORT_ACTION
                && self::onlyKeys($query, ['action', '_wpnonce', 'from', 'to', 'source']);
        }

        if ($script === 'admin-ajax.php') {
            return ($query['action'] ?? '') === 'woocommerce_get_order_details'
                && self::onlyKeys($query, ['action', 'security', 'order_id', 'pll_ajax_backend']);
        }

        if ($script !== 'admin.php') {
            return false;
        }

        if (($query['page'] ?? '') === 'maruderm-analytics') {
            return self::onlyKeys($query, ['page', 'days', 'from', 'to', 'source', 'journey']);
        }

        return ($query['page'] ?? '') === 'wc-orders'
            && in_array($query['action'] ?? '', ['', '-1'], true)
            && in_array($query['action2'] ?? '', ['', '-1'], true)
            && self::onlyKeys($query, [
                'page', 'action', 'action2', 'paged', 'status', 's', 'm',
                '_customer_user', '_created_via', 'search-filter', 'orderby', 'order',
                'filter_action', '_wpnonce', '_wp_http_referer',
            ]);
    }

    public static function allowsOrderRead(string $script, string $method, array $query): bool
    {
        return self::allows($script, $method, $query)
            && (($script === 'admin.php' && ($query['page'] ?? '') === 'wc-orders')
                || $script === 'admin-ajax.php');
    }

    private static function onlyKeys(array $query, array $allowed): bool
    {
        return array_diff(array_keys($query), $allowed) === [];
    }
}
