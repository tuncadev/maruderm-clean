<?php

namespace Maruderm\CrmWebhooks;

use RuntimeException;

/** Explicit native WooCommerce webhook setup. Ordinary requests never save options, orders or hooks. */
final class Registrar
{
    private const PREFIX = Config::PREFIX;

    private Config $config;
    private array $receipt = [];

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    public function plan(array $options = []): array
    {
        if (!class_exists('WC_Webhook')) {
            throw new RuntimeException('woocommerce_unavailable');
        }
        $settings = $this->config->settings($options);
        $source = parse_url($settings['source']);
        $target = parse_url($settings['delivery_url']);
        foreach ([$source, $target] as $parts) {
            if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
                || (isset($parts['port']) && $parts['port'] !== 443)) {
                throw new RuntimeException('invalid_endpoint');
            }
        }
        $targets = ['maruderm.dev' => 'crm.maruderm.local', 'wp.maruderm.com.ua' => 'crm.maruderm.com.ua', 'maruderm.com.ua' => 'crm.maruderm.com.ua'];
        if (($targets[$source['host']] ?? null) !== $target['host']
            || ($target['path'] ?? '') !== '/api/v1/webhooks/woocommerce/orders') {
            throw new RuntimeException('endpoint_scope_mismatch');
        }
        $blockers = [];
        if ($settings['user_id'] < 1 || !user_can($settings['user_id'], 'read_private_shop_orders')) {
            $blockers[] = 'existing_order_reader_required';
        }
        if (wp_http_validate_url($settings['delivery_url']) === false) {
            $blockers[] = 'callback_rejected_by_wordpress_url_safety';
        }
        $hooks = $this->existing();
        $existing = [];
        foreach ($hooks as $topic => $hook) {
            if (!in_array($topic, $settings['topics'], true)
                || $hook->get_delivery_url() !== $settings['delivery_url']
                || $hook->get_user_id() !== $settings['user_id']) {
                $blockers[] = 'existing_webhook_conflict';
            }
            $existing[] = ['id' => $hook->get_id(), 'topic' => $topic, 'status' => $hook->get_status()];
        }
        $plan = $settings + ['existing' => $existing];
        $code = 'WPCRM-'.strtoupper(substr(hash('sha256', json_encode($plan, JSON_UNESCAPED_SLASHES)), 0, 10));

        return $plan + ['confirmation' => $code, 'blockers' => array_values(array_unique($blockers)),
            'credential_input' => 'private environment or stdin only; never a command argument',
            'order_writes' => false, 'automatic_registration' => false];
    }

    public function register(array $options, string $secret, string $confirmation): array
    {
        $plan = $this->plan($options);
        if (!hash_equals($plan['confirmation'], $confirmation) || $plan['blockers'] !== []) {
            throw new RuntimeException('registration_not_approved_or_blocked');
        }
        if (!preg_match('/^[a-f0-9]{64}$/D', $secret)) {
            throw new RuntimeException('approved_signing_secret_required');
        }
        $hooks = $this->existing();
        foreach ($hooks as $hook) {
            if (!hash_equals($hook->get_secret(), $secret)) {
                throw new RuntimeException('credential_replacement_requires_separate_approval');
            }
        }
        $this->probe($plan, $secret);
        foreach ($plan['topics'] as $topic) {
            $hook = $hooks[$topic] ?? new \WC_Webhook();
            if (!$hook->get_id()) {
                $hook->set_name(self::PREFIX.$topic);
                $hook->set_topic($topic);
                $hook->set_delivery_url($plan['delivery_url']);
                $hook->set_user_id($plan['user_id']);
                $hook->set_secret($secret);
                $hook->set_api_version('wp_api_v3');
                $hook->set_status('paused');
                $hook->save();
            }
            $this->receipt[$topic] = ['id' => $hook->get_id(), 'topic' => $topic, 'status' => $hook->get_status()];
            if ($hook->get_status() !== 'active') {
                if ($hook->deliver_ping() !== true) {
                    throw new RuntimeException('ping_failed_webhook_left_paused');
                }
                $hook->set_status('active');
                $hook->save();
            }
            $this->receipt[$topic]['status'] = $hook->get_status();
        }

        return ['status' => 'registered', 'webhooks' => $this->receipt(), 'order_writes' => false];
    }

    public function receipt(): array
    {
        return array_values($this->receipt);
    }

    private function existing(): array
    {
        $ids = \WC_Data_Store::load('webhook')->search_webhooks(['limit' => -1, 'search' => self::PREFIX]);
        $hooks = [];
        foreach ($ids as $id) {
            $hook = wc_get_webhook($id);
            if (!$hook || $hook->get_name() !== self::PREFIX.$hook->get_topic() || isset($hooks[$hook->get_topic()])) {
                throw new RuntimeException('existing_webhook_conflict');
            }
            $hooks[$hook->get_topic()] = $hook;
        }
        ksort($hooks);

        return $hooks;
    }

    /** A signed invalid-order probe checks the receiver and shared secret without enqueueing or changing an order. */
    private function probe(array $plan, string $secret): void
    {
        $body = '{"id":0}';
        $response = wp_safe_remote_post($plan['delivery_url'], [
            'timeout' => 10, 'redirection' => 0, 'sslverify' => true,
            'headers' => [
                'Content-Type' => 'application/json',
                'X-WC-Webhook-Source' => $plan['source'].'/',
                'X-WC-Webhook-Topic' => 'order.updated',
                'X-WC-Webhook-Signature' => base64_encode(hash_hmac('sha256', $body, $secret, true)),
            ],
            'body' => $body,
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 422) {
            throw new RuntimeException('receiver_or_signing_key_unavailable');
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data) || ($data['code'] ?? null) !== 'invalid_order') {
            throw new RuntimeException('receiver_contract_unverified');
        }
    }
}
