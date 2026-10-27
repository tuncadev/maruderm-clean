<?php
/** One Marketplace creation attempt per order; uncertain outcomes are reconciled, never blindly repeated. */
if (! defined('ABSPATH')) { exit; }
final class Maruderm_Rozetka_Shipments
{
    public const ENABLED = 'maruderm_rozetka_shipments_enabled';
    public const STATE = 'maruderm_rozetka_shipments_state';
    private const LOCK = 'maruderm_rozetka_shipments_lock';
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
        $rz = $client->order($uuid, true);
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
