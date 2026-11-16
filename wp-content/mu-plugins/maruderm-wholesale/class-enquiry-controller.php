<?php

namespace Maruderm\Wholesale;

defined('ABSPATH') || exit;

final class EnquiryController
{
    public function __construct(private EnquiryService $service, private AccessPolicy $access) {}

    public function boot(): void
    {
        add_action('rest_api_init', [$this, 'routes']);
    }

    public function routes(): void
    {
        register_rest_route(ltrim(AccessPolicy::REST_PREFIX, '/'), '/enquiries', [
            ['methods' => 'POST', 'permission_callback' => [$this->access, 'approved'], 'callback' => [$this, 'submit']],
            ['methods' => 'GET', 'permission_callback' => [$this->access, 'approved'], 'callback' => [$this, 'page']],
        ]);
        register_rest_route(ltrim(AccessPolicy::REST_PREFIX, '/'), '/enquiries/(?P<id>[1-9][0-9]*)', [
            'methods' => 'GET', 'permission_callback' => [$this->access, 'approved'], 'callback' => [$this, 'read'],
        ]);
    }

    public function submit(\WP_REST_Request $request): array|\WP_Error
    {
        return $this->execute(fn (): array|\WP_Error => $this->service->submit(
            get_current_user_id(), $request->get_json_params(), $request->get_header('Idempotency-Key')
        ));
    }

    public function read(\WP_REST_Request $request): array|\WP_Error
    {
        return $this->execute(function () use ($request): array|\WP_Error {
            $id = filter_var($request->get_param('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            return $id === false ? $this->error('wholesale_enquiry_not_found', 404)
                : $this->service->owned($id, get_current_user_id());
        });
    }

    public function page(\WP_REST_Request $request): array|\WP_Error
    {
        return $this->execute(function () use ($request): array|\WP_Error {
            $page = filter_var($request->get_param('page') ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
            return $page === false ? $this->error('wholesale_invalid_page', 400)
                : $this->service->page(get_current_user_id(), $page);
        });
    }

    private function execute(callable $operation): array|\WP_Error
    {
        $permission = $this->access->approved();
        if (is_wp_error($permission)) {
            return $permission;
        }
        try {
            return $operation();
        } catch (\Throwable) {
            // No exception details or partial record payloads escape private endpoints.
            return $this->error('wholesale_enquiry_unavailable', 503);
        }
    }

    private function error(string $code, int $status): \WP_Error
    {
        return new \WP_Error($code, $code, ['status' => $status]);
    }
}
