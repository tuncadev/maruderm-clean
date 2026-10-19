<?php

namespace Maruderm\Analytics;

use wpdb;

/**
 * Date range (UTC calendar days) and traffic source filter for session journeys.
 *
 * Shared by the dashboard list and the CSV export so both return the same sessions.
 */
final class AnalyticsSessionFilter
{
    public const RETENTION_DAYS = 90;

    private function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly string $source
    ) {
    }

    /** @param array<string, mixed> $query Raw $_GET/$_POST values. */
    public static function fromRequest(array $query, int $defaultDays): self
    {
        $today = gmdate('Y-m-d');
        $oldest = gmdate('Y-m-d', time() - DAY_IN_SECONDS * self::RETENTION_DAYS);
        $from = self::date($query['from'] ?? '') ?? gmdate('Y-m-d', time() - DAY_IN_SECONDS * $defaultDays);
        $to = self::date($query['to'] ?? '') ?? $today;
        $source = sanitize_key((string) ($query['source'] ?? ''));

        $from = max($oldest, min($from, $today));
        $to = max($from, min($to, $today));

        return new self($from, $to, AnalyticsTrafficSource::isValid($source) ? $source : '');
    }

    /** Row-level condition on the events table. */
    public function whereSql(wpdb $database): string
    {
        return $database->prepare(
            'occurred_at >= %s AND occurred_at < %s',
            $this->from . ' 00:00:00',
            gmdate('Y-m-d', strtotime($this->to . ' +1 day')) . ' 00:00:00'
        );
    }

    /** Session-level condition applied to the aggregated referrer_host alias. */
    public function havingSql(wpdb $database): string
    {
        return $this->source === '' ? '' : 'HAVING ' . AnalyticsTrafficSource::sqlCondition($database, $this->source, 'referrer_host');
    }

    /** @return array<string, string> */
    public function queryArgs(): array
    {
        return array_filter(['from' => $this->from, 'to' => $this->to, 'source' => $this->source]);
    }

    public function minDate(): string
    {
        return gmdate('Y-m-d', time() - DAY_IN_SECONDS * self::RETENTION_DAYS);
    }

    private static function date(mixed $value): ?string
    {
        $value = sanitize_text_field((string) $value);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));

        return $date && $date->format('Y-m-d') === $value ? $value : null;
    }
}
