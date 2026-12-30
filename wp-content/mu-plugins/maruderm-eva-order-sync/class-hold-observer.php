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
        if ($before === 0 || ($before !== null && $before > $now)) { $before = null; }
        $observed = self::number($summary['observed_sync_at'] ?? null);
        // Older watcher state and summaries have no attempt watermark; use their completed timestamp.
        $priorAttempt = self::number($previous['latest_attempt_seen_at'] ?? null);
        if ($priorAttempt === 0 || ($priorAttempt !== null && $priorAttempt > $now)) { $priorAttempt = null; }
        $priorAttempt ??= $before;
        if ($before !== null) { $priorAttempt = max($before, $priorAttempt ?? 0); }
        $attempt = array_key_exists('latest_attempt_at', $summary)
            ? self::number($summary['latest_attempt_at']) : $observed;
        if ($attempt === 0 || ($attempt !== null && $attempt > $now)) { $attempt = null; }
        $watermark = $attempt === null ? $priorAttempt : max($attempt, $priorAttempt ?? 0);
        $wrongAttempt = $observed !== null && ($attempt !== $observed
            || ($priorAttempt !== null && $attempt < $priorAttempt)
            || (array_key_exists('latest_attempt_outcome', $summary)
                && ! in_array($summary['latest_attempt_outcome'], ['completed_clean', 'completed_with_errors'], true)));
        $holds = self::number($summary['open_holds'] ?? null);
        $retries = self::number($summary['retry_without_hold'] ?? null);
        $oldest = self::number($summary['oldest_hold_age_seconds'] ?? null);
        $previousStatus = $previous['observer'] ?? null;
        // Ignore a demonstrably older, well-formed attempt packet. The current observer state
        // remains authoritative, but the prior eligible observation continues to age.
        $outcome = $summary['latest_attempt_outcome'] ?? null;
        $knownPacket = array_key_exists('latest_attempt_at', $summary) && $attempt !== null
            && ((in_array($outcome, ['completed_clean', 'completed_with_errors'], true)
                    && $observed === $attempt && $holds !== null && $retries !== null)
                || (in_array($outcome, ['exception', 'interrupted'], true)
                    && array_key_exists('observed_sync_at', $summary) && $summary['observed_sync_at'] === null));
        if ($knownPacket && $priorAttempt !== null && $attempt < $priorAttempt
            && in_array($previousStatus, ['fresh', 'stale', 'unavailable'], true)) {
            $holdsRaised = ($previous['hold_signal_open'] ?? null) === true;
            $retriesRaised = ($previous['retry_signal_open'] ?? null) === true;
            $streak = min(self::RETRY_CHECKS, self::number($previous['consecutive_retry_checks'] ?? null) ?? 0);
            if ($previousStatus === 'fresh' && ($before === null || $before > $now || $now - $before > self::STALE_SECONDS)) {
                $status = $before === null || $before > $now ? 'unavailable' : 'stale';
                return self::result($status, $before, $priorAttempt, 'unknown', 'unknown', 0, $holdsRaised, $retriesRaised,
                    ['observer_' . $status]);
            }
            return self::result($previousStatus, $before, $priorAttempt,
                self::knownStatus($previous['holds'] ?? null, ['clear', 'pending', 'aging']),
                self::knownStatus($previous['retry'] ?? null, ['clear', 'pending', 'sustained']),
                $streak, $holdsRaised, $retriesRaised, []);
        }
        $status = $observed === null || $observed === 0 || $observed > $now || ($before !== null && $observed < $before)
            || $wrongAttempt || $holds === null || $retries === null
            ? 'unavailable'
            : ($now - $observed > self::STALE_SECONDS ? 'stale' : 'fresh');

        // A duplicate attempt timestamp cannot prove recovery after a failed or stale check,
        // including a success and failure recorded in the same second.
        if ($status === 'fresh' && $attempt === $priorAttempt && in_array($previousStatus, ['unavailable', 'stale'], true)) {
            $status = $previousStatus;
        }
        $holdsRaised = ($previous['hold_signal_open'] ?? null) === true;
        $retriesRaised = ($previous['retry_signal_open'] ?? null) === true;
        $streak = min(self::RETRY_CHECKS, self::number($previous['consecutive_retry_checks'] ?? null) ?? 0);
        $signals = [];

        if ($status !== 'fresh') {
            if ($status !== $previousStatus) { $signals[] = 'observer_' . $status; }
            return self::result($status, $before, $watermark, 'unknown', 'unknown', 0, $holdsRaised, $retriesRaised, $signals);
        }
        if (in_array($previousStatus, ['unavailable', 'stale'], true)) { $signals[] = 'observer_recovered'; }

        // The same completed check cannot advance a streak, raise a duplicate, or prove that a condition cleared.
        if ($observed === $before) {
            return self::result($status, $observed, $watermark, self::knownStatus($previous['holds'] ?? null, ['clear', 'pending', 'aging']),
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
        return self::result($status, $observed, $watermark, $holdState, $retryState, $streak, $holdsRaised, $retriesRaised, $signals);
    }

    private static function number(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    private static function knownStatus(mixed $value, array $valid): string
    {
        return in_array($value, $valid, true) ? $value : 'unknown';
    }

    private static function result(string $observer, ?int $at, ?int $attemptAt, string $holds, string $retry, int $streak,
        bool $holdsRaised, bool $retriesRaised, array $signals): array
    {
        return ['state' => [
            'observer' => $observer,
            'observed_sync_at' => $at,
            'latest_attempt_seen_at' => $attemptAt,
            'holds' => $holds,
            'retry' => $retry,
            'consecutive_retry_checks' => $streak,
            'hold_signal_open' => $holdsRaised,
            'retry_signal_open' => $retriesRaised,
        ], 'signals' => $signals];
    }
}
