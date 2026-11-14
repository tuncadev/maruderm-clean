<?php
/** Focused offline checks for the aggregate-only CRM analytics endpoint. */
define('ABSPATH', __DIR__ . '/nonexistent-wordpress/');
define('ARRAY_A', 'ARRAY_A');
class WP_Error {
    public function __construct(public string $code, public string $message, public array $data) {}
}
class WP_REST_Request {
    public function __construct(private array $params = [], private string $token = '') {}
    public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
    public function get_header(string $key): string { return $this->token; }
}
class WP_REST_Response {
    public function __construct(public array $data, public int $status, public array $headers) {}
}
class wpdb {
    public string $prefix = 'fixture_';
    public string $last_error = '';
    public array $prepared = [];
    public function prepare(string $sql, mixed ...$args): string { $this->prepared = [$sql, $args]; return $sql; }
    public function get_results(string $sql, string $format): array {
        return [['hour' => '2026-10-23 22:00:00', 'visits' => '4'], ['hour' => '2026-10-26 09:00:00', 'visits' => '3']];
    }
}
require __DIR__ . '/../wp-content/mu-plugins/maruderm-private-analytics/class-analytics-repository.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-private-analytics/class-analytics-heatmap-controller.php';
function check(bool $value, string $reason): void { if (!$value) { throw new RuntimeException($reason); } }
$db = new wpdb();
$controller = new Maruderm\Analytics\AnalyticsHeatmapController(new Maruderm\Analytics\AnalyticsRepository($db));
putenv('MARUDERM_ANALYTICS_READ_KEY=' . str_repeat('a', 64));
check($controller->authorize(new WP_REST_Request()) instanceof WP_Error, 'Anonymous reads must fail');
check($controller->authorize(new WP_REST_Request([], 'Bearer wrong')) instanceof WP_Error, 'Wrong keys must fail');
check($controller->authorize(new WP_REST_Request([], 'Bearer ' . str_repeat('a', 64))) === true, 'Dedicated key accepted');
check($controller->report(new WP_REST_Request(['from' => '2026-02-30', 'to' => '2026-03-01'])) instanceof WP_Error, 'Invalid dates rejected');
check($controller->report(new WP_REST_Request(['from' => '2020-01-01', 'to' => '2026-01-01'])) instanceof WP_Error, 'Long ranges rejected');
$response = $controller->report(new WP_REST_Request(['from' => '2026-10-01', 'to' => '2026-10-31']));
check($response instanceof WP_REST_Response && $response->status === 200, 'Aggregate report available');
check(count($response->data['cells']) === 7 && count($response->data['cells'][0]) === 24, 'Seven by 24 shape');
check($response->data['cells'][5][1] === 4 && $response->data['cells'][0][11] === 3, 'Kyiv midnight and DST grouping');
check($response->data['cells'][0][0] === 0, 'Empty cells remain zero');
check(str_contains($db->prepared[0], 'MIN(occurred_at)') && str_contains($db->prepared[0], 'GROUP BY session_hash'), 'Sessions counted once at first event');
check(!isset($response->data['session_hash']), 'No visitor identifiers exposed');
$db->last_error = 'fixture failure';
check($controller->report(new WP_REST_Request(['from' => '2026-10-01', 'to' => '2026-10-31'])) instanceof WP_Error, 'Query errors fail closed');
putenv('MARUDERM_ANALYTICS_READ_KEY');
echo "Analytics heatmap: 12 offline checks passed.\n";
