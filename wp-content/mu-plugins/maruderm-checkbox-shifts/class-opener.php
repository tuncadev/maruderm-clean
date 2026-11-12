<?php
if (! defined('ABSPATH')) { exit; }

final class Maruderm_Checkbox_Shift_Opener
{
    public function __construct(private Maruderm_Checkbox_Shift_Config $config, private Maruderm_Checkbox_Shift_Client $client) {}

    public function run(bool $dryRun = false, ?DateTimeImmutable $now = null): array
    {
        $now = ($now ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('Europe/Kyiv'));
        $plan = ['timezone' => 'Europe/Kyiv', 'open_at' => $this->config->openingTime($now), 'days' => 'daily',
            'window_ends' => $this->config->windowEnd($now)->format('H:i'),
            'closing' => 'existing_checkbox_setting', 'date' => $now->format('Y-m-d'), 'enabled' => $this->config->enabled(),
            'production' => $this->config->production(), 'missing' => $this->config->missing()];
        // Dry runs must not authenticate, call APIs, acquire locks or write state/logs.
        if ($dryRun) { return ['status' => 'dry_run', 'plan' => $plan]; }
        if (! $plan['enabled']) { return ['status' => 'disabled']; }
        if (! $plan['production']) { return ['status' => 'error', 'code' => 'local_execution_blocked']; }
        if ($plan['missing'] !== []) { return ['status' => 'error', 'code' => 'missing_configuration', 'missing' => $plan['missing']]; }
        if ($now < $this->config->openingAt($now)) { return ['status' => 'not_due']; }

        $directory = WP_CONTENT_DIR . '/cache';
        if (! is_dir($directory) && ! wp_mkdir_p($directory)) { return ['status' => 'error', 'code' => 'lock_directory_unavailable']; }
        $lock = fopen($directory . '/maruderm-checkbox-shifts.lock', 'c');
        if ($lock === false) { return ['status' => 'error', 'code' => 'lock_unavailable']; }
        if (! flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return ['status' => 'locked']; }
        try {
            return $this->execute($now);
        } catch (Throwable $error) {
            // Never log the provider response, credentials, PHP exception, stack or transport request.
            $code = preg_match('/^(checkbox_http_\d{3}|[a-z_]+)$/D', $error->getMessage()) ? $error->getMessage() : 'unexpected_failure';
            $this->log('error', $code);
            return ['status' => 'error', 'code' => $code];
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }

    private function execute(DateTimeImmutable $now): array
    {
        $key = $this->config->stateKey();
        $day = $now->format('Y-m-d');
        $state = get_option($key, []);
        if (! is_array($state)) { throw new RuntimeException('invalid_local_state'); }
        if (($state['date'] ?? '') === $day && ($state['complete'] ?? false) === true) {
            if (($state['status'] ?? '') === 'opening_rejected') { throw new RuntimeException('opening_rejected'); }
            return ['status' => 'already_handled'];
        }

        $register = $this->client->register();
        if (! is_string($register['id'] ?? null) || ! is_bool($register['has_shift'] ?? null)
            || (string) ($register['fiscal_number'] ?? '') !== $this->config->value('CHECKBOX_SHIFT_FISCAL_NUMBER')
            || ($register['offline_mode'] ?? true) !== false || ($register['stay_offline'] ?? true) !== false
            || ($register['is_test'] ?? true) !== false) { throw new RuntimeException('register_verification_failed'); }

        // A persisted request may have succeeded despite a lost response. Read it back; never resend it.
        if (! empty($state['id']) && ($state['complete'] ?? false) !== true) {
            $this->client->signIn();
            return $this->confirm($key, $state, $register['id'], $now);
        }

        $history = $this->client->history($now);
        if ($history !== []) {
            foreach ($history as $shift) {
                if (! is_array($shift) || ! isset($shift['status'], $shift['created_at'])) { throw new RuntimeException('invalid_shift_history'); }
                $created = (new DateTimeImmutable($shift['created_at']))->setTimezone($now->getTimezone());
                if ($created->format('Y-m-d') !== $day) { throw new RuntimeException('unexpected_history_date'); }
                if (in_array($shift['status'], ['CREATED', 'CLOSING'], true)) { throw new RuntimeException('shift_transition_in_progress'); }
                if (! in_array($shift['status'], ['OPENED', 'CLOSED'], true)) { throw new RuntimeException('unknown_shift_status'); }
            }
            $this->save($key, ['date' => $day, 'complete' => true, 'status' => 'existing_shift']);
            $this->log('info', 'existing_shift');
            return ['status' => 'existing_shift'];
        }
        if ($register['has_shift']) { throw new RuntimeException('previous_shift_still_open'); }
        if ($now >= $this->config->windowEnd($now)) { throw new RuntimeException('opening_window_missed'); }

        // Live has_shift summaries have returned false while the exact shift remained OPENED.
        // Independently check the latest history record before creating another fiscal shift.
        $latest = $this->client->latestShift();
        if ($latest !== null) {
            if (($latest['status'] ?? '') === 'OPENED') { throw new RuntimeException('previous_shift_still_open'); }
            if (in_array($latest['status'] ?? '', ['CREATED', 'CLOSING'], true)) { throw new RuntimeException('shift_transition_in_progress'); }
            if (($latest['status'] ?? '') !== 'CLOSED' || ! is_string($latest['created_at'] ?? null)) {
                throw new RuntimeException('invalid_shift_history');
            }
            if ((new DateTimeImmutable($latest['created_at']))->setTimezone($now->getTimezone())->format('Y-m-d') === $day) {
                throw new RuntimeException('shift_history_inconsistent');
            }
        }

        $this->client->signIn();
        // Stable UUID for this register/day, recorded before the single opening POST.
        $hash = hash('sha256', $register['id'] . '|' . $day . '|maruderm-shift');
        $id = substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-5' . substr($hash, 13, 3)
            . '-8' . substr($hash, 17, 3) . '-' . substr($hash, 20, 12);
        $state = ['date' => $day, 'id' => $id, 'complete' => false, 'status' => 'submitted'];
        $this->save($key, $state);
        $this->client->open($id);
        return $this->confirm($key, $state, $register['id'], $now);
    }

    private function confirm(string $key, array $state, string $register, DateTimeImmutable $now): array
    {
        $shift = $this->client->shift($state['id']);
        if (($shift['id'] ?? '') !== $state['id'] || ($shift['cash_register']['id'] ?? '') !== $register) {
            throw new RuntimeException('shift_identity_mismatch');
        }
        if (($shift['status'] ?? '') === 'CREATED') {
            if (($state['date'] ?? '') !== $now->format('Y-m-d') || $now >= $this->config->windowEnd($now)) {
                throw new RuntimeException('opening_confirmation_overdue');
            }
            return ['status' => 'pending'];
        }
        if (! in_array($shift['status'] ?? '', ['OPENED', 'CLOSED'], true)) { throw new RuntimeException('shift_not_confirmed'); }
        // Checkbox also returns CLOSED when fiscal signing/opening fails. It is not proof of an opened shift.
        if ($shift['status'] === 'CLOSED' && empty($shift['opened_at'])) {
            $state['complete'] = true; $state['status'] = 'opening_rejected';
            $this->save($key, $state);
            throw new RuntimeException('opening_rejected');
        }
        $state['complete'] = true; $state['status'] = strtolower($shift['status']);
        $this->save($key, $state);
        $this->log('info', 'shift_' . $state['status']);
        return ['status' => $state['status'], 'date' => $state['date']];
    }

    private function save(string $key, array $state): void
    {
        update_option($key, $state, false);
        if (get_option($key) !== $state) { throw new RuntimeException('state_persistence_failed'); }
    }

    private function log(string $level, string $code): void
    {
        if (function_exists('wc_get_logger')) { wc_get_logger()->log($level, $code, ['source' => 'maruderm-checkbox-shifts']); }
        else { error_log('[maruderm-checkbox-shifts] ' . $level . ': ' . $code); }
    }
}
