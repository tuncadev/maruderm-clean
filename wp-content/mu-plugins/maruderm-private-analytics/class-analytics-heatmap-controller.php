<?php

namespace Maruderm\Analytics;

defined('ABSPATH') || exit;

/** A separate, aggregate-only credential; the CRM branding key never grants analytics access. */
final class AnalyticsHeatmapController
{
    public function __construct(private readonly AnalyticsRepository $repository) {}

    public function registerRoutes(): void
    {
        register_rest_route('maruderm/v1', '/analytics/heatmap', [
            'methods' => 'GET',
            'permission_callback' => [$this, 'authorize'],
            'callback' => [$this, 'report'],
        ]);
        register_rest_route('maruderm/v1', '/analytics/website-report', [
            'methods' => 'GET',
            'permission_callback' => [$this, 'authorize'],
            'callback' => [$this, 'websiteReport'],
        ]);
        register_rest_route('maruderm/v1', '/analytics/website-order-report', [
            'methods' => 'GET',
            'permission_callback' => [$this, 'authorize'],
            'callback' => [$this, 'websiteOrders'],
        ]);
    }

    public function authorize(\WP_REST_Request $request): bool|\WP_Error
    {
        $key = (string) (getenv('MARUDERM_ANALYTICS_READ_KEY') ?: '');
        if ($key === '' && is_readable(ABSPATH . '.env')) {
            $env = file_get_contents(ABSPATH . '.env');
            if (is_string($env) && preg_match('/^MARUDERM_ANALYTICS_READ_KEY=([a-f0-9]{64})\s*$/m', $env, $match)) {
                $key = $match[1];
            }
        }
        if (! preg_match('/^[a-f0-9]{64}$/', $key)) {
            return new \WP_Error('analytics_not_configured', 'Analytics reader is not configured.', ['status' => 503]);
        }
        return hash_equals('Bearer ' . $key, (string) $request->get_header('authorization'))
            ? true : new \WP_Error('analytics_unauthorized', 'Unauthorized.', ['status' => 401]);
    }

    public function report(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        return $this->read($request, 366, $this->repository->sessionHeatmap(...));
    }

    public function websiteReport(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        return $this->read($request, 90, $this->repository->websiteReport(...));
    }

    public function websiteOrders(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        return $this->read($request, 366, static function (\DateTimeImmutable $from, \DateTimeImmutable $to): array {
            return (new AnalyticsOrderReport())->get($from, $to) + [
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
                'timezone' => 'Europe/Kyiv',
            ];
        });
    }

    private function read(\WP_REST_Request $request, int $maximumDays, callable $fetch): \WP_REST_Response|\WP_Error
    {
        $zone = new \DateTimeZone('Europe/Kyiv');
        $from = (string) $request->get_param('from');
        $to = (string) $request->get_param('to');
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $from, $zone);
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $to, $zone);
        if (! $start || ! $end || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to
            || $from > $to || $to > (new \DateTimeImmutable('now', $zone))->format('Y-m-d')
            || $start->diff($end)->days > $maximumDays - 1 || $from < '2000-01-01') {
            return new \WP_Error('invalid_analytics_range', 'Invalid report range.', ['status' => 422]);
        }
        try {
            return new \WP_REST_Response($fetch($start, $end), 200, ['Cache-Control' => 'private, no-store']);
        } catch (\Throwable) {
            return new \WP_Error('analytics_unavailable', 'Analytics report is unavailable.', ['status' => 503]);
        }
    }
}
