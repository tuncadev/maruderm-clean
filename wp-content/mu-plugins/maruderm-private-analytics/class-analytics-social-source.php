<?php

namespace Maruderm\Analytics;

/** Exact aliases or verified hostname suffixes, never substring guesses. */
final class AnalyticsSocialSource
{
    private const ALIASES = [
        'facebook' => ['facebook', 'fb', 'facebook.com', 'fb.com'],
        'instagram' => ['instagram', 'insta', 'ig', 'instagram.com', 'instagr.am'],
        'messenger' => ['messenger', 'msg', 'messenger.com', 'm.me'],
        'audience_network' => ['audience_network', 'meta_audience_network', 'an'],
        'tiktok' => ['tiktok', 'tik_tok', 'tiktok.com'],
        'youtube' => ['youtube', 'youtube.com', 'youtu.be'],
        'pinterest' => ['pinterest', 'pinterest.com', 'pin.it'],
        'linkedin' => ['linkedin', 'linkedin.com', 'lnkd.in'],
        'telegram' => ['telegram', 't.me', 'telegram.me', 'telegram.org'],
        'x' => ['x', 'twitter', 'twitter.com', 'x.com', 't.co'],
        'snapchat' => ['snapchat', 'snapchat.com'],
        'threads' => ['threads', 'threads.net', 'threads.com'],
        'whatsapp' => ['whatsapp', 'whatsapp.com', 'wa.me'],
        'reddit' => ['reddit', 'reddit.com', 'redd.it'],
    ];

    public static function normalize(string $value): ?string
    {
        $value = strtolower(trim($value));
        foreach (self::ALIASES as $site => $aliases) {
            foreach ($aliases as $alias) {
                if ($value === $alias || (str_contains($alias, '.') && str_ends_with($value, '.'.$alias))) {
                    return $site;
                }
            }
        }

        return null;
    }

    /** The input expression must be a fixed SQL expression defined by the report. */
    public static function caseSql(string $expression): string
    {
        $expression = "LOWER(TRIM({$expression}))";
        $case = 'CASE';
        foreach (self::ALIASES as $site => $aliases) {
            $conditions = ["{$expression} IN ('" . implode("','", $aliases) . "')"];
            foreach ($aliases as $alias) {
                if (str_contains($alias, '.')) {
                    $conditions[] = "{$expression} LIKE '%.{$alias}'";
                }
            }
            $case .= ' WHEN '.implode(' OR ', $conditions)." THEN '{$site}'";
        }

        return $case.' ELSE NULL END';
    }
}
