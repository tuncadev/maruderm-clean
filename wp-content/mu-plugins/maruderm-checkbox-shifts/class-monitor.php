<?php
if (! defined('ABSPATH')) { exit; }

final class Maruderm_Checkbox_Shift_Monitor
{
    public const HEARTBEAT_OPTION = 'maruderm_checkbox_scheduler_heartbeat';

    public function __construct(private Maruderm_Checkbox_Shift_Config $config, private Maruderm_Checkbox_Shift_Client $client) {}

    public static function record(array $result): void
    {
        // Called only by the real CLI command, never by the admin page or a dry run.
        $entry = ['at' => time()];
        foreach (['status', 'code'] as $field) {
            if (is_string($result[$field] ?? null) && preg_match('/^[a-z_0-9]+$/D', $result[$field])) {
                $entry[$field] = $result[$field];
            }
        }
        update_option(self::HEARTBEAT_OPTION, $entry, false);
    }

    public static function scheduler(?int $now = null): array
    {
        $entry = get_option(self::HEARTBEAT_OPTION, []);
        if (! is_array($entry) || ! is_int($entry['at'] ?? null)) { return ['health' => 'unknown']; }
        $age = ($now ?? time()) - $entry['at'];
        return ['health' => $age >= 0 && $age <= 180 ? 'active' : 'stale', 'at' => $entry['at'],
            'result' => is_string($entry['code'] ?? null) ? $entry['code'] : ($entry['status'] ?? '')];
    }

    public function cacheKey(): string { return $this->config->stateKey() . '_snapshot'; }

    public function snapshot(): array
    {
        if (! $this->config->production() || ! $this->config->enabled() || $this->config->missing() !== []) {
            return ['available' => false, 'code' => 'not_configured'];
        }
        $cached = get_transient($this->cacheKey());
        if (is_array($cached)) { return $cached; }
        $result = ['available' => false, 'checked_at' => time()];
        try {
            $register = $this->client->register();
            if (! is_string($register['id'] ?? null)
                || (string) ($register['fiscal_number'] ?? '') !== $this->config->value('CHECKBOX_SHIFT_FISCAL_NUMBER')
                || ($register['is_test'] ?? true) !== false) { throw new RuntimeException('register_verification_failed'); }
            $latest = $this->client->latestShift();
            if ($latest === null) {
                $result += ['available' => false, 'code' => 'no_shift_history'];
            } else {
                // The live register summary has returned has_shift=false for an OPENED shift.
                // Use the exact latest shift record, with register identity checked independently.
                $this->client->signIn();
                $shift = $this->client->shift($latest['id']);
                if (($shift['id'] ?? '') !== $latest['id'] || ($shift['cash_register']['id'] ?? '') !== $register['id']
                    || ! in_array($shift['status'] ?? '', ['CREATED', 'OPENED', 'CLOSING', 'CLOSED'], true)) {
                    throw new RuntimeException('shift_identity_mismatch');
                }
                $result['available'] = true;
                $result['status'] = $shift['status'] === 'CLOSED' && empty($shift['opened_at']) ? 'REJECTED' : $shift['status'];
                foreach (['opened_at', 'closed_at'] as $field) {
                    $value = $shift[$field] ?? null;
                    $result[$field] = is_string($value) ? (new DateTimeImmutable($value))->getTimestamp() : null;
                }
            }
        } catch (Throwable $error) {
            // Do not return raw exceptions, tokens, provider payloads or connection configuration.
            $result = ['available' => false, 'checked_at' => time(), 'code' => 'status_unavailable'];
        }
        set_transient($this->cacheKey(), $result, 60);
        return $result;
    }
}
