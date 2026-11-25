<?php

define('DAY_IN_SECONDS', 86400);
function get_option(string $name): string { return '3'; }
function get_current_user_id(): int { return $GLOBALS['fixture_user']; }

class wpdb {
    public string $prefix = 'fixture_';
    public array $answers = [];
    public array $parameters = [];
    public bool $suppressed = false;
    public function prepare(string $query, mixed ...$parameters): string {
        $this->parameters = $parameters;

        return $query;
    }
    public function get_var(string $query): mixed { return array_shift($this->answers); }
    public function suppress_errors(bool $value): bool {
        $old = $this->suppressed;
        $this->suppressed = $value;

        return $old;
    }
}
class WC_Order {
    public array $meta = [];
    public function update_meta_data(string $name, string $value): void { $this->meta[$name] = $value; }
    public function delete_meta_data(string $name): void { unset($this->meta[$name]); }
}
class WP_REST_Request {
    public function __construct(private array $headers = [], private string $method = 'POST') {}
    public function get_header(string $name): string { return $this->headers[$name] ?? ''; }
    public function get_method(): string { return $this->method; }
    public function get_route(): string { return '/wc/store/v1/checkout'; }
}
function check(bool $assertion, string $test): void { if (!$assertion) { throw new RuntimeException($test); } }

$root = __DIR__.'/../wp-content/mu-plugins/maruderm-private-analytics/';
require $root.'class-analytics-social-source.php';
require $root.'class-analytics-repository.php';
require $root.'class-analytics-checkout-attribution.php';
$database = new wpdb();
$collector = new Maruderm\Analytics\AnalyticsCheckoutAttribution(new Maruderm\Analytics\AnalyticsRepository($database));
$source = Maruderm\Analytics\AnalyticsCheckoutAttribution::SOURCE_META;
$identity = Maruderm\Analytics\AnalyticsCheckoutAttribution::IDENTITY_META;
$fixture_user = 41;
$order = new WC_Order();
$session = 'cbf79049-9a10-46bd-b07c-e81ba5303f38';
$header = ['x-maruderm-retail-checkout' => '1'];
$tag = ['x-maruderm-analytics-session' => $session];
$database->answers = ['ig'];
$collector->capture($order, new WP_REST_Request($header + $tag, 'PATCH'));
check($order->meta === [], 'No checkout metadata on a draft edit.');
$collector->capture($order, new WP_REST_Request($header + $tag));
check($order->meta === [$identity => 'signed_in', $source => 'instagram'], 'Only actual auth state and canonical social source stored.');
check($database->parameters[0] === hash('sha256', $session) && !$database->suppressed, 'Session lookup hashes the identifier and restores database error handling.');
$fixture_user = 0;
$collector->capture($order, new WP_REST_Request($header));
check($order->meta === [$identity => 'guest'], 'Unconsented or withdrawn checkout does not retain analytics source.');
$database->answers = ['newsletter', 'instagram.com'];
$collector->capture($order, new WP_REST_Request($header + $tag));
check($order->meta === [$identity => 'guest'], 'An explicit non-social UTM cannot be overridden by the referrer.');
$database->answers = [null, 'l.facebook.com'];
$collector->capture($order, new WP_REST_Request($header + $tag));
check($order->meta === [$identity => 'guest', $source => 'facebook'], 'Fallback uses only an already recorded social referrer.');
echo "Analytics checkout: 6 tests passed.\n";
