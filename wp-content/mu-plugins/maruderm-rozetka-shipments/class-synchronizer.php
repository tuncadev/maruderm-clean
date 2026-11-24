<?php
/** One Marketplace creation attempt per order; uncertain outcomes are reconciled, never blindly repeated. */
if (! defined('ABSPATH')) { exit; }
final class Maruderm_Rozetka_Shipments
{
    public const ENABLED = 'maruderm_rozetka_shipments_enabled';
    public const CONFIRM_ENABLED = 'maruderm_rozetka_auto_confirm_enabled';
    public const CONFIRM_CUTOFF = 'maruderm_rozetka_auto_confirm_from_epoch';
    public const STATE = 'maruderm_rozetka_shipments_state';
    private const LOCK = 'maruderm_rozetka_shipments_lock';
    private const CONFIRM_RESERVATION = 'maruderm_rozetka_confirmation_reserved_';
    private const SHIPMENT_RESERVATION = 'maruderm_rozetka_shipment_reserved_';
    private const INCLUDE = '?include=products.offer,shipping,payments,tags';

    public function register(): void
    {
        add_action('maruderm_keycrm_sync_new_ttn_statuses', [$this, 'run'], 15);
        add_action('admin_notices', [$this, 'notice']);
        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('rozetka-shipments preview', function () {
                WP_CLI::line(wp_json_encode($this->sync(new Maruderm_Rozetka_Status_Client(), true), JSON_UNESCAPED_UNICODE));
            });
        }
    }

    public function run(): void
    {
        if (! get_option(self::ENABLED, false) || (class_exists('Maruderm_Environment') && Maruderm_Environment::isLocal())) { return; }
        $lock = ['owner' => wp_generate_uuid4(), 'expires' => time() + 240];
        $old = get_option(self::LOCK);
        if (is_array($old) && ($old['expires'] ?? 0) < time()) { $this->unlock($old); }
        if (! add_option(self::LOCK, $lock, '', false)) { return; }
        try {
            $this->sync(new Maruderm_Rozetka_Status_Client(), false);
        } catch (Throwable $e) {
            $state = get_option(self::STATE, []);
            $state['error'] = 'Не вдалося перевірити доставку Rozetka';
            update_option(self::STATE, $state, false);
        } finally { $this->unlock($lock); }
    }

    public function sync(object $client, bool $preview = true): array
    {
        $state = get_option(self::STATE, []);
        $page = max(1, (int) ($state['next_page'] ?? 1));
        $list = $client->crm('GET', '/order?filter[source_id]=7&limit=10&page=' . $page . '&include=products.offer,shipping,payments,tags');
        if (! isset($list['data'], $list['last_page']) || ! is_array($list['data'])) { throw new RuntimeException('Некоректний список KeyCRM'); }
        $report = ['preview' => $preview, 'orders' => []];
        $deadline = microtime(true) + 160;
        $next = $page < (int) $list['last_page'] ? $page + 1 : 1;
        foreach ($list['data'] as $o) {
            if (microtime(true) > $deadline) { $next = $page; break; }
            if (! Maruderm_Rozetka_Shipment_Policy::eligible($o, time())) { continue; }
            $id = (int) ($o['id'] ?? 0);
            if ($id < 1) { continue; }
            $row = ['id' => $id, 'source_uuid' => $o['source_uuid']];
            try {
                $row += $this->reconcile($client, $o, $state, $preview);
            } catch (Throwable $e) {
                // No transport payloads, customer data or provider error messages in persistent logs.
                $row += ['action' => 'review', 'reason' => $e->getMessage()];
                if (! $preview) { $state['review'][(string) $id] = $row; }
                if (in_array($e->getCode(), [401, 403, 429], true)) { $report['orders'][] = $row; $next = $page; break; }
            }
            $report['orders'][] = $row;
            if (! $preview) {
                if ($row['action'] === 'review') { $state['review'][(string) $id] = $row; }
                else { unset($state['review'][(string) $id]); }
            }
        }
        if (! $preview) {
            $state['next_page'] = $next;
            $state['checked_at'] = gmdate('c');
            $state['last_run'] = $report;
            unset($state['error']);
            update_option(self::STATE, $state, false);
        }
        return $report;
    }

    private function reconcile(object $client, array $o, array &$state, bool $preview): array
    {
        $id = (int) $o['id'];
        $uuid = (string) $o['source_uuid'];
        $cutoff = $this->confirmationCutoff();
        $confirmationScope = $cutoff > 0 && $cutoff <= time()
            && (int) ($o['status_id'] ?? 0) === 1 && strtotime($o['created_at']) >= $cutoff;
        $rz = $client->order($uuid, true, $confirmationScope);
        if ((string) ($rz['id'] ?? '') !== $uuid) { throw new RuntimeException('Невідповідність Rozetka'); }
        $local = trim((string) ($o['shipping']['tracking_code'] ?? ''));
        $remote = trim((string) ($rz['ttn'] ?? ''));
        if ($local !== '' && $remote === $local) { return ['action' => 'matched', 'tracking_code' => $local]; }
        if ($local !== '') { throw new RuntimeException('Конфлікт ТТН'); }
        $existing = $this->existing($client, $uuid);
        if ($remote !== '' && $existing !== $remote) { throw new RuntimeException('Конфлікт ТТН Rozetka'); }
        if ($existing !== '') {
            if (! $preview) { $this->link($client, $id, $uuid, $existing); }
            return ['action' => $preview ? 'would_link' : 'linked', 'tracking_code' => $existing];
        }
        if (! empty($state['attempts'][$uuid])) {
            return ['action' => 'review', 'reason' => 'Результат попередньої спроби не підтверджено; перевірте Rozetka вручну'];
        }
        // KeyCRM's existing stage mapping owns outbound marketplace confirmation.
        // Stop this pass after a confirmation request; only a later fresh status 2 can create a TTN.
        if ((int) ($rz['status'] ?? 0) === 26 && ! empty($state['confirmation_attempts'][$uuid])) {
            return ['action' => 'review', 'reason' => 'Підтвердження Rozetka очікує перевірки; автоматичного повтору не буде'];
        }
        if ($confirmationScope && Maruderm_Rozetka_Shipment_Policy::confirmationCandidate($o, $rz, $cutoff, time())) {
            return $this->confirm($client, $o, $rz, $cutoff, $state, $preview);
        }
        $settings = $client->delivery('GET', '/delivery-rozetka/settings');
        $recipient = $client->delivery('GET', '/delivery-rozetka/get-user-info/' . $uuid);
        $payload = Maruderm_Rozetka_Shipment_Policy::payload($o, $rz, $settings, $recipient);
        $summary = ['params' => $payload['params'], 'has_paid' => $payload['has_paid'], 'cod_amount' => $payload['cost']];
        if ($preview) { return ['action' => 'would_create'] + $summary; }
        $fresh = $client->crm('GET', '/order/' . $id . self::INCLUDE);
        $freshRz = $client->order($uuid, true);
        if (! Maruderm_Rozetka_Shipment_Policy::eligible($fresh, time())
            || (int) ($fresh['id'] ?? 0) !== $id || (string) ($fresh['source_uuid'] ?? '') !== $uuid
            || ! empty($fresh['shipping']['tracking_code']) || ! empty($freshRz['ttn'])
            || ($fresh['status_id'] ?? null) !== ($o['status_id'] ?? null)
            || ($freshRz['changed'] ?? null) !== ($rz['changed'] ?? null)
            || ($freshRz['purchases'] ?? null) !== ($rz['purchases'] ?? null)
            || $client->delivery('GET', '/delivery-rozetka/settings') !== $settings
            || $client->delivery('GET', '/delivery-rozetka/get-user-info/' . $uuid) !== $recipient
            || Maruderm_Rozetka_Shipment_Policy::payload($fresh, $freshRz, $settings, $recipient) !== $payload) {
            throw new RuntimeException('Замовлення змінилося');
        }
        if ($this->existing($client, $uuid) !== '') { throw new RuntimeException('Відправлення вже створене'); }
        // Fence competing runners before the existing audit write and non-idempotent POST.
        if (! $this->reserve(self::SHIPMENT_RESERVATION, $uuid)) {
            throw new RuntimeException('Створення ТТН Rozetka вже зарезервовано або захист не збережено');
        }
        // Persist BEFORE the non-idempotent POST. On any ambiguous result, only GET recovery may run.
        $state['attempts'][$uuid] = ['at' => gmdate('c'), 'keycrm_id' => $id, 'params' => $payload['params']];
        if (! update_option(self::STATE, $state, false)
            || (get_option(self::STATE, [])['attempts'][$uuid] ?? null) !== $state['attempts'][$uuid]) {
            throw new RuntimeException('Не вдалося зберегти захист від повторного створення');
        }
        $created = $client->delivery('POST', '/delivery-rozetka/create-order-ttn', $payload);
        $ttn = trim((string) ($created['ttn'] ?? ''));
        if ((string) ($created['order_id'] ?? '') !== $uuid || $ttn === '' || $this->existing($client, $uuid) !== $ttn) {
            throw new RuntimeException('ТТН не підтверджено після створення');
        }
        $this->link($client, $id, $uuid, $ttn);
        $state['attempts'][$uuid]['tracking_code'] = $ttn;
        return ['action' => 'created', 'tracking_code' => $ttn] + $summary;
    }

    private function confirmationCutoff(): int
    {
        if (! in_array(get_option(self::CONFIRM_ENABLED, false), [true, 1, '1'], true)) { return 0; }
        $cutoff = get_option(self::CONFIRM_CUTOFF);
        return (is_string($cutoff) || is_int($cutoff)) && ctype_digit((string) $cutoff) ? (int) $cutoff : 0;
    }

    private function confirm(object $client, array $o, array $rz, int $cutoff, array &$state, bool $preview): array
    {
        $id = (int) $o['id'];
        $uuid = (string) $o['source_uuid'];
        $settings = $client->delivery('GET', '/delivery-rozetka/settings');
        $recipient = $client->delivery('GET', '/delivery-rozetka/get-user-info/' . $uuid);
        $payload = Maruderm_Rozetka_Shipment_Policy::confirmationPayload($o, $rz, $settings, $recipient);
        if ($preview) { return ['action' => 'would_confirm']; }

        // Complete slow preflight before final order reads; never put an order using a preflight-era snapshot.
        if ($client->delivery('GET', '/delivery-rozetka/settings') !== $settings
            || $client->delivery('GET', '/delivery-rozetka/get-user-info/' . $uuid) !== $recipient
            || $this->existing($client, $uuid) !== '') {
            throw new RuntimeException('Дані доставки змінилися перед підтвердженням');
        }
        $freshRz = $client->order($uuid, true, true);
        $fresh = $client->crm('GET', '/order/' . $id . self::INCLUDE);
        if ((int) ($fresh['id'] ?? 0) !== $id || (string) ($fresh['source_uuid'] ?? '') !== $uuid
            || ! Maruderm_Rozetka_Shipment_Policy::confirmationCandidate($fresh, $freshRz, $cutoff, time())
            || ($fresh['created_at'] ?? null) !== ($o['created_at'] ?? null)
            || ($freshRz['changed'] ?? null) !== ($rz['changed'] ?? null)
            || Maruderm_Rozetka_Shipment_Policy::confirmationPayload($fresh, $freshRz, $settings, $recipient) !== $payload
            || $this->confirmationCutoff() !== $cutoff) {
            throw new RuntimeException('Замовлення змінилося перед підтвердженням');
        }

        if (! $this->reserve(self::CONFIRM_RESERVATION, $uuid)) {
            throw new RuntimeException('Підтвердження Rozetka вже зарезервовано або захист не збережено');
        }

        // Persist the audit record before the status change. Uncertain writes require review, not retries.
        $attempt = ['at' => gmdate('c'), 'keycrm_id' => $id];
        $state['confirmation_attempts'][$uuid] = $attempt;
        if (! update_option(self::STATE, $state, false)
            || (get_option(self::STATE, [])['confirmation_attempts'][$uuid] ?? null) !== $attempt) {
            throw new RuntimeException('Не вдалося зберегти захист від повторного підтвердження');
        }
        // KeyCRM does not expose a documented compare-and-swap for this PUT.
        $client->crm('PUT', '/order/' . $id, ['status_id' => 2]);
        $verified = $client->crm('GET', '/order/' . $id . self::INCLUDE);
        if ((int) ($verified['id'] ?? 0) !== $id || (int) ($verified['source_id'] ?? 0) !== 7
            || (string) ($verified['source_uuid'] ?? '') !== $uuid || (int) ($verified['status_id'] ?? 0) !== 2) {
            throw new RuntimeException('Статус підтвердження KeyCRM не підтверджено після запису');
        }
        return ['action' => 'confirmation_queued'];
    }

    private function reserve(string $prefix, string $uuid): bool
    {
        // Write-once database reservation survives an expired scheduler lease or lost audit state.
        // WordPress add_option() uses an upsert; use the unique option_name index with INSERT IGNORE.
        global $wpdb;
        return 1 === $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO `{$wpdb->options}` (option_name, option_value, autoload) VALUES (%s, %s, %s)",
            $prefix . $uuid,
            '1',
            'no'
        ));
    }

    private function existing(object $client, string $uuid): string
    {
        $list = $client->delivery('GET', '/delivery-rozetka/ttn-list?order_id=' . $uuid);
        if (! isset($list['models'], $list['_meta']['totalCount']) || ! is_array($list['models'])
            || (int) $list['_meta']['totalCount'] !== count($list['models']) || count($list['models']) > 1) {
            throw new RuntimeException('Неоднозначний список відправлень');
        }
        if (! $list['models']) { return ''; }
        $m = $list['models'][0];
        if ((string) ($m['order_id'] ?? '') !== $uuid || trim((string) ($m['ttn'] ?? '')) === '') {
            throw new RuntimeException('Невідповідність відправлення');
        }
        return trim((string) $m['ttn']);
    }

    private function link(object $client, int $id, string $uuid, string $ttn): void
    {
        $o = $client->crm('GET', '/order/' . $id . self::INCLUDE);
        $rz = $client->order($uuid, true);
        if ((int) ($o['id'] ?? 0) !== $id || (string) ($o['source_uuid'] ?? '') !== $uuid
            || ! Maruderm_Rozetka_Shipment_Policy::eligible($o, time())
            || (string) ($rz['id'] ?? '') !== $uuid || trim((string) ($rz['ttn'] ?? '')) !== $ttn
            || ! in_array((int) ($rz['status'] ?? 0), [2, 61, 80], true)) { throw new RuntimeException('Доставка змінилася перед прив’язкою'); }
        $current = trim((string) ($o['shipping']['tracking_code'] ?? ''));
        if ($current !== '' && $current !== $ttn) { throw new RuntimeException('Не можна замінювати ТТН'); }
        if ($current === '') { $client->crm('PUT', '/order/' . $id, ['shipping' => ['delivery_service_id' => 4, 'tracking_code' => $ttn]]); }
        $verified = $client->crm('GET', '/order/' . $id . self::INCLUDE);
        if ((int) ($verified['id'] ?? 0) !== $id || (int) ($verified['source_id'] ?? 0) !== 7
            || (string) ($verified['source_uuid'] ?? '') !== $uuid || (int) ($verified['shipping']['delivery_service_id'] ?? 0) !== 4
            || trim((string) ($verified['shipping']['tracking_code'] ?? '')) !== $ttn) { throw new RuntimeException('ТТН не підтверджено у KeyCRM'); }
    }

    public function notice(): void
    {
        if (! current_user_can('manage_woocommerce')) { return; }
        $s = get_option(self::STATE, []);
        if (! empty($s['review']) || ! empty($s['error'])) {
            echo '<div class="notice notice-warning"><p>Автоматична доставка Rozetka: потрібна перевірка. Деталі: wp option get maruderm_rozetka_shipments_state --format=json</p></div>';
        }
    }

    private function unlock(array $lock): void
    {
        if (get_option(self::LOCK) === $lock) { delete_option(self::LOCK); }
    }
}
