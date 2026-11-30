<?php

/**
 * Pure evaluator for the protected EVA importer aggregates. No hook, task, provider call, or storage.
 * The caller supplies the previous returned state; signals describe conditions, not actions.
 */
final class Maruderm_Eva_Hold_Observer
{
    private const STALE_SECONDS = 15 * 60;
    private const AGE_SECONDS = 30 * 60;
    private const RETRY_CHECKS = 3;

    public static function evaluate(array $summary, ?array $previous, int $now): array
    {
        $previous ??= [];
        $before = self::number($previous['observed_sync_at'] ?? null);
        $observed = self::number($summary['observed_sync_at'] ?? null);
        $holds = self::number($summary['open_holds'] ?? null);
        $retries = self::number($summary['retry_without_hold'] ?? null);
        $oldest = self::number($summary['oldest_hold_age_seconds'] ?? null);
        $status = $observed === null || $observed === 0 || $observed > $now || ($before !== null && $observed < $before)
            || $holds === null || $retries === null
            ? 'unavailable'
            : ($now - $observed > self::STALE_SECONDS ? 'stale' : 'fresh');

        $previousStatus = $previous['observer'] ?? null;
        $holdsRaised = ($previous['hold_signal_open'] ?? null) === true;
        $retriesRaised = ($previous['retry_signal_open'] ?? null) === true;
        $streak = min(self::RETRY_CHECKS, self::number($previous['consecutive_retry_checks'] ?? null) ?? 0);
        $signals = [];

        if ($status !== 'fresh') {
            if ($status !== $previousStatus) { $signals[] = 'observer_' . $status; }
            return self::result($status, $before, 'unknown', 'unknown', 0, $holdsRaised, $retriesRaised, $signals);
        }
        if (in_array($previousStatus, ['unavailable', 'stale'], true)) { $signals[] = 'observer_recovered'; }

        // The same completed check cannot advance a streak, raise a duplicate, or prove that a condition cleared.
        if ($observed === $before) {
            return self::result($status, $observed, self::knownStatus($previous['holds'] ?? null, ['clear', 'pending', 'aging']),
                self::knownStatus($previous['retry'] ?? null, ['clear', 'pending', 'sustained']), $streak, $holdsRaised, $retriesRaised, $signals);
        }
        $holdState = $holds === 0 ? 'clear' : ($oldest === null ? 'unknown' : ($oldest >= self::AGE_SECONDS ? 'aging' : 'pending'));
        if ($holdState === 'aging' && ! $holdsRaised) {
            $holdsRaised = true;
            $signals[] = 'aging_holds_detected';
        } elseif ($holdState === 'clear' && $holdsRaised) {
            $holdsRaised = false;
            $signals[] = 'aging_holds_cleared';
        }

        if ($retries === 0) {
            $streak = 0;
            if ($retriesRaised) {
                $retriesRaised = false;
                $signals[] = 'retry_streak_cleared';
            }
        } else {
            if ($before === null || $observed - $before > self::STALE_SECONDS) { $streak = 0; }
            $streak = min(self::RETRY_CHECKS, $streak + 1);
            if ($streak === self::RETRY_CHECKS && ! $retriesRaised) {
                $retriesRaised = true;
                $signals[] = 'retry_streak_detected';
            }
        }
        $retryState = $retries === 0 ? 'clear' : ($retriesRaised ? 'sustained' : 'pending');
        return self::result($status, $observed, $holdState, $retryState, $streak, $holdsRaised, $retriesRaised, $signals);
    }

    private static function number(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    private static function knownStatus(mixed $value, array $valid): string
    {
        return in_array($value, $valid, true) ? $value : 'unknown';
    }

    private static function result(string $observer, ?int $at, string $holds, string $retry, int $streak,
        bool $holdsRaised, bool $retriesRaised, array $signals): array
    {
        return ['state' => [
            'observer' => $observer,
            'observed_sync_at' => $at,
            'holds' => $holds,
            'retry' => $retry,
            'consecutive_retry_checks' => $streak,
            'hold_signal_open' => $holdsRaised,
            'retry_signal_open' => $retriesRaised,
        ], 'signals' => $signals];
    }
}
