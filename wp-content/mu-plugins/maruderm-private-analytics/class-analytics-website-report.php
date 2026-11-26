<?php

namespace Maruderm\Analytics;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use wpdb;

/** Only aggregates leave WordPress. A session is counted once per dimension in the selected window. */
final class AnalyticsWebsiteReport
{
    public const BREAKDOWN_LIMIT = 50;
    private const CAMPAIGN_PATH_LIMIT = 5;
    private const CAMPAIGN_COUNTS = ['pageViews', 'onePage', 'twoPages', 'threePlusPages', 'bounces', 'productViews', 'addToCart'];

    public function __construct(private readonly wpdb $database, private readonly string $table) {}

    public function get(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if (get_option(AnalyticsRepository::SCHEMA_VERSION_OPTION) !== AnalyticsRepository::SCHEMA_VERSION) {
            throw new RuntimeException('Analytics schema not ready.');
        }

        $zone = new DateTimeZone('Europe/Kyiv');
        $utc = new DateTimeZone('UTC');
        // Hourly retention can leave part of the oldest date missing; report full dates only.
        $availableFrom = (new DateTimeImmutable('-90 days', $utc))->setTimezone($zone)->setTime(0, 0)->modify('+1 day');
        $effectiveFrom = max($from, $availableFrom);
        $until = min($to->modify('+1 day'), new DateTimeImmutable('now', $utc));
        $startUtc = $effectiveFrom->setTimezone($utc)->format('Y-m-d H:i:s');
        $endUtc = $until->setTimezone($utc)->format('Y-m-d H:i:s');
        $session = $this->database->prepare(
            "SELECT MIN(occurred_at) AS started, MIN(CASE WHEN event_type = 'page_view' THEN id END) AS first_page,
             MIN(CASE WHEN event_type = 'page_view' AND
                  (utm_source <> '' OR utm_medium <> '' OR utm_campaign <> '' OR utm_id <> '' OR utm_content <> '') THEN id END) AS first_utm,
             SUM(event_type = 'page_view') AS page_views, MAX(event_type <> 'page_view') AS engaged,
             MAX(event_type IN ('engagement', 'scroll_depth', 'add_to_cart', 'checkout_started', 'checkout_step',
                  'checkout_completed')) AS meaningful_activity,
             MAX(event_type = 'product_view') AS product_view, MAX(event_type = 'add_to_cart') AS add_to_cart,
             MAX(event_type = 'checkout_started') AS checkout_started, MAX(event_type = 'checkout_completed') AS checkout_completed
             FROM {$this->table} WHERE occurred_at >= %s AND occurred_at < %s GROUP BY session_hash",
            $startUtc,
            $endUtc
        );
        $groups = "FROM ({$session}) AS cohorts";
        $tagged = "{$groups} INNER JOIN {$this->table} AS tag ON tag.id = cohorts.first_utm";
        $pages = "{$groups} INNER JOIN {$this->table} AS landing ON landing.id = cohorts.first_page";
        $source = "COALESCE(NULLIF(tag.utm_source, ''), NULLIF(landing.referrer_host, ''), '')";
        $medium = "COALESCE(NULLIF(tag.utm_medium, ''), CASE WHEN landing.referrer_host <> '' THEN 'referral' ELSE '' END, '')";
        $cap = self::BREAKDOWN_LIMIT;
        $counts = $this->rows("SELECT COUNT(*) AS sessions, SUM(page_views) AS pageViews, SUM(engaged) AS engaged,
            SUM(first_utm IS NOT NULL) AS tagged, SUM(product_view) AS productViews, SUM(add_to_cart) AS addToCart,
            SUM(checkout_started) AS checkoutStarted, SUM(checkout_completed) AS checkoutCompleted {$groups}")[0];
        $daily = [];
        for ($day = $effectiveFrom; $day <= $to; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $daily[$date] = ['date' => $date, 'sessions' => 0, 'tagged' => 0];
        }
        foreach ($this->rows("SELECT SUBSTRING(started, 1, 13) AS hour, COUNT(*) AS sessions,
             SUM(first_utm IS NOT NULL) AS tagged {$groups} GROUP BY SUBSTRING(started, 1, 13)") as $row) {
            // Group by hour in UTC, then fold into Kyiv days without assuming MySQL timezone tables.
            $date = (new DateTimeImmutable($row['hour'] . ':00:00', $utc))->setTimezone($zone)->format('Y-m-d');
            if (isset($daily[$date])) {
                $daily[$date]['sessions'] += (int) $row['sessions'];
                $daily[$date]['tagged'] += (int) $row['tagged'];
            }
        }
        $channels = $this->rows("SELECT {$source} AS source, {$medium} AS medium, COUNT(*) AS sessions,
            SUM(cohorts.checkout_started) AS checkoutStarted, SUM(cohorts.checkout_completed) AS checkoutCompleted {$groups}
            LEFT JOIN {$this->table} AS tag ON tag.id = cohorts.first_utm
            LEFT JOIN {$this->table} AS landing ON landing.id = cohorts.first_page
            GROUP BY 1, 2 ORDER BY sessions DESC, 1, 2 LIMIT {$cap}");
        // This is a dedicated aggregation, not a subset of the top 50 general traffic sources.
        $site = AnalyticsSocialSource::caseSql($source);
        $socials = $this->rows("SELECT {$site} AS site, COUNT(*) AS sessions {$groups}
            LEFT JOIN {$this->table} AS tag ON tag.id = cohorts.first_utm
            LEFT JOIN {$this->table} AS landing ON landing.id = cohorts.first_page
            GROUP BY 1 HAVING site IS NOT NULL ORDER BY sessions DESC, site");
        // Do not export account and order identifiers from private route segments.
        $path = "CASE
            WHEN landing.path LIKE '/account/%' OR landing.path LIKE '/ru/account/%' THEN '/account'
            WHEN landing.path LIKE '/shop-checkout/%' OR landing.path LIKE '/ru/shop-checkout/%' THEN '/shop-checkout'
            WHEN landing.path LIKE '/checkout/%' OR landing.path LIKE '/ru/checkout/%' THEN '/checkout'
            ELSE landing.path END";
        $landingPages = $this->rows("SELECT {$path} AS path, COUNT(*) AS sessions,
            SUM(cohorts.add_to_cart) AS addToCart, SUM(cohorts.checkout_started) AS checkoutStarted {$pages}
            WHERE landing.path <> '' GROUP BY 1 ORDER BY sessions DESC, 1 LIMIT {$cap}");
        $campaigns = $this->campaigns($session, $startUtc, $endUtc);

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'timezone' => $zone->getName(),
            'availableFrom' => $availableFrom->format('Y-m-d'),
            'partial' => $effectiveFrom > $from,
            'summary' => array_map('intval', $counts),
            'daily' => array_values($daily),
            'channels' => $this->castCounts($channels, ['sessions', 'checkoutStarted', 'checkoutCompleted']),
            'socials' => $this->castCounts($socials, ['sessions']),
            'landingPages' => $this->castCounts($landingPages, ['sessions', 'addToCart', 'checkoutStarted']),
            'campaigns' => $campaigns,
        ];
    }

    private function campaigns(string $session, string $startUtc, string $endUtc): array
    {
        $cap = self::BREAKDOWN_LIMIT;
        $tagFields = 'utm_source, utm_medium, utm_campaign, utm_id, utm_content';
        $group = 'tag.' . str_replace(', ', ', tag.', $tagFields);
        $base = "WITH cohorts AS ({$session}), top_campaigns AS (
            SELECT {$group}, MIN(cohorts.first_utm) AS campaign_key, COUNT(*) AS sessions,
                SUM(cohorts.checkout_started) AS checkoutStarted, SUM(cohorts.checkout_completed) AS checkoutCompleted,
                SUM(cohorts.page_views) AS pageViews, SUM(cohorts.page_views = 1) AS onePage,
                SUM(cohorts.page_views = 2) AS twoPages, SUM(cohorts.page_views >= 3) AS threePlusPages,
                SUM(cohorts.page_views = 1 AND cohorts.meaningful_activity = 0) AS bounces,
                SUM(cohorts.product_view) AS productViews, SUM(cohorts.add_to_cart) AS addToCart
            FROM cohorts INNER JOIN {$this->table} AS tag ON tag.id = cohorts.first_utm
            GROUP BY {$group} ORDER BY sessions DESC, {$group} LIMIT {$cap}
        )";
        $campaigns = $this->rows("{$base}
            SELECT utm_source AS source, utm_medium AS medium, utm_campaign AS campaign,
                utm_id AS campaignId, utm_content AS adId, campaign_key, sessions,
                checkoutStarted, checkoutCompleted, pageViews, onePage, twoPages, threePlusPages, bounces, productViews, addToCart
            FROM top_campaigns ORDER BY sessions DESC, {$tagFields}");
        if ($campaigns === []) {
            return [];
        }

        // Use the same session/date cohort as the counts. A reload is a page view,
        // but skip repeated landing paths when choosing the first onward destination.
        $next = $this->database->prepare(
            "SELECT candidate.path FROM {$this->table} AS candidate
             WHERE candidate.session_hash = tagged.session_hash AND candidate.id > landing.id
                 AND candidate.event_type = 'page_view' AND candidate.path <> '' AND candidate.path <> landing.path
                 AND candidate.occurred_at >= %s AND candidate.occurred_at < %s
             ORDER BY candidate.id LIMIT 1",
            $startUtc,
            $endUtc
        );
        $match = implode(' AND ', array_map(static fn (string $field): string => "tag.{$field} = campaign.{$field}", explode(', ', $tagFields)));
        $masked = $this->campaignPath('raw_path');
        $pathLimit = self::CAMPAIGN_PATH_LIMIT;
        $paths = $this->rows("{$base}, tagged AS (
            SELECT campaign.campaign_key, tag.session_hash, cohorts.first_page
            FROM cohorts INNER JOIN {$this->table} AS tag ON tag.id = cohorts.first_utm
            INNER JOIN top_campaigns AS campaign ON {$match}
        ), session_paths AS (
            SELECT tagged.campaign_key, landing.path AS entry_path, ({$next}) AS next_path
            FROM tagged INNER JOIN {$this->table} AS landing ON landing.id = tagged.first_page
        ), details AS (
            SELECT campaign_key, 'landingPages' AS kind, entry_path AS raw_path FROM session_paths
            UNION ALL
            SELECT campaign_key, 'nextPages' AS kind, next_path AS raw_path FROM session_paths
        ), counts AS (
            SELECT campaign_key, kind, {$masked} AS path, COUNT(*) AS sessions
            FROM details WHERE raw_path IS NOT NULL AND raw_path <> '' GROUP BY campaign_key, kind, {$masked}
        ), ranked AS (
            SELECT campaign_key, kind, path, sessions,
                ROW_NUMBER() OVER (PARTITION BY campaign_key, kind ORDER BY sessions DESC, path) AS position_no
            FROM counts
        )
        SELECT campaign_key, kind, path, sessions FROM ranked WHERE position_no <= {$pathLimit}
        ORDER BY campaign_key, kind, position_no");

        $byCampaign = [];
        foreach ($paths as $row) {
            $byCampaign[$row['campaign_key']][$row['kind']][] = [
                'path' => $row['path'], 'sessions' => (int) $row['sessions'],
            ];
        }
        foreach ($campaigns as &$row) {
            $details = [];
            foreach (self::CAMPAIGN_COUNTS as $field) {
                $details[$field] = (int) $row[$field];
                unset($row[$field]);
            }
            foreach (['landingPages', 'nextPages'] as $kind) {
                $details[$kind] = $byCampaign[$row['campaign_key']][$kind] ?? [];
            }
            unset($row['campaign_key']);
            $row['details'] = $details;
        }
        unset($row);

        return $this->castCounts($campaigns, ['sessions', 'checkoutStarted', 'checkoutCompleted']);
    }

    private function campaignPath(string $column): string
    {
        // Publish storefront routes, not identifiers on a private or unrecognized route.
        $public = ['/catalog', '/tovar', '/ru/catalog', '/ru/tovar'];
        $publicChildren = implode(' OR ', array_map(static fn (string $path): string => "{$column} LIKE '{$path}/%'", $public));
        $privateBranches = ['account', 'cart', 'checkout', 'shop-checkout', 'login'];
        $cases = '';
        foreach (['', '/ru'] as $locale) {
            foreach ($privateBranches as $branch) {
                $path = "{$locale}/{$branch}";
                $cases .= " WHEN {$column} = '{$path}' OR {$column} LIKE '{$path}/%' THEN '{$path}'";
            }
        }

        return "CASE
            WHEN {$column} IN ('/', '/ru', '/catalog', '/ru/catalog') OR {$publicChildren} THEN {$column}
            {$cases}
            ELSE '(other)' END";
    }

    private function rows(string $sql): array
    {
        $rows = $this->database->get_results($sql, ARRAY_A);
        if ($this->database->last_error !== '' || !is_array($rows)) {
            throw new RuntimeException('Website report query failed.');
        }

        return $rows;
    }

    private function castCounts(array $rows, array $fields): array
    {
        foreach ($rows as &$row) {
            foreach ($fields as $field) {
                $row[$field] = (int) $row[$field];
            }
        }

        return $rows;
    }
}
