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
        $session = $this->database->prepare(
            "SELECT MIN(occurred_at) AS started, MIN(CASE WHEN event_type = 'page_view' THEN id END) AS first_page,
             MIN(CASE WHEN event_type = 'page_view' AND
                  (utm_source <> '' OR utm_medium <> '' OR utm_campaign <> '' OR utm_id <> '' OR utm_content <> '') THEN id END) AS first_utm,
             SUM(event_type = 'page_view') AS page_views, MAX(event_type <> 'page_view') AS engaged,
             MAX(event_type = 'product_view') AS product_view, MAX(event_type = 'add_to_cart') AS add_to_cart,
             MAX(event_type = 'checkout_started') AS checkout_started, MAX(event_type = 'checkout_completed') AS checkout_completed
             FROM {$this->table} WHERE occurred_at >= %s AND occurred_at < %s GROUP BY session_hash",
            $effectiveFrom->setTimezone($utc)->format('Y-m-d H:i:s'),
            $until->setTimezone($utc)->format('Y-m-d H:i:s')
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
        $campaigns = $this->rows("SELECT tag.utm_source AS source, tag.utm_medium AS medium,
            tag.utm_campaign AS campaign, tag.utm_id AS campaignId, tag.utm_content AS adId, COUNT(*) AS sessions,
            SUM(cohorts.checkout_started) AS checkoutStarted, SUM(cohorts.checkout_completed) AS checkoutCompleted
            {$tagged} GROUP BY 1, 2, 3, 4, 5 ORDER BY sessions DESC, 1, 2, 3, 4, 5 LIMIT {$cap}");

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
            'campaigns' => $this->castCounts($campaigns, ['sessions', 'checkoutStarted', 'checkoutCompleted']),
        ];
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
