<?php

namespace Maruderm\Analytics;

use wpdb;

final class AnalyticsRepository
{
    public const SCHEMA_VERSION = '3';
    public const SCHEMA_VERSION_OPTION = 'maruderm_analytics_db_version';
    private const UTM_FIELDS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_id', 'utm_content'];
    private const PRODUCT_VIEWS_META = '_maruderm_product_views';

    public function __construct(private readonly wpdb $database)
    {
    }

    public function tableName(): string
    {
        return $this->database->prefix . 'maruderm_analytics_events';
    }

    public function install(): bool
    {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = $this->tableName();
        $collate = $this->database->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            occurred_at datetime NOT NULL,
            session_hash char(64) NOT NULL,
            sequence_no int(10) unsigned NOT NULL DEFAULT 0,
            event_type varchar(32) NOT NULL,
            path varchar(255) NOT NULL DEFAULT '',
            referrer_path varchar(255) NOT NULL DEFAULT '',
            referrer_host varchar(191) NOT NULL DEFAULT '',
            utm_source varchar(80) NOT NULL DEFAULT '',
            utm_medium varchar(80) NOT NULL DEFAULT '',
            utm_campaign varchar(160) NOT NULL DEFAULT '',
            utm_id varchar(80) NOT NULL DEFAULT '',
            utm_content varchar(80) NOT NULL DEFAULT '',
            object_type varchar(24) NOT NULL DEFAULT '',
            object_id bigint(20) unsigned NOT NULL DEFAULT 0,
            object_name varchar(191) NOT NULL DEFAULT '',
            category_name varchar(191) NOT NULL DEFAULT '',
            checkout_step varchar(32) NOT NULL DEFAULT '',
            logged_in tinyint(1) unsigned NOT NULL DEFAULT 0,
            scroll_depth tinyint(3) unsigned NOT NULL DEFAULT 0,
            duration_ms int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY occurred_at (occurred_at),
            KEY session_hash (session_hash),
            KEY session_sequence (session_hash, sequence_no),
            KEY event_type (event_type),
            KEY object_lookup (object_type, object_id),
            KEY checkout_step (checkout_step)
        ) {$collate};";

        dbDelta($sql);
        $columns = $this->database->get_col("SHOW COLUMNS FROM {$table}");

