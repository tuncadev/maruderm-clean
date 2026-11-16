<?php

namespace Maruderm\Wholesale;

defined('ABSPATH') || exit;

final class QuoteController
{
    public function __construct(private QuoteService $service, private AccessPolicy $access) {}

    public function boot(): void
    {
        add_action('rest_api_init', [$this, 'routes']);
    }

    public function routes(): void
    {
        register_rest_route(ltrim(AccessPolicy::REST_PREFIX, '/'), '/enquiries/(?P<id>[1-9][0-9]*)/quotes', [
            'methods' => 'GET', 'permission_callback' => [$this->access, 'approved'], 'callback' => [$this, 'read'],
        ]);
    }

    public function read(\WP_REST_Request $request): array|\WP_Error
    {
        try {
            $id = filter_var($request->get_param('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            return $id === false ? new \WP_Error('wholesale_enquiry_not_found', 'wholesale_enquiry_not_found', ['status' => 404])
                : $this->service->customer($id);
        } catch (\Throwable) {
            return new \WP_Error('wholesale_quote_unavailable', 'wholesale_quote_unavailable', ['status' => 503]);
        }
    }
}
