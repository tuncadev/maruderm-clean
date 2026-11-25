<?php

define('ARRAY_A', 'array');
function get_option(string $option): string { return '3'; }

class wpdb {
    public string $last_error = '';
    public function __construct(private readonly PDO $database) {}
    public function prepare(string $sql, mixed ...$arguments): string {
        return preg_replace_callback('/%s/', function () use (&$arguments): string {
            return $this->database->quote(array_shift($arguments));
        }, $sql);
    }
    public function get_results(string $sql, string $format): array {
        return $this->database->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }
}

require __DIR__ . '/../wp-content/mu-plugins/maruderm-private-analytics/class-analytics-repository.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-private-analytics/class-analytics-social-source.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-private-analytics/class-analytics-website-report.php';
function check(bool $result, string $label): void { if (!$result) { throw new RuntimeException($label); } }

$fixture = new PDO('sqlite::memory:');
$fixture->exec("CREATE TABLE events (id INTEGER PRIMARY KEY, occurred_at TEXT, session_hash TEXT, event_type TEXT,
    path TEXT, referrer_host TEXT, utm_source TEXT, utm_medium TEXT, utm_campaign TEXT, utm_id TEXT, utm_content TEXT)");
$zone = new DateTimeZone('Europe/Kyiv');
$utc = new DateTimeZone('UTC');
$day = (new DateTimeImmutable('yesterday', $zone));
$from = $day->setTime(0, 0);
$start = $from->setTimezone($utc)->format('Y-m-d H:i:s');
$before = $from->modify('-1 second')->setTimezone($utc)->format('Y-m-d H:i:s');

$insert = $fixture->prepare('INSERT INTO events VALUES (NULL,?,?,?,?,?,?,?,?,?,?)');
$event = static function (string $session, string $type, string $path, string $host = '', array $tags = [], ?string $date = null) use ($insert, $start): void {
    $insert->execute([$date ?? $start, $session, $type, $path, $host, ...array_pad($tags, 5, '')]);
};
$first = ['ig', 'paid_social', 'Campaign fixture', '123456789012345670', '123456789012345671'];
$second = ['ig', 'paid_social', 'Campaign fixture', '123456789012345670', '123456789012345672'];
$event('outside', 'page_view', '/', '', $first, $before);
$event('session-a', 'page_view', '/catalog');
$event('session-a', 'page_view', '/catalog', '', $first);
$event('session-a', 'page_view', '/catalog/face', '', $second);
$event('session-a', 'add_to_cart', '/catalog/face');
$event('session-a', 'checkout_started', '/checkout');
$event('session-a', 'checkout_completed', '/checkout/success');
$event('session-a', 'checkout_completed', '/checkout/success');
$event('session-b', 'page_view', '/catalog', '', $second);
$event('session-c', 'page_view', '/ru/account/orders/12345', 'partner.example.test');

$report = (new Maruderm\Analytics\AnalyticsWebsiteReport(new wpdb($fixture), 'events'))->get($from, $day);
check($report['summary']['sessions'] === 3 && $report['summary']['pageViews'] === 5, 'Counts use unique in-window sessions and page views.');
check($report['summary']['tagged'] === 2 && $report['summary']['engaged'] === 1 && $report['summary']['checkoutCompleted'] === 1, 'Funnel and consented tagged sessions count separately.');
check($report['daily'] === [['date' => $day->format('Y-m-d'), 'sessions' => 3, 'tagged' => 2]], 'A Kyiv midnight maps to the right local date.');
check(array_column($report['campaigns'], 'adId') === [$first[4], $second[4]], 'Neighboring 18-digit ad IDs remain exact with one attribution per session.');
check(array_column($report['campaigns'], 'sessions') === [1, 1], 'Repeated or changed tags in one session do not inflate campaign counts.');
check($report['landingPages'][0]['path'] === '/catalog' && $report['landingPages'][0]['sessions'] === 2 && in_array('/account', array_column($report['landingPages'], 'path'), true), 'Landing breakdown counts sessions and masks private path IDs.');
check($report['channels'][1]['source'] === 'partner.example.test' && $report['channels'][1]['medium'] === 'referral', 'Uses referrer where attribution tags are absent.');
check(!str_contains(json_encode($report), 'session-a') && !str_contains(json_encode($report), '/orders/12345'), 'Session and order data do not appear in the aggregate response.');
check($report['socials'] === [['site' => 'instagram', 'sessions' => 2]], 'Social traffic counts actual tagged sessions separately from general sources.');
check(Maruderm\Analytics\AnalyticsSocialSource::normalize('l.facebook.com') === 'facebook' && Maruderm\Analytics\AnalyticsSocialSource::normalize('fakefacebook.com') === null, 'Exact social domains or aliases only.');
check($report['channels'][0]['checkoutStarted'] === 1 && $report['channels'][0]['checkoutCompleted'] === 1
    && $report['channels'][1]['checkoutCompleted'] === 0, 'Source confirmation counts sessions once even on repeated confirmation views.');
echo "Website report: 11 aggregate checks passed.\n";
