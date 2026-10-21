<?php
/** Confirm COD receipts independently of shipment/order stages. */
if (! defined('ABSPATH')) { exit; }

final class Maruderm_KeyCRM_COD_Payment_Sync
{
    private const STATE = 'maruderm_keycrm_cod_payment_sync_state';
    private float $lastRequest = 0;

    public function register(): void
    {
        add_action('maruderm_keycrm_sync_new_ttn_statuses', [$this, 'run'], 30);
    }

    public function run(): void
    {
        // Use an isolated batch key with the existing owner-checked lock helper.
        $lock = Maruderm_KeyCRM_Order_Status_Sync::lock(-1);
        if ($lock === '') { return; }
        try {
            $state = get_option(self::STATE, []);
            $page = max(1, (int) ($state['next_page'] ?? 1));
            $list = $this->request('GET', '/order?filter[source_id]=2&include=payments,shipping.lastHistory&limit=10&page=' . $page);
            if (! is_array($list['data'] ?? null) || ! isset($list['last_page'])) {
                throw new RuntimeException('Invalid COD order list.');
            }
            $results = [];
            foreach ($list['data'] as $remote) {
                if ((int) ($remote['source_id'] ?? 0) !== 2 || ! ctype_digit((string) ($remote['source_uuid'] ?? ''))) { continue; }
                $id = (int) $remote['source_uuid'];
                $order = wc_get_order($id);
                if (! $order || $order->get_payment_method() !== 'cod') { continue; }
                try {
                    $results[$id] = $this->reconcileOrder($id);
                } catch (Throwable $e) {
                    $results[$id] = 'error';
                    wc_get_logger()->warning($e->getMessage(), ['source' => 'maruderm-keycrm-cod-payment-sync', 'order_id' => $id]);
                    if (in_array($e->getCode(), [401, 403, 429], true)) { throw $e; }
                }
            }
            update_option(self::STATE, ['next_page' => $page < (int) $list['last_page'] ? $page + 1 : 1,
                'checked_at' => gmdate('c'), 'results' => $results], false);
        } catch (Throwable $e) {
            // Keep the cursor: retry fresh reads next run, never replay a PUT.
            wc_get_logger()->warning($e->getMessage(), ['source' => 'maruderm-keycrm-cod-payment-sync']);
        } finally {
            Maruderm_KeyCRM_Order_Status_Sync::unlock(-1, $lock);
        }
    }

    /** ownerConfirmed is solely for an explicitly authorized, targeted WP-CLI repair. */
    public function reconcileOrder(int $id, bool $ownerConfirmed = false, bool $preview = false): string
    {
        $lock = Maruderm_KeyCRM_Order_Status_Sync::lock($id);
        if ($lock === '') { return 'busy'; }
        try {
            $order = wc_get_order($id);
            if (! $order || $order->get_payment_method() !== 'cod') { return 'skipped'; }
            $remoteId = (int) $order->get_meta('_keycrm_order_id');
            if ($remoteId <= 0) { return 'unlinked'; }
            $remote = $this->request('GET', '/order/' . $remoteId . '?include=payments,shipping.lastHistory');
            $settings = get_option('woocommerce_integration-keycrm_settings', []);
            $payment = self::confirmedPayment($remote, $id, $remoteId, (int) ($settings['cod'] ?? 0),
                $order->get_total(), $order->get_currency(), $ownerConfirmed);
            if ($payment === null) { return 'awaiting_confirmation'; }
            if (in_array($order->get_status(), ['cancelled', 'keycrm-19', 'failed', 'refunded'], true)) { return 'review'; }
            if ($preview) { return 'confirmed'; }

            // Re-read under the shared order lock before touching either payment.
            $fresh = $this->request('GET', '/order/' . $remoteId . '?include=payments,shipping.lastHistory');
            $order = wc_get_order($id);
            if (! $order || $order->get_payment_method() !== 'cod' || (int) $order->get_meta('_keycrm_order_id') !== $remoteId
                || in_array($order->get_status(), ['cancelled', 'keycrm-19', 'failed', 'refunded'], true)) { return 'review'; }
            $verifiedPayment = self::confirmedPayment($fresh, $id, $remoteId, (int) ($settings['cod'] ?? 0),
                $order->get_total(), $order->get_currency(), $ownerConfirmed);
            if ($verifiedPayment === null || $verifiedPayment['id'] !== $payment['id']
                || ($fresh['status_id'] ?? null) !== ($remote['status_id'] ?? null)
                || ($fresh['shipping']['tracking_code'] ?? null) !== ($remote['shipping']['tracking_code'] ?? null)) { return 'review'; }
            $payment = $verifiedPayment;
            $changed = false;
            if ($payment['status'] !== 'paid') {
                $paymentId = (int) $payment['id'];
                // Update the unique existing full COD payment; never create a second payment.
                $this->request('PUT', '/order/' . $remoteId . '/payment/' . $payment['id'],
                    ['status' => 'paid', 'payment_date' => gmdate('Y-m-d H:i:s')]);
                $readback = $this->request('GET', '/order/' . $remoteId . '?include=payments,shipping.lastHistory');
                $payment = self::confirmedPayment($readback, $id, $remoteId, (int) ($settings['cod'] ?? 0),
                    $order->get_total(), $order->get_currency(), false);
                if ($payment === null || $payment['status'] !== 'paid' || (int) $payment['id'] !== $paymentId) {
                    throw new RuntimeException('COD payment readback failed.');
                }
                $changed = true;
            }
            $order = wc_get_order($id);
            if (! $order || $order->get_payment_method() !== 'cod' || (int) $order->get_meta('_keycrm_order_id') !== $remoteId
                || in_array($order->get_status(), ['cancelled', 'keycrm-19', 'failed', 'refunded'], true)
                || (int) round((float) $order->get_total() * 100) !== (int) round((float) $payment['amount'] * 100)) { return 'review'; }
            // Preserve fulfillment, stock and transaction IDs. Terminal custom stages
            // are not eligible for WC payment_complete(), so record the receipt directly.
            if ($order->get_date_paid() === null) {
                $date = strtotime((string) ($payment['payment_date'] ?? '') . ' UTC');
                $order->set_date_paid($date !== false ? $date : time());
                $changed = true;
            }
            if (! $changed && (int) $order->get_meta('_keycrm_payment_id') === (int) $payment['id']
                && $order->get_meta('_keycrm_last_payment_status') === 'paid') { return 'matched'; }
            $order->update_meta_data('_keycrm_payment_id', $payment['id']);
            $order->update_meta_data('_keycrm_last_payment_status', 'paid');
            $order->save();
            if ($changed) { $order->add_order_note('COD payment confirmed and synchronized with KeyCRM; fulfillment stage preserved.'); }
            return $changed ? 'updated' : 'matched';
        } finally {
            Maruderm_KeyCRM_Order_Status_Sync::unlock($id, $lock);
        }
    }

