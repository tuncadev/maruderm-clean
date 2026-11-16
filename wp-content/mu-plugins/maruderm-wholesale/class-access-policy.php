<?php

namespace Maruderm\Wholesale;

defined('ABSPATH') || exit;

final class AccessPolicy
{
    public const REVIEW = 'maruderm_review_wholesale';
    public const REST_PREFIX = '/maruderm-wholesale/v1';

    public function __construct(private ApplicationStore $store) {}

    public function boot(): void
    {
        add_filter('map_meta_cap', [$this, 'mapCapability'], 10, 4);
        add_filter('rest_pre_dispatch', [$this, 'guardPrivateRoutes'], PHP_INT_MAX, 3);
    }

    public function mapCapability(array $caps, string $cap, int $userId, array $args): array
    {
        // Use existing WooCommerce staff authority without installing or changing roles.
        // The existing yonetici policy still strips management rights, even on mixed roles.
        return $cap === self::REVIEW ? ['manage_woocommerce'] : $caps;
    }

    public function authenticated(): true|\WP_Error
    {
        return get_current_user_id() > 0 ? true : $this->store->error('wholesale_login_required', 401);
    }

    public function reviewer(): bool
    {
        return get_current_user_id() > 0 && current_user_can(self::REVIEW);
    }

    public function approved(): true|\WP_Error
    {
        $authenticated = $this->authenticated();
        if (is_wp_error($authenticated)) {
            return $authenticated;
        }
        $record = $this->store->get(get_current_user_id());
        if (is_wp_error($record)) {
            return $record;
        }
        return $record['status'] === 'approved'
            ? true : $this->store->error('wholesale_approval_required', 403);
    }

    public function guardPrivateRoutes(mixed $result, \WP_REST_Server $server, \WP_REST_Request $request): mixed
    {
        // W09/W11 must additionally check object ownership and staff-only operations.
        // This gate already covers every method and nested route under both resources.
        // WordPress matches registered REST routes case-insensitively.
        if (! preg_match('#^' . preg_quote(self::REST_PREFIX, '#') . '/(?:enquiries|quotes)(?:/|$)#i', $request->get_route())) {
            return $result;
        }
        $permission = $this->reviewer() ? true : $this->approved();
        return is_wp_error($permission) ? $permission : $result;
    }
}
