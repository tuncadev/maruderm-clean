<?php

namespace Maruderm\Wholesale;

defined('ABSPATH') || exit;

final class CatalogController
{
    public function __construct(private CatalogRepository $repository) {}

    public function boot(): void
    {
        add_action('rest_api_init', [$this, 'routes']);
    }

    public function routes(): void
    {
        register_rest_route(ltrim(AccessPolicy::REST_PREFIX, '/'), '/catalog', [
            'methods' => 'GET', 'permission_callback' => '__return_true',
            'callback' => [$this, 'catalog'],
        ]);
        register_rest_route(ltrim(AccessPolicy::REST_PREFIX, '/'), '/products/(?P<id>[1-9][0-9]*)', [
            'methods' => 'GET', 'permission_callback' => '__return_true',
            'callback' => [$this, 'product'],
        ]);
    }

    public function catalog(\WP_REST_Request $request): array|\WP_Error
    {
        return $this->read($request, null);
    }

    public function product(\WP_REST_Request $request): array|\WP_Error
    {
        $id = filter_var($request->get_param('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? $this->error('wholesale_product_not_found', 404) : $this->read($request, $id);
    }

    private function read(\WP_REST_Request $request, ?int $id): array|\WP_Error
    {
        $language = $request->get_param('language') ?? 'uk';
        if (! is_string($language) || ! in_array($language, ['uk', 'ru'], true)) {
            return $this->error('wholesale_invalid_language', 400);
        }
        if (! $this->repository->available()) {
            return $this->error('wholesale_catalog_unavailable', 503);
        }
        try {
            $result = $id === null ? $this->repository->catalog($language) : $this->repository->product($id, $language);
            return $result ?? $this->error('wholesale_product_not_found', 404);
        } catch (\Throwable) {
            // No backend exception text, metadata or partially serialized catalog escapes.
            return $this->error('wholesale_catalog_unavailable', 503);
        }
    }

    private function error(string $code, int $status): \WP_Error
    {
        return new \WP_Error($code, $code, ['status' => $status]);
    }
}
