<?php
/** Offline regression suite: no WordPress boot, credentials, or external requests. */
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function absint($v) { return abs((int) $v); }
function get_option(...$args) { return ['api_key' => 'test-only', 'cod' => 6, 'hutko' => 2, 'bacs' => 3]; }
function wc_get_order($id) { return $GLOBALS['order']; }
class WC_Order {
    public string $method = 'bacs';
    public string $status = 'on-hold';
    public float $total = 981.0;
    public bool $paid = false;
    public $datePaid = null;
    public array $meta = ['_keycrm_order_id' => 38];
    public array $notes = [];
    function get_meta($k) { return $this->meta[$k] ?? ''; }
    function get_payment_method() { return $this->method; }
    function get_total() { return $this->total; }
    function get_status() { return $this->status; }
    function is_paid() { return $this->paid; }
    function get_date_paid() { return $this->datePaid; }
    function get_id() { return 6632; }
    function add_order_note($n) { $this->notes[] = $n; }
}
require __DIR__ . '/../wp-content/mu-plugins/keycrm-payment-details-sync.php';

$checks = 0;
function check(bool $ok, string $name): void { global $checks; ++$checks; if (! $ok) { throw new RuntimeException($name); } }

/** In-memory KeyCRM order with payments; records writes. */
function crm(array $payments, bool $ignoreCancel = false): array {
    $state = new ArrayObject(['payments' => $payments, 'writes' => [], 'next' => 500]);
    $fn = function (string $method, string $path, array $body = []) use ($state, $ignoreCancel) {
        if ($method === 'GET') { return ['id' => 38, 'payments' => $state['payments']]; }
        $state['writes'] = array_merge($state['writes'], [[$method, $path, $body]]);
        if ($method === 'POST') { $state['payments'] = array_merge($state['payments'], [$body + ['id' => $state['next']]]); $state['next']++; return []; }
        preg_match('#/payment/(\d+)$#', $path, $m);
        $payments = $state['payments'];
        foreach ($payments as &$p) { if ((int) $p['id'] === (int) $m[1] && ! $ignoreCancel) { $p['status'] = $body['status']; } }
        $state['payments'] = $payments;
        return [];
    };
    return [$state, $fn];
}
$card = ['id' => 176, 'payment_method_id' => 2, 'amount' => 981, 'status' => 'not_paid'];
$sync = new Maruderm_KeyCRM_Payment_Details_Sync();

// Method changed during checkout: add the right payment, cancel the old one, nothing deleted.
$order = new WC_Order();
[$s, $fn] = crm([$card]);
check($sync->reconcile($order, $fn) === 'replaced', 'Changed method is replaced');
check($s['writes'][0] === ['POST', '/order/38/payment', ['payment_method_id' => 3, 'amount' => 981.0, 'status' => 'not_paid', 'description' => 'Woo #6632']], 'New payment carries method and total');
check($s['writes'][1] === ['PUT', '/order/38/payment/176', ['status' => 'canceled']], 'Old payment cancelled, not deleted');
check(count($s['payments']) === 2 && count(Maruderm_KeyCRM_Payment_Details_Sync::active_payments(['payments' => $s['payments']])) === 1, 'One active payment remains');
check($sync->reconcile($order, $fn) === 'matched' && count($s['writes']) === 2, 'Idempotent after replacement');

// Amount changed (products edited) is replaced the same way.
$order = new WC_Order(); $order->method = 'cod'; $order->total = 1200.0;
[$s, $fn] = crm([['id' => 10, 'payment_method_id' => 6, 'amount' => 981, 'status' => 'not_paid']]);
check($sync->reconcile($order, $fn) === 'replaced' && $s['writes'][0][2]['amount'] === 1200.0, 'Total change replaced');

foreach (['pending', 'processing', 'keycrm-new', 'confirmed', 'wait-prepayment'] as $status) {
    $o = new WC_Order(); $o->status = $status; [$s, $fn] = crm([$card]);
    check($sync->reconcile($o, $fn) === 'replaced', "Open status $status corrected");
}

// Never touch paid, split, missing or cancelled-order payments.
$order = new WC_Order();
[$s, $fn] = crm([['id' => 1, 'payment_method_id' => 2, 'amount' => 981, 'status' => 'paid']]);
check($sync->reconcile($order, $fn) === 'skipped' && $s['writes'] === [], 'Paid payment untouched');
[$s, $fn] = crm([$card, ['id' => 2, 'payment_method_id' => 3, 'amount' => 100, 'status' => 'not_paid']]);
check($sync->reconcile($order, $fn) === 'skipped' && $s['writes'] === [], 'Split payments left to the manager');
[$s, $fn] = crm([]);
check($sync->reconcile($order, $fn) === 'skipped', 'No payment yet: nothing created here');
[$s, $fn] = crm([$card, ['id' => 9, 'payment_method_id' => 3, 'amount' => 981, 'status' => 'canceled']]);
check($sync->reconcile($order, $fn) === 'replaced', 'Earlier cancelled payments are ignored');
foreach (['cancelled', 'refunded', 'failed', 'checkout-draft', 'keycrm-19', 'keycrm-12', 'completed', 'ttn-created', 'ready-to-send', 'departing', 'keycrm-20'] as $status) {
    $o = new WC_Order(); $o->status = $status; [$s, $fn] = crm([$card]);
    check($sync->reconcile($o, $fn) === 'skipped' && $s['writes'] === [], "Status $status skipped");
}
$o = new WC_Order(); $o->paid = true; $o->datePaid = new DateTimeImmutable(); [$s, $fn] = crm([$card]);
check($sync->reconcile($o, $fn) === 'skipped', 'Woo-paid orders are handled by the payment sync');
$o = new WC_Order(); $o->meta = []; [$s, $fn] = crm([$card]);
check($sync->reconcile($o, $fn) === 'skipped', 'Unlinked order skipped');
$o = new WC_Order(); $o->method = 'cheque_unknown'; [$s, $fn] = crm([$card]);
check($sync->reconcile($o, $fn) === 'skipped', 'Unmapped method skipped');

// A cancel that does not take effect is reported, never silently accepted.
$order = new WC_Order();
[$s, $fn] = crm([$card], true);
try { $sync->reconcile($order, $fn); check(false, 'Unconfirmed replacement must throw'); } catch (RuntimeException $e) { check(str_contains($e->getMessage(), 'not confirmed'), 'Unconfirmed replacement reported'); }

echo "KeyCRM payment details sync: {$checks} checks passed\n";
