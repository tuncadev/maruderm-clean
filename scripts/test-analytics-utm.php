<?php
/** Focused local attribution checks; uses only an in-memory event fixture. */
define('ARRAY_A', 'ARRAY_A');
function get_option(string $name): string { return $GLOBALS['schema']; }
function wp_parse_url(string $value, int $component): mixed { return parse_url($value, $component); }
function sanitize_key(string $value): string { return trim($value); }
function sanitize_text_field(string $value): string { return trim($value); }
function absint(mixed $value): int { return abs((int) $value); }
function current_time(string $type, bool $gmt): string { return '2026-11-25 08:00:00'; }

class wpdb {
    public string $prefix = 'fixture_';
    public array $inserted = [];
    public function __construct(private readonly PDO $fixture) {}
    public function prepare(string $sql, mixed ...$args): string {
        return preg_replace_callback('/%s/', fn () => $this->fixture->quote(array_shift($args)), $sql);
    }
    public function get_var(string $sql): int { return 0; }
    public function insert(string $table, array $row, array $formats): bool {
        $this->inserted = $row;
        if (count($row) !== count($formats)) {
            throw new RuntimeException('Insert formats must match fields.');
        }
        $columns = implode(', ', array_keys($row));
        $args = implode(', ', array_fill(0, count($row), '?'));
        return $this->fixture->prepare("INSERT INTO {$table} ({$columns}) VALUES ({$args})")->execute(array_values($row));
    }
    public function get_results(string $sql, string $format): array {
        return $this->fixture->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }
}

require __DIR__ . '/../wp-content/mu-plugins/maruderm-private-analytics/class-analytics-repository.php';
function check(bool $value, string $reason): void { if (!$value) { throw new RuntimeException($reason); } }
$fixture = new PDO('sqlite::memory:');
$fixture->exec("CREATE TABLE fixture_maruderm_analytics_events (
    id INTEGER PRIMARY KEY, occurred_at TEXT, session_hash TEXT, sequence_no INTEGER, event_type TEXT, path TEXT,
    referrer_path TEXT, referrer_host TEXT, object_type TEXT, object_id INTEGER, object_name TEXT, category_name TEXT,
    checkout_step TEXT, logged_in INTEGER, scroll_depth INTEGER, duration_ms INTEGER,
    utm_source TEXT DEFAULT '', utm_medium TEXT DEFAULT '', utm_campaign TEXT DEFAULT '', utm_id TEXT DEFAULT '', utm_content TEXT DEFAULT ''
)");
$db = new wpdb($fixture);
$repository = new Maruderm\Analytics\AnalyticsRepository($db);
$schema = '3';
$event = [
    'sessionId' => 'session-a', 'eventType' => 'page_view', 'path' => '/',
    'utm' => ['utm_source' => 'ig', 'utm_medium' => 'paid_social', 'utm_campaign' => 'Догляд | November', 'utm_id' => '123', 'utm_content' => '456', 'fbclid' => 'discard'],
];
$repository->record($event, false);
check($db->inserted['utm_campaign'] === 'Догляд | November' && !isset($db->inserted['fbclid']), 'Allowlisted labels only.');
$repository->record(array_replace($event, ['path' => '/catalog', 'utm' => array_replace($event['utm'], ['utm_content' => '789'])]), false);
$repository->record(array_replace($event, ['sessionId' => 'session-b']), false);
$repository->record(array_replace($event, ['sessionId' => 'session-c', 'eventType' => 'engagement']), false);
check(!isset($db->inserted['utm_source']), 'No UTM metadata on non-page events.');
$repository->record(array_replace($event, ['sessionId' => 'session-d', 'utm' => ['utm_source' => '{{site_source_name}}', 'utm_campaign' => 'person@example.com']]), false);
check(!isset($db->inserted['utm_source']) && !isset($db->inserted['utm_campaign']), 'Reject unexpanded macros and email addresses.');
$method = new ReflectionMethod($repository, 'utmCampaigns');
$rows = $method->invoke($repository, '2026-11-24 00:00:00');
check(count($rows) === 1 && (int) $rows[0]['sessions'] === 2 && $rows[0]['utm_content'] === '456', 'First tagged view wins; two sessions, not three views.');
check($method->invoke($repository, '2026-11-26 00:00:00') === [], 'Report respects the date window.');
$schema = '2';
$repository->record(array_replace($event, ['sessionId' => 'session-e']), false);
check(!isset($db->inserted['utm_id']), 'Older schema keeps collecting events without UTM metadata.');
function __(string $text, string $domain): string { return $text; }
function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
function esc_html_e(string $text, string $domain): void { echo esc_html($text); }
require __DIR__ . '/../wp-content/mu-plugins/maruderm-private-analytics/class-analytics-admin-page.php';
$admin = new ReflectionClass(Maruderm\Analytics\AnalyticsAdminPage::class);
ob_start();
$admin->getMethod('renderUtmCampaigns')->invoke($admin->newInstanceWithoutConstructor(), $rows);
$html = ob_get_clean();
check(str_contains($html, 'UTM campaigns') && str_contains($html, 'Ad ID / content')
    && str_contains($html, '<td>456</td>') && str_contains($html, '<td>2</td>'), 'Admin report displays the attributed ad and count.');
echo "Analytics UTM: 7 checks passed.\n";
