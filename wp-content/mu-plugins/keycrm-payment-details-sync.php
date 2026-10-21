<?php
/**
 * Keeps the unpaid KeyCRM payment of a website order in step with WooCommerce (method and amount).
 *
 * The woo-keycrm plugin creates the KeyCRM payment on the first checkout attempt and never updates it, so a buyer who
 * switches from card to bank transfer leaves KeyCRM showing the card (owner report 2026-10-21, Woo 6632 / KeyCRM 38).
 * KeyCRM's public API ignores payment_method_id on update, so the payment is replaced instead: a new unpaid payment
 * with the current method and total is added, then the old one is cancelled. Nothing is deleted; paid payments are
 * never touched, nor are orders past the pre-shipping stages; KeyCRM ignores cancelled payments in payment status and automation conditions.
 *
 * @package Maruderm
 */

if (! defined('ABSPATH')) {
    exit;
}

final class Maruderm_KeyCRM_Payment_Details_Sync
{
    private const API_BASE_URL = 'https://openapi.keycrm.app/v1';
    private const SETTINGS_OPTION = 'woocommerce_integration-keycrm_settings';
    private const ORDER_ID_META = '_keycrm_order_id';
    private const LOG_SOURCE = 'maruderm-keycrm-payment-details-sync';
    /** Only open orders before the TTN: finished orders keep their payment history (COD reconciliation owns those). */
    private const OPEN_STATUSES = ['pending', 'on-hold', 'processing', 'keycrm-new', 'confirmed', 'wait-prepayment'];

    /** @var array<int, bool> */
    private array $processed = [];

    public function register(): void
    {
        // After woo-keycrm (priority 10/11) has created or updated the KeyCRM order.
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'handle_order'], 30);
        add_action('woocommerce_checkout_order_processed', [$this, 'handle_order'], 30);
        add_action('woocommerce_process_shop_order_meta', [$this, 'handle_order'], 30);
        add_action('woocommerce_order_status_changed', [$this, 'handle_status_change'], 25, 4);
    }

    public function handle_status_change(int $order_id, string $from, string $to, $order): void
    {
        $this->handle_order($order instanceof WC_Order ? $order : $order_id);
    }

    /** @param int|WC_Order $order */
    public function handle_order($order): void
    {
        $order = $order instanceof WC_Order ? $order : wc_get_order((int) $order);
        if (! $order instanceof WC_Order || isset($this->processed[$order->get_id()])) {
            return;
        }
        $this->processed[$order->get_id()] = true;
        try {
            $result = $this->reconcile($order, [$this, 'request']);
            if ($result === 'replaced') {
                $order->add_order_note('Оплату в KeyCRM оновлено: спосіб і сума відповідають замовленню.');
            }
        } catch (Throwable $e) {
            $this->log('error', $e->getMessage(), $order->get_id());
        }
    }

    /**
     * @param callable $request fn(string $method, string $path, array $body = []): array — injectable for tests.
     * @return string skipped|matched|replaced
     */
    public function reconcile(WC_Order $order, callable $request): string
    {
        $crm_id = absint($order->get_meta(self::ORDER_ID_META));
        $method_id = self::mapped_method($order);
        $total = round((float) $order->get_total(), 2);
        if ($crm_id <= 0 || $method_id <= 0 || $total <= 0 || ! in_array($order->get_status(), self::OPEN_STATUSES, true)
            || ($order->is_paid() && $order->get_date_paid() !== null)) {
            return 'skipped';
        }

        $active = self::active_payments($request('GET', '/order/' . $crm_id . '?include=payments'));
        if (count($active) !== 1) {
            return 'skipped'; // None yet, or a split the manager handles; never guess.
        }
        $old = $active[0];
        if (($old['status'] ?? '') !== 'not_paid') {
            return 'skipped'; // Paid or part-paid payments are never replaced.
        }
        if ((int) ($old['payment_method_id'] ?? 0) === $method_id && abs((float) ($old['amount'] ?? 0) - $total) < 0.01) {
            return 'matched';
        }

        // Add first, then cancel: a failure leaves at most a duplicate that the read-back reports, never no payment.
        $request('POST', '/order/' . $crm_id . '/payment', [
            'payment_method_id' => $method_id,
            'amount' => $total,
            'status' => 'not_paid',
            'description' => 'Woo #' . $order->get_id(),
        ]);
        $request('PUT', '/order/' . $crm_id . '/payment/' . (int) $old['id'], ['status' => 'canceled']);

        $after = self::active_payments($request('GET', '/order/' . $crm_id . '?include=payments'));
        if (count($after) !== 1 || (int) ($after[0]['payment_method_id'] ?? 0) !== $method_id
            || abs((float) ($after[0]['amount'] ?? 0) - $total) >= 0.01 || ($after[0]['status'] ?? '') !== 'not_paid') {
            throw new RuntimeException('KeyCRM payment replacement not confirmed for order ' . $crm_id . '; check payments manually.');
        }
        $this->log('info', sprintf('KeyCRM #%d: payment %d replaced (method %d, amount %.2f).', $crm_id, (int) $old['id'], $method_id, $total), $order->get_id());
        return 'replaced';
    }

    /** Payments KeyCRM still counts: not cancelled and not expenses. */
    public static function active_payments(array $crm_order): array
    {
        $payments = is_array($crm_order['payments'] ?? null) ? $crm_order['payments'] : [];
        return array_values(array_filter($payments, fn($p) => is_array($p) && ($p['status'] ?? '') !== 'canceled' && empty($p['is_expense'])));
    }

    private static function mapped_method(WC_Order $order): int
    {
        $settings = get_option(self::SETTINGS_OPTION, []);
        return is_array($settings) ? absint($settings[$order->get_payment_method()] ?? 0) : 0;
    }

    public function request(string $method, string $path, array $body = []): array
    {
        $settings = get_option(self::SETTINGS_OPTION, []);
        $token = is_array($settings) ? trim((string) ($settings['api_key'] ?? '')) : '';
        if ($token === '') {
            throw new RuntimeException('KeyCRM API key is missing.');
        }
        $args = ['method' => $method, 'timeout' => 20, 'redirection' => 0,
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json', 'Content-Type' => 'application/json']];
        if ($body !== []) {
            $args['body'] = wp_json_encode($body);
        }
        $response = wp_remote_request(self::API_BASE_URL . $path, $args);
        if (is_wp_error($response)) {
            throw new RuntimeException('KeyCRM connection error.');
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException('KeyCRM HTTP ' . $code . ' for ' . $method . ' ' . strtok($path, '?'));
        }
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        return is_array($data) ? $data : [];
    }

    private function log(string $level, string $message, int $order_id): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->log($level, $message, ['source' => self::LOG_SOURCE, 'order_id' => $order_id]);
        }
    }
}

(new Maruderm_KeyCRM_Payment_Details_Sync())->register();