        return $this->database->last_error === '' && array_diff(self::UTM_FIELDS, $columns) === [];
    }

    private function supportsUtm(): bool
    {
        return get_option(self::SCHEMA_VERSION_OPTION) === self::SCHEMA_VERSION;
    }

    /** Store only allowlisted labels, never the full query string. */
    private function cleanUtm(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }

        $values = [];
        foreach (self::UTM_FIELDS as $field) {
            $raw = $input[$field] ?? null;
            if (! is_string($raw) || strlen($raw) > 640) {
                continue;
            }

            $value = trim($raw);
            $pattern = $field === 'utm_campaign'
                ? '/\A[\p{L}\p{M}\p{N}][\p{L}\p{M}\p{N} ._,:|+()&-]{0,159}\z/u'
                : '/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,79}\z/';
            if (preg_match($pattern, $value) === 1) {
                $values[$field] = $value;
            }
        }

        return $values;
    }

    /** @param array<string, mixed> $event */
    public function record(array $event, bool $loggedIn): ?int
    {
        $sessionHash = hash('sha256', (string) $event['sessionId']);
        $eventType = sanitize_key((string) $event['eventType']);
        $objectId = absint($event['objectId'] ?? 0);

        if ($eventType === 'product_view' && $objectId > 0 && $this->hasRecentProductView($sessionHash, $objectId)) {
            return $this->productViews($objectId);
        }

        if ($this->hasRapidDuplicate($sessionHash, $eventType, (string) ($event['path'] ?? ''), (string) ($event['checkoutStep'] ?? ''))) {
            return null;
        }

        $utm = $eventType === 'page_view' && $this->supportsUtm()
            ? $this->cleanUtm($event['utm'] ?? null)
            : [];
        $inserted = $this->database->insert(
            $this->tableName(),
            [
                'occurred_at' => current_time('mysql', true),
                'session_hash' => $sessionHash,
                'sequence_no' => min(100000, absint($event['sequenceNo'] ?? 0)),
                'event_type' => $eventType,
                'path' => $this->cleanPath((string) ($event['path'] ?? '')),
                'referrer_path' => $this->cleanOptionalPath((string) ($event['referrerPath'] ?? '')),
                'referrer_host' => $this->cleanHost((string) ($event['referrerHost'] ?? '')),
                'object_type' => sanitize_key((string) ($event['objectType'] ?? '')),
                'object_id' => $objectId,
                'object_name' => sanitize_text_field((string) ($event['objectName'] ?? '')),
                'category_name' => sanitize_text_field((string) ($event['categoryName'] ?? '')),
                'checkout_step' => sanitize_key((string) ($event['checkoutStep'] ?? '')),
                'logged_in' => $loggedIn ? 1 : 0,
                'scroll_depth' => min(100, absint($event['scrollDepth'] ?? 0)),
                'duration_ms' => min(3600000, absint($event['durationMs'] ?? 0)),
                ...$utm,
            ],
            ['%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%d', ...array_fill(0, count($utm), '%s')]
        );

        if ($inserted && $eventType === 'product_view' && $objectId > 0) {
            $count = $this->productViews($objectId) + 1;
            update_post_meta($objectId, self::PRODUCT_VIEWS_META, $count);

            return $count;
        }

        return null;
    }

    public function productViews(int $productId): int
    {
        return max(0, (int) get_post_meta($productId, self::PRODUCT_VIEWS_META, true));
    }

    public function purgeExpired(int $days = 90): int
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS * $days);

        return (int) $this->database->query(
            $this->database->prepare("DELETE FROM {$this->tableName()} WHERE occurred_at < %s", $cutoff)
        );
    }

    /** Sessions belong to their earliest retained event, grouped in Kyiv time without MySQL timezone tables. */
    public function sessionHeatmap(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $utc = new \DateTimeZone('UTC');
        $zone = new \DateTimeZone('Europe/Kyiv');
        $start = $from->setTimezone($utc)->format('Y-m-d H:i:s');
        $until = $to->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        $now = gmdate('Y-m-d H:i:s');
        $rows = $this->database->get_results($this->database->prepare(
            "SELECT DATE_FORMAT(started_at, '%%Y-%%m-%%d %%H:00:00') AS hour, COUNT(*) AS visits
             FROM (SELECT MIN(occurred_at) AS started_at FROM {$this->tableName()}
                   WHERE occurred_at <= %s GROUP BY session_hash
                   HAVING MIN(occurred_at) >= %s AND MIN(occurred_at) < %s) AS sessions
             GROUP BY hour ORDER BY hour",
            $now, $start, $until
        ), ARRAY_A);
        if ($this->database->last_error !== '' || ! is_array($rows)) {
            throw new \RuntimeException('Analytics query failed.');
        }
        $cells = array_fill(0, 7, array_fill(0, 24, 0));
        foreach ($rows as $row) {
            $time = (new \DateTimeImmutable($row['hour'], $utc))->setTimezone($zone);
            $cells[(int) $time->format('N') - 1][(int) $time->format('G')] += (int) $row['visits'];
        }
        $availableFrom = (new \DateTimeImmutable('-90 days', $utc))->setTimezone($zone)->modify('+1 day')->format('Y-m-d');
        return ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'timezone' => 'Europe/Kyiv',
            'metric' => 'recorded_sessions', 'availableFrom' => $availableFrom, 'partial' => $from->format('Y-m-d') < $availableFrom,
            'cells' => $cells];
    }

    public function checkoutSocialSource(string $session): ?string
    {
        if (!preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $session) || !$this->supportsUtm()) {
            return null;
        }
        $hash = hash('sha256', $session);
        $since = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS);
        $table = $this->tableName();
        $previous = $this->database->suppress_errors(true);
        try {
            $source = $this->database->get_var($this->database->prepare(
                "SELECT utm_source FROM {$table} WHERE session_hash = %s AND occurred_at >= %s AND event_type = 'page_view' AND utm_source <> '' ORDER BY sequence_no, id LIMIT 1",
                $hash, $since
            ));
            if (is_string($source) && $source !== '') {
                return AnalyticsSocialSource::normalize($source);
            }
            $referrer = $this->database->get_var($this->database->prepare(
                "SELECT referrer_host FROM {$table} WHERE session_hash = %s AND occurred_at >= %s AND event_type = 'page_view' AND referrer_host <> '' ORDER BY sequence_no, id LIMIT 1",
                $hash, $since
            ));
            return is_string($referrer) ? AnalyticsSocialSource::normalize($referrer) : null;
        } finally {
            $this->database->suppress_errors($previous);
        }
    }

    public function websiteReport(\DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        return (new AnalyticsWebsiteReport($this->database, $this->tableName()))->get($start, $end);
    }

    /** @return array<string, mixed> */
    public function report(int $days): array
    {
        $table = $this->tableName();
        $since = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS * $days);
        $where = $this->database->prepare('occurred_at >= %s', $since);
        $sessions = (int) $this->database->get_var("SELECT COUNT(DISTINCT session_hash) FROM {$table} WHERE {$where}");
        $pageViews = (int) $this->database->get_var("SELECT COUNT(*) FROM {$table} WHERE {$where} AND event_type = 'page_view'");
        $engaged = (int) $this->database->get_var("SELECT COUNT(DISTINCT session_hash) FROM {$table} WHERE {$where} AND event_type IN ('engagement', 'scroll_depth', 'product_view', 'add_to_cart', 'checkout_started', 'checkout_step', 'checkout_completed')");

        return [
            'days' => $days,
            'sessions' => $sessions,
            'page_views' => $pageViews,
            'engaged_sessions' => $engaged,
            'bounce_rate' => $sessions > 0 ? round((($sessions - $engaged) / $sessions) * 100, 1) : 0,
            'product_views' => $this->eventCount($where, 'product_view'),
            'add_to_cart' => $this->eventCount($where, 'add_to_cart'),
            'checkout_started' => $this->eventCount($where, 'checkout_started'),
            'checkout_completed' => $this->eventCount($where, 'checkout_completed'),
            'top_pages' => $this->topRows($where, 'page_view', 'path'),
            'top_products' => $this->topRows($where, 'product_view', 'object_name'),
            'top_categories' => $this->topRows($where, 'category_view', 'category_name'),
            'checkout_steps' => $this->topRows($where, 'checkout_step', 'checkout_step', 10),
            'scroll_depth' => $this->scrollRows($where),
            'login_split' => $this->loginRows($where),
            'utm_campaigns' => $this->supportsUtm() ? $this->utmCampaigns($since) : [],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function utmCampaigns(string $since): array
    {
        $table = $this->tableName();
        $columns = implode(', ', self::UTM_FIELDS);

        // Attribute each session once to its first tagged page view within the selected period.
        return $this->database->get_results($this->database->prepare(
            "SELECT {$columns}, COUNT(*) AS sessions
             FROM {$table}
             INNER JOIN (
                 SELECT MIN(id) AS first_tagged_event_id FROM {$table}
                 WHERE occurred_at >= %s AND event_type = 'page_view'
                   AND (utm_source <> '' OR utm_medium <> '' OR utm_campaign <> '' OR utm_id <> '' OR utm_content <> '')
                 GROUP BY session_hash
             ) AS attribution ON attribution.first_tagged_event_id = {$table}.id
             GROUP BY {$columns}
             ORDER BY sessions DESC, {$columns} LIMIT 100",
            $since
        ), ARRAY_A) ?? [];
    }

    /** @return array<int, array<string, mixed>> */
    public function journey(string $sessionHash, int $days): array
    {
        if (! preg_match('/^[a-f0-9]{64}$/', $sessionHash)) {
            return [];
        }

        $since = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS * $days);

        return $this->database->get_results($this->database->prepare(
            "SELECT occurred_at, sequence_no, event_type, path, referrer_path, referrer_host, object_name, category_name, checkout_step, scroll_depth, duration_ms, logged_in FROM {$this->tableName()} WHERE session_hash = %s AND occurred_at >= %s ORDER BY sequence_no ASC, id ASC",
            $sessionHash,
            $since
        ), ARRAY_A);
    }

    private function hasRecentProductView(string $sessionHash, int $productId): bool
    {
        $table = $this->tableName();
        $since = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS);

        return (bool) $this->database->get_var($this->database->prepare(
            "SELECT id FROM {$table} WHERE event_type = 'product_view' AND session_hash = %s AND object_id = %d AND occurred_at >= %s LIMIT 1",
            $sessionHash,
            $productId,
            $since
        ));
    }

    private function hasRapidDuplicate(string $sessionHash, string $eventType, string $path, string $checkoutStep): bool
    {
        $table = $this->tableName();
        $since = gmdate('Y-m-d H:i:s', time() - 5);

        return (bool) $this->database->get_var($this->database->prepare(
            "SELECT id FROM {$table} WHERE session_hash = %s AND event_type = %s AND path = %s AND checkout_step = %s AND occurred_at >= %s LIMIT 1",
            $sessionHash,
            $eventType,
            $this->cleanPath($path),
            sanitize_key($checkoutStep),
            $since
        ));
    }

    private function cleanPath(string $path): string
    {
        $path = (string) wp_parse_url($path, PHP_URL_PATH);
        $path = '/' . ltrim($path, '/');

        return substr(sanitize_text_field($path), 0, 255);
    }

    private function cleanOptionalPath(string $path): string
    {
        return $path === '' ? '' : $this->cleanPath($path);
    }

    private function cleanHost(string $host): string
    {
        $host = strtolower(sanitize_text_field($host));

        return preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9][a-z0-9-]{0,61}[a-z0-9]$/', $host)
            ? substr($host, 0, 191)
            : '';
    }

    private function eventCount(string $where, string $eventType): int
    {
        return (int) $this->database->get_var(
            $this->database->prepare("SELECT COUNT(*) FROM {$this->tableName()} WHERE {$where} AND event_type = %s", $eventType)
        );
    }

    /** @return array<int, array<string, mixed>> */
    private function topRows(string $where, string $eventType, string $column, int $limit = 8): array
    {
        $allowed = ['path', 'object_name', 'category_name', 'checkout_step'];
        if (! in_array($column, $allowed, true)) {
            return [];
        }

        return $this->database->get_results(
            $this->database->prepare(
                "SELECT {$column} AS label, COUNT(*) AS total FROM {$this->tableName()} WHERE {$where} AND event_type = %s AND {$column} <> '' GROUP BY {$column} ORDER BY total DESC LIMIT %d",
                $eventType,
                $limit
            ),
            ARRAY_A
        );
    }

    /** @return array<int, array<string, mixed>> */
    private function scrollRows(string $where): array
    {
        return $this->database->get_results(
            "SELECT scroll_depth AS label, COUNT(DISTINCT session_hash) AS total FROM {$this->tableName()} WHERE {$where} AND event_type = 'scroll_depth' GROUP BY scroll_depth ORDER BY scroll_depth ASC",
            ARRAY_A
        );
    }

    /** @return array<int, array<string, mixed>> */
    private function loginRows(string $where): array
    {
        return $this->database->get_results(
            "SELECT logged_in AS label, COUNT(DISTINCT session_hash) AS total FROM {$this->tableName()} WHERE {$where} GROUP BY logged_in ORDER BY logged_in ASC",
            ARRAY_A
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function sessions(AnalyticsSessionFilter $filter, int $limit, int $offset = 0): array
    {
        // The filter SQL is already prepared; re-preparing it would mangle its literals.
        return $this->database->get_results(
            $this->sessionsSql($filter) . ' ORDER BY ended_at DESC, session_hash ASC LIMIT ' . absint($limit) . ' OFFSET ' . absint($offset),
            ARRAY_A
        );
    }

    public function countSessions(AnalyticsSessionFilter $filter): int
    {
        return (int) $this->database->get_var("SELECT COUNT(*) FROM ({$this->sessionsSql($filter)}) AS filtered_sessions");
    }

    private function sessionsSql(AnalyticsSessionFilter $filter): string
    {
        return "SELECT session_hash, MAX(logged_in) AS logged_in, MIN(occurred_at) AS started_at, MAX(occurred_at) AS ended_at, COUNT(*) AS actions, COUNT(DISTINCT path) AS pages, SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(path, '') ORDER BY sequence_no ASC, id ASC SEPARATOR '||'), '||', 1) AS entry_path, SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(path, '') ORDER BY sequence_no DESC, id DESC SEPARATOR '||'), '||', 1) AS exit_path, SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(referrer_host, '') ORDER BY sequence_no ASC, id ASC SEPARATOR '||'), '||', 1) AS referrer_host FROM {$this->tableName()} WHERE {$filter->whereSql($this->database)} GROUP BY session_hash {$filter->havingSql($this->database)}";
    }
}