    /** Pure decision: delivery alone is never evidence that the seller received COD. */
    public static function confirmedPayment(array $remote, int $wooId, int $remoteId, int $method, $total, string $currency, bool $ownerConfirmed): ?array
    {
        if ($method <= 0 || (int) ($remote['id'] ?? 0) !== $remoteId || (int) ($remote['source_id'] ?? 0) !== 2
            || (string) ($remote['source_uuid'] ?? '') !== (string) $wooId
            || ! in_array((int) ($remote['status_id'] ?? 0), [1, 2, 4, 8, 9, 10, 12, 20], true)
            || (int) round((float) ($remote['grand_total'] ?? 0) * 100) !== (int) round((float) $total * 100)
            || (float) $total <= 0 || $currency !== 'UAH') { return null; }
        $payments = $remote['payments'] ?? [];
        // Cancelled payments (e.g. replaced after a checkout method change) are ignored, as KeyCRM does.
        $payments = is_array($payments) ? array_values(array_filter($payments, static fn($p) => is_array($p) && ($p['status'] ?? '') !== 'canceled')) : $payments;
        // Split, partial and expense payments require manual reconciliation.
        if (! is_array($payments) || count($payments) !== 1) { return null; }
        $payment = reset($payments);
        if (! is_array($payment) || (int) ($payment['id'] ?? 0) <= 0 || ! empty($payment['is_expense'])
            || (int) ($payment['payment_method_id'] ?? 0) !== $method
            || ($payment['source_currency'] ?? '') !== $currency
            || (int) round((float) ($payment['amount'] ?? 0) * 100) !== (int) round((float) $total * 100)
            || ! in_array($payment['status'] ?? '', ['paid', 'not_paid'], true)) { return null; }
        $shipping = $remote['shipping'] ?? [];
        $history = $shipping['last_history'] ?? [];
        $received = ($history['shipping_status'] ?? $shipping['shipping_status'] ?? '') === 'cash_recived'
            && ! empty($shipping['tracking_code'])
            && ($history['tracking_code'] ?? '') === $shipping['tracking_code'];
        // An owner-confirmed repair is restricted to an already completed order.
        if ($payment['status'] !== 'paid' && ! $received
            && ! ($ownerConfirmed && (int) ($remote['status_id'] ?? 0) === 12)) { return null; }
        return $payment;
    }

    private function request(string $method, string $path, array $body = []): array
    {
        $settings = get_option('woocommerce_integration-keycrm_settings', []);
        if (empty($settings['api_key'])) { throw new RuntimeException('KeyCRM token unavailable.'); }
        $wait = 1.1 - (microtime(true) - $this->lastRequest);
        if ($wait > 0) { usleep((int) ceil($wait * 1000000)); }
        $this->lastRequest = microtime(true);
        $args = ['method' => $method, 'timeout' => 15, 'headers' => [
            'Authorization' => 'Bearer ' . $settings['api_key'], 'Accept' => 'application/json', 'Content-Type' => 'application/json']];
        if ($body !== []) { $args['body'] = wp_json_encode($body); }
        $response = wp_remote_request('https://openapi.keycrm.app/v1' . $path, $args);
        if (is_wp_error($response)) { throw new RuntimeException('KeyCRM COD request failed.'); }
        $code = wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300 || ! is_array($data)) { throw new RuntimeException('KeyCRM COD request rejected (HTTP ' . $code . ').', $code); }
        return $data;
    }
}

(new Maruderm_KeyCRM_COD_Payment_Sync())->register();
