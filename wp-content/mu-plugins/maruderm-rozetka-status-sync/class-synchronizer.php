<?php
/** Reconcile only Rozetka-owned stages, using the existing five-minute host runner. */
final class Maruderm_Rozetka_Status_Synchronizer
{
    public const STATE = 'maruderm_rozetka_status_sync_state';
    public const ENABLED = 'maruderm_rozetka_status_sync_enabled';
    private const LOCK = 'maruderm_rozetka_status_sync_lock';

    public function register(): void
    {
        add_action('maruderm_keycrm_sync_new_ttn_statuses', [$this, 'run'], 20);
        add_action('admin_notices', [$this, 'notice']);
    }

    public function run(): void
    {
        if (! get_option(self::ENABLED, false)) { return; }
        $lock = ['owner' => wp_generate_uuid4(), 'expires' => time() + 240];
        $old = get_option(self::LOCK);
        if (is_array($old) && ($old['expires'] ?? 0) < time()) { $this->unlock($old); }
        if (! add_option(self::LOCK, $lock, '', false)) { return; }
        try {
            $state = get_option(self::STATE, []);
            $page = max(1, (int) ($state['next_page'] ?? 1));
            $report = $this->reconcile(new Maruderm_Rozetka_Status_Client(), false, $page);
            foreach ($report['orders'] as $row) {
                if (in_array($row['action'], ['review', 'error'], true)) {
                    $state['review'][(string) $row['id']] = $row;
                } else { unset($state['review'][(string) $row['id']]); }
            }
            $state['checked_at'] = gmdate('c');
            unset($state['error']);
            $state['last_run'] = $report;
            $state['next_page'] = $report['next_page'];
            update_option(self::STATE, $state, false);
        } catch (Throwable $e) {
            $state = get_option(self::STATE, []);
            $state['error'] = $e->getMessage();
            update_option(self::STATE, $state, false);
            wc_get_logger()->error($e->getMessage(), ['source' => 'maruderm-rozetka-status-sync']);
        } finally { $this->unlock($lock); }
    }

    /** Dependency injection keeps all regression tests offline. Preview makes no order writes. */
    public function reconcile(object $client, bool $preview = true, int $page = 1): array
    {
        $deadline = microtime(true) + 170;
        $list = $client->crm('GET', '/order?filter[source_id]=7&include=status&limit=10&page=' . $page);
        if (! isset($list['data'], $list['last_page']) || ! is_array($list['data'])) {
            throw new RuntimeException('Некоректний список замовлень KeyCRM');
        }
        $report = ['orders' => [], 'next_page' => $page < (int) $list['last_page'] ? $page + 1 : 1];
        foreach ($list['data'] as $crm) {
            if (microtime(true) > $deadline) { $report['next_page'] = $page; break; }
            $id = (int) ($crm['id'] ?? 0);
            $uuid = (string) ($crm['source_uuid'] ?? '');
            $row = ['id' => $id, 'source_uuid' => $uuid];
            try {
                if ($id < 1 || (int) ($crm['source_id'] ?? 0) !== 7 || ! ctype_digit($uuid)) {
                    throw new RuntimeException('Невідповідність ідентифікатора джерела');
                }
                $rz = $client->order($uuid);
                $decision = Maruderm_Rozetka_Status_Policy::decide($crm, $rz);
                $row += ['rozetka_status' => (int) ($rz['status'] ?? 0), 'keycrm_status' => (int) ($crm['status_id'] ?? 0)];
                if (! $preview && $decision['action'] === 'sync') {
                    $fresh = $client->crm('GET', '/order/' . $id . '?include=status');
                    $freshRz = $client->order($uuid);
                    if ((int) ($fresh['id'] ?? 0) !== $id || ($fresh['source_uuid'] ?? '') !== $uuid
                        || (int) ($fresh['source_id'] ?? 0) !== 7
                        || ($fresh['status_id'] ?? null) !== ($crm['status_id'] ?? null)
                        || ($freshRz['status'] ?? null) !== ($rz['status'] ?? null)
                        || ($freshRz['changed'] ?? null) !== ($rz['changed'] ?? null)) {
                        throw new RuntimeException('Замовлення змінилося під час перевірки; повторна перевірка наступним запуском');
                    }
                    $decision = Maruderm_Rozetka_Status_Policy::decide($fresh, $freshRz);
                    if ($decision['action'] === 'sync') {
                        $client->crm('PUT', '/order/' . $id, ['status_id' => $decision['target']]);
                        $verified = $client->crm('GET', '/order/' . $id . '?include=status');
                        if ((int) ($verified['id'] ?? 0) !== $id || (int) ($verified['source_id'] ?? 0) !== 7
                            || ($verified['source_uuid'] ?? '') !== $uuid
                            || (int) ($verified['status_id'] ?? 0) !== $decision['target']) {
                            throw new RuntimeException('Статус KeyCRM не підтверджено після запису');
                        }
                        $decision['action'] = 'updated';
                    }
                }
                $row += $decision;
            } catch (Throwable $e) {
                $row += ['action' => 'error', 'reason' => $e->getMessage()];
                // Never retry a write here; the next run reads both systems first.
                if (in_array($e->getCode(), [401, 403, 429], true)) {
                    $report['orders'][] = $row;
                    $report['next_page'] = $page;
                    break;
                }
            }
            $report['orders'][] = $row;
        }
        return $report;
    }

    public function notice(): void
    {
        if (! current_user_can('manage_woocommerce')) { return; }
        $state = get_option(self::STATE, []);
        if (empty($state['review']) && empty($state['error'])) { return; }
        echo '<div class="notice notice-warning"><p>Rozetka → KeyCRM: потрібна перевірка синхронізації.</p><ul>';
        foreach ($state['review'] ?? [] as $row) {
            echo '<li>' . esc_html('KeyCRM #' . $row['id'] . ' / Rozetka #' . $row['source_uuid'] . ': ' . $row['reason']) . '</li>';
        }
        if (! empty($state['error'])) { echo '<li>' . esc_html($state['error']) . '</li>'; }
        echo '</ul></div>';
    }

    private function unlock(array $lock): void
    {
        global $wpdb;
        if ($wpdb->delete($wpdb->options, ['option_name' => self::LOCK, 'option_value' => maybe_serialize($lock)], ['%s', '%s'])) {
            wp_cache_delete(self::LOCK, 'options');
        }
    }
}
