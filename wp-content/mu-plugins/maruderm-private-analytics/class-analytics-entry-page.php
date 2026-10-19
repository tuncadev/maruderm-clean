<?php

namespace Maruderm\Analytics;

defined('ABSPATH') || exit;

/** Resolve existing entry paths from the CMS without fetching visitor-supplied URLs. */
final class AnalyticsEntryPage
{
    private static array $titles = [];

    public static function url(string $path): string
    {
        if (! self::safePath($path)) {
            return '';
        }
        $origin = function_exists('maruderm_headless_frontend_url') ? maruderm_headless_frontend_url() : '';
        if (! in_array(wp_parse_url($origin, PHP_URL_SCHEME), ['http', 'https'], true)
            || ! wp_parse_url($origin, PHP_URL_HOST)
        ) {
            return '';
        }
        return rtrim($origin, '/') . $path;
    }

    public static function title(string $path): string
    {
        if (! self::safePath($path)) {
            return __('Unknown page', 'maruderm-analytics');
        }
        // Titles include translated application labels, so keep cache locale/user scoped.
        $key = get_current_user_id() . ':' . determine_locale() . ':' . implode(',', wp_get_current_user()->roles) . ':' . $path;
        return self::$titles[$key] ??= self::resolve($path);
    }

    private static function resolve(string $path): string
    {
        $path = trim(rawurldecode($path), '/');
        $path = preg_replace('#^ru(?:/|$)#', '', $path);
        $static = [
            '' => __('Home', 'maruderm-analytics'),
            'catalog' => __('Catalog', 'maruderm-analytics'),
            'cart' => __('Cart', 'maruderm-analytics'),
            'checkout' => __('Checkout', 'maruderm-analytics'),
            'account' => __('My account', 'maruderm-analytics'),
            'wishlist' => __('Wishlist', 'maruderm-analytics'),
            'login' => __('Login', 'maruderm-analytics'),
            'register' => __('Registration', 'maruderm-analytics'),
            'hair-analysis' => __('Hair analysis', 'maruderm-analytics'),
            'polityka-cookie' => __('Cookie policy', 'maruderm-analytics'),
        ];
        if (isset($static[$path])) {
            return $static[$path];
        }
        if (str_starts_with($path, 'checkout/')) {
            return __('Checkout result', 'maruderm-analytics');
        }
        $slug = basename($path);
        if (str_starts_with($path, 'tovar/')) {
            $post = get_page_by_path($slug, OBJECT, 'product');
        } elseif (str_starts_with($path, 'catalog/')) {
            $term = get_term_by('slug', $slug, 'product_cat');
            return $term instanceof \WP_Term ? $term->name : __('Unknown page', 'maruderm-analytics');
        } else {
            $post = get_page_by_path($path, OBJECT, 'page');
        }
        return $post instanceof \WP_Post && $post->post_status === 'publish'
            ? $post->post_title : __('Unknown page', 'maruderm-analytics');
    }

    private static function safePath(string $path): bool
    {
        // Backslashes, encoded separators, query strings and authorities cannot become links.
        return str_starts_with($path, '/') && ! str_starts_with($path, '//')
            && ! preg_match('/[\\\\\x00-\x20?#]|%(?:2f|5c|0[0-9a-f]|1[0-9a-f]|20)/i', $path);
    }
}
