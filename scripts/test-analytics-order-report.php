<?php
/** Offline WooCommerce contract fixture: does not load WordPress or read a database. */
declare(strict_types=1);

final class WC_Order
{
    public function __construct(
        private string $origin,
        private string $status,
        private mixed $customer,
        private array $meta = [],
    ) {}

    public function get_created_via(string $context): string { return $this->origin; }
    public function get_status(string $context): string { return $this->status; }
    public function get_customer_id(string $context): mixed { return $this->customer; }
    public function get_meta(string $key, bool $single, string $context): mixed { return $this->meta[$key] ?? ''; }
}

function wc_get_order_statuses(): array
{
    return array_fill_keys(['wc-processing', 'wc-completed', 'wc-on-hold', 'wc-refunded', 'wc-checkout-draft'], '');
}

function wc_get_orders(array $query): object
{
    global $queries, $fixture, $reportedTotal, $reportError;
    $queries[] = $query;
    if ($reportError) {
        throw new RuntimeException('Fixture WooCommerce exception');
    }

    return (object) [
        'orders' => $fixture[$query['paged'] - 1] ?? [],
        'max_num_pages' => count($fixture),
        'total' => $reportedTotal ?? array_sum(array_map('count', $fixture)),
    ];
}

$plugin = dirname(__DIR__) . '/wp-content/mu-plugins/maruderm-private-analytics/';
require $argv[1] ?? $plugin . 'class-analytics-social-source.php';
require $plugin . 'class-analytics-order-report.php';

function exact(mixed $actual, mixed $expected, string $reason): void
{
    if ($actual !== $expected) {
        fwrite(STDERR, sprintf("%s\nExpected %s\nGot %s\n", $reason, var_export($expected, true), var_export($actual, true)));
        exit(1);
    }
}

$reportedTotal = null;
$reportError = false;
$queries = [];
$fixture = [
    [
        new WC_Order('checkout', 'processing', 0, ['_wc_order_attribution_utm_source' => 'fb']),
        new WC_Order('store-api', 'completed', 7, [
            '_maruderm_analytics_checkout_identity' => 'signed_in',
            '_maruderm_analytics_social_source' => 'instagram',
            '_wc_order_attribution_utm_source' => 'facebook',
        ]),
        new WC_Order('rest-api', 'completed', 0, ['_wc_order_attribution_utm_source' => 'instagram']),
        new WC_Order('store-api', 'checkout-draft', 0, ['_wc_order_attribution_utm_source' => 'instagram']),
    ],
    [
        new WC_Order('checkout', 'completed', '0', ['_wc_order_attribution_referrer' => 'https://l.facebook.com/path']),
        new WC_Order('store-api', 'on-hold', 8, [
            '_wc_order_attribution_utm_source' => 'google',
            '_wc_order_attribution_referrer' => 'https://instagram.com/path',
        ]),
        new WC_Order('store-api', 'completed', null, ['_wc_order_attribution_referrer' => 'https://instagram.com.invalid/test']),
        new WC_Order('store-api', 'refunded', 0),
    ],
];
$zone = new DateTimeZone('Europe/Kyiv');
$day = new DateTimeImmutable('2026-03-29', $zone);
$report = new Maruderm\Analytics\AnalyticsOrderReport();
$actual = $report->get($day, $day);
exact($actual, [
    'state' => 'available',
    'buyers' => [
        'guest' => ['orders' => 3, 'completed' => 1],
        'accountLinked' => ['orders' => 2, 'completed' => 1],
        'signedIn' => ['orders' => 1, 'completed' => 1],
        'unknown' => ['orders' => 1, 'completed' => 1],
    ],
    'socials' => [
        ['site' => 'facebook', 'orders' => 2, 'completed' => 1],
        ['site' => 'instagram', 'orders' => 1, 'completed' => 1],
    ],
    'attribution' => ['attributedOrders' => 3, 'unattributedOrders' => 3],
], 'Website order cohorts, no guessed attribution, and actual Woo completed only');
exact(count($queries), 2, 'All query pages are read');
exact($queries[0]['paginate'], true, 'Woo API pagination active');
exact($queries[0]['date_created'], $day->getTimestamp() . '...' . ($day->getTimestamp() + 23 * 3600 - 1), 'Local DST boundary');
exact(in_array('wc-checkout-draft', $queries[0]['status'], true), false, 'Draft checkout excluded at source');
$reportedTotal = 6001;
exact($report->get($day, $day), ['state' => 'unavailable'], 'Over-cap fetch cannot look like zero or partial data');
$reportedTotal = null;
$reportError = true;
exact($report->get($day, $day), ['state' => 'unavailable'], 'Woo query error is distinguished from zero');
$reportError = false;
$fixture = [];
exact($report->get($day, $day)['buyers']['guest'], ['orders' => 0, 'completed' => 0], 'Available zero distinct from error');
exact(isset($report->get($day, $day)['buyers']['signedIn']), false, 'Historical signed-in data is explicitly unavailable when no identity markers exist.');
exact($report->get($day, $day->modify('+366 days')), ['state' => 'unavailable'], 'Maximum is 366 inclusive dates');
echo "Website order analytics checks passed.\n";
