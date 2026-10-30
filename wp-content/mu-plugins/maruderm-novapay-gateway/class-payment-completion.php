<?php
/**
 * Completes NovaPay payments the way WC_Order::payment_complete() would.
 *
 * The NovaPay plugin marks a paid session with update_status('processing') only, so
 * `woocommerce_payment_complete` never fires. That event advances the KeyCRM stage to
 * Paid (keycrm-order-status-sync.php) like HUTKO orders. Its other listeners (stock
 * reduction, reserved-stock release, paying-customer flag, KeyCRM payment sync) are
 * idempotent. Fired once per order, guarded by order meta.
 *
 * @package Maruderm
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

final class Maruderm_NovaPay_Payment_Completion
{
    private const COMPLETED_META = '_maruderm_novapay_payment_completed';

    public function register(): void
    {
        // After the KeyCRM stage (1), payment (20) and payment-details (25) handlers.
        add_action('woocommerce_order_status_changed', [$this, 'complete'], 40, 4);
    }

    public function complete(int $order_id, string $from, string $to, $order): void
    {
        if (! $order instanceof WC_Order || $order->get_payment_method() !== Maruderm_NovaPay_Env_Config::GATEWAY_ID
            || $to !== 'processing' || ! in_array($from, ['pending', 'failed', 'on-hold'], true)
            || $order->get_date_paid() === null || $order->get_meta(self::COMPLETED_META) !== '') {
            return;
        }

        $order->update_meta_data(self::COMPLETED_META, (string) time());
        $order->save_meta_data();

        do_action('woocommerce_payment_complete', $order_id, $order->get_transaction_id());
    }
}
