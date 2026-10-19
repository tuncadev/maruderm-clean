<?php

namespace Maruderm\Analytics;

use wpdb;

/**
 * Classifies a session's acquisition hostname into a reporting source.
 *
 * The same patterns drive PHP labels and SQL filtering so both always agree.
 */
final class AnalyticsTrafficSource
{
    public const DIRECT = 'direct';
    public const OTHER = 'other';

    private const LABELS = [
        'google' => 'Google',
        'facebook' => 'Facebook',
        'instagram' => 'Instagram',
        self::DIRECT => 'Direct',
        self::OTHER => 'Other',
    ];

    // Web hostnames plus Android app referrers (e.g. com.google.android.googlequicksearchbox).
    private const PATTERNS = [
        'google' => '(^|\.)google\.[a-z.]+$|^com\.google\.android\.',
        'facebook' => '(^|\.)(facebook\.com|fb\.com|fb\.me)$|^com\.facebook\.',
        'instagram' => '(^|\.)instagram\.com$|^com\.instagram\.',
    ];

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];
        foreach (array_keys(self::LABELS) as $source) {
            $options[$source] = self::label($source);
        }
        return $options;
    }

    public static function isValid(string $source): bool
    {
        return isset(self::LABELS[$source]);
    }

    public static function label(string $source): string
    {
        return match ($source) {
            self::DIRECT => __('Direct', 'maruderm-analytics'),
            self::OTHER => __('Other', 'maruderm-analytics'),
            default => self::LABELS[$source] ?? __('Other', 'maruderm-analytics'),
        };
    }

    public static function classify(string $host): string
    {
        if ($host === '') {
            return self::DIRECT;
        }

        foreach (self::PATTERNS as $source => $pattern) {
            if (preg_match('/' . $pattern . '/i', $host)) {
                return $source;
            }
        }

        return self::OTHER;
    }

    /** SQL condition matching $source against an already selected hostname column or alias. */
    public static function sqlCondition(wpdb $database, string $source, string $column): string
    {
        if ($source === self::DIRECT) {
            return "COALESCE({$column}, '') = ''";
        }

        if (isset(self::PATTERNS[$source])) {
            return $database->prepare("{$column} REGEXP %s", self::PATTERNS[$source]);
        }

        $known = implode('|', self::PATTERNS);

        return $database->prepare("COALESCE({$column}, '') <> '' AND {$column} NOT REGEXP %s", $known);
    }
}
