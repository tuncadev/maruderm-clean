<?php
/**
 * Tags new Nova Poshta orders in KeyCRM with the box to use. KeyCRM owns everything else: its delayed TTN triggers
 * read the tag and create the TTN with the matching shipment template (owner decision 2026-10-21).
 */
final class Maruderm_KeyCRM_Box_Tagger
{
    public const ENABLED = 'maruderm_keycrm_box_tagger_enabled';
    public const STATE = 'maruderm_keycrm_box_tagger_state';
    private const LOCK = 'maruderm_keycrm_box_tagger_lock';
    private const LOG = 'maruderm-keycrm-box-tagger';
    private const SOURCES = [2, 3, 7, 8, 9];
    private const OPEN_STAGES = [1, 2, 4, 20];
    private const NOVA_POSHTA = 1;
    private const PAGES = 2;

    private float $last_request = 0;

    public function register(): void
    {
        add_action('maruderm_keycrm_sync_new_ttn_statuses', [$this, 'run'], 5);
        add_action('admin_notices', [$this, 'notice']);
        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('keycrm-box preview', function () {
                WP_CLI::line(wp_json_encode($this->tag([$this, 'crm'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            });
        }
    }

    public function run(): void
    {
        if (! get_option(self::ENABLED, false)) { return; }
        $lock = ['owner' => wp_generate_uuid4(), 'expires' => time() + 240];
        $old = get_option(self::LOCK);
        if (is_array($old) && ($old['expires'] ?? 0) < time()) { $this->unlock($old); }
        if (! add_option(self::LOCK, $lock, '', false)) { return; }
        try {
            $report = $this->tag([$this, 'crm'], false);
            $state = get_option(self::STATE, []);
            foreach ($report['orders'] as $row) {
                if ($row['action'] === 'error' || $row['box'] === Maruderm_KeyCRM_Box_Policy::MANUAL || ! empty($row['missing'])) {
                    $state['review'][(string) $row['id']] = $row;
                }
            }
            $state['review'] = array_slice($state['review'] ?? [], -30, null, true);
            unset($state['error']);
            $state['checked_at'] = gmdate('c');
            update_option(self::STATE, $state, false);
        } catch (Throwable $e) {
            $state = get_option(self::STATE, []);
            $state['error'] = $e->getMessage();
            update_option(self::STATE, $state, false);
            wc_get_logger()->error($e->getMessage(), ['source' => self::LOG]);
        } finally { $this->unlock($lock); }
    }

    /** @param callable $crm fn(string $method, string $path): array — injectable for offline tests. */
    public function tag(callable $crm, bool $preview = true): array
    {
        $report = ['preview' => $preview, 'orders' => []];
        for ($page = 1; $page <= self::PAGES; $page++) {
            $list = $crm('GET', '/order?limit=50&sort=-id&page=' . $page . '&include=products.offer,shipping,tags');
            foreach ($list['data'] ?? [] as $order) {
                if (! self::eligible($order)) { continue; }
                $id = (int) $order['id'];
                $decision = Maruderm_KeyCRM_Box_Policy::choose(self::lines($order));
                $row = ['id' => $id, 'source' => (int) $order['source_id'], 'box' => $decision['box'], 'reason' => $decision['reason'], 'missing' => $decision['missing']];
                try {
                    if ($preview) {
                        $row['action'] = 'would_tag';
                    } else {
                        // Fresh read: a manager may have tagged the box, added a TTN or moved the order meanwhile.
                        $fresh = $crm('GET', '/order/' . $id . '?include=products.offer,shipping,tags');
                        if (! self::eligible($fresh) || Maruderm_KeyCRM_Box_Policy::choose(self::lines($fresh))['box'] !== $decision['box']) {
                            $row['action'] = 'skipped';
                        } else {
                            $tag = Maruderm_KeyCRM_Box_Policy::TAGS[$decision['box']];
                            $crm('POST', '/order/' . $id . '/tag/' . $tag);
                            $verified = $crm('GET', '/order/' . $id . '?include=tags');
                            if (! in_array($tag, self::tagIds($verified), true)) { throw new RuntimeException('Тег коробки не підтверджено'); }
                            $row['action'] = 'tagged';
                            wc_get_logger()->info(sprintf('KeyCRM #%d: box %s', $id, $decision['box']), ['source' => self::LOG]);
                        }
                    }
                } catch (Throwable $e) {
                    $row['action'] = 'error';
                    $row['reason'] = $e->getMessage();
                    if (in_array($e->getCode(), [401, 403, 429], true)) { $report['orders'][] = $row; return $report; }
                }
                $report['orders'][] = $row;
            }
            if ($page >= (int) ($list['last_page'] ?? 1)) { break; }
        }
        return $report;
    }

    public static function eligible(array $order): bool
    {
        return in_array((int) ($order['source_id'] ?? 0), self::SOURCES, true)
            && in_array((int) ($order['status_id'] ?? 0), self::OPEN_STAGES, true)
            && (int) ($order['shipping']['delivery_service_id'] ?? 0) === self::NOVA_POSHTA
            && trim((string) ($order['shipping']['tracking_code'] ?? '')) === ''
            && ! array_intersect(self::tagIds($order), Maruderm_KeyCRM_Box_Policy::TAGS);
    }

    public static function lines(array $order): array
    {
        $lines = [];
        foreach ($order['products'] ?? [] as $product) {
            $offer = is_array($product['offer'] ?? null) ? $product['offer'] : [];
            $dims = [(float) ($offer['length'] ?? 0), (float) ($offer['width'] ?? 0), (float) ($offer['height'] ?? 0)];
            $lines[] = ['sku' => (string) ($offer['sku'] ?? $product['sku'] ?? ''), 'quantity' => (int) ($product['quantity'] ?? 0),
                'dims' => min($dims) > 0 ? $dims : null];
        }
        return $lines;
    }

    private static function tagIds(array $order): array
    {
        return array_map(fn($t) => (int) ($t['id'] ?? 0), is_array($order['tags'] ?? null) ? $order['tags'] : []);
    }

    public function crm(string $method, string $path): array
    {
        $settings = get_option('woocommerce_integration-keycrm_settings', []);
        $token = trim((string) ($settings['api_key'] ?? ''));
        if ($token === '') { throw new RuntimeException('Відсутній ключ KeyCRM'); }
        $wait = 1.1 - (microtime(true) - $this->last_request);
        if ($wait > 0) { usleep((int) ($wait * 1000000)); }
        $this->last_request = microtime(true);
        $response = wp_remote_request('https://openapi.keycrm.app/v1' . $path, ['method' => $method, 'timeout' => 20, 'redirection' => 0,
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json']]);
        if (is_wp_error($response)) { throw new RuntimeException('Помилка з’єднання з KeyCRM'); }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) { throw new RuntimeException('KeyCRM HTTP ' . $code, $code); }
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        return is_array($data) ? $data : [];
    }

    public function notice(): void
    {
        if (! current_user_can('manage_woocommerce')) { return; }
        $state = get_option(self::STATE, []);
        if (empty($state['review']) && empty($state['error'])) { return; }
        echo '<div class="notice notice-warning"><p>KeyCRM коробки: потрібна перевірка.</p><ul>';
        foreach ($state['review'] ?? [] as $row) {
            $missing = empty($row['missing']) ? '' : ' (немає габаритів: ' . implode(', ', $row['missing']) . ')';
            echo '<li>' . esc_html('KeyCRM #' . $row['id'] . ': ' . $row['reason'] . $missing) . '</li>';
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
