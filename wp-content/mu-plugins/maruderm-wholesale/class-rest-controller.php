<?php

namespace Maruderm\Wholesale;

defined('ABSPATH') || exit;

final class RestController
{
    public function __construct(private ApplicationStore $store, private AccessPolicy $access) {}

    public function boot(): void
    {
        add_action('rest_api_init', [$this, 'routes']);
        add_filter('rest_post_dispatch', [$this, 'privateResponse'], PHP_INT_MAX, 3);
    }

    public function routes(): void
    {
        register_rest_route(ltrim(AccessPolicy::REST_PREFIX, '/'), '/application', [
            [
                'methods' => 'GET', 'permission_callback' => [$this->access, 'authenticated'],
                'callback' => [$this, 'read'],
            ],
            [
                'methods' => 'POST', 'permission_callback' => [$this->access, 'authenticated'],
                'callback' => [$this, 'submit'],
            ],
        ]);
    }

    public function read(): array|\WP_Error
    {
        $permission = $this->access->authenticated();
        if (is_wp_error($permission)) {
            return $permission;
        }
        return $this->customerView($this->store->get(get_current_user_id()));
    }

    public function submit(\WP_REST_Request $request): array|\WP_Error
    {
        $permission = $this->access->authenticated();
        if (is_wp_error($permission)) {
            return $permission;
        }
        $input = $request->get_json_params();
        if (! is_array($input) || ! $input || array_is_list($input)) {
            return $this->store->error('wholesale_json_object_required', 400);
        }
        return $this->customerView($this->store->submit(get_current_user_id(), $input));
    }

    private function customerView(array|\WP_Error $record): array|\WP_Error
    {
        if (is_wp_error($record)) {
            return $record;
        }
        // A customer never selects an arbitrary user or receives internal reviewer IDs.
        return array_intersect_key($record, array_flip(['status', 'business', 'submittedAt', 'reviewedAt']));
    }

    public function privateResponse(\WP_REST_Response $response, \WP_REST_Server $server, \WP_REST_Request $request): \WP_REST_Response
    {
        if (stripos($request->get_route(), AccessPolicy::REST_PREFIX . '/') === 0) {
            $response->header('Cache-Control', 'private, no-store, max-age=0');
            $response->header('Vary', 'Authorization, Cookie');
        }
        return $response;
    }
}
