<?php
/** Offline COD receipt/identity/retry tests: no WordPress boot or real requests. */
define('ABSPATH', __DIR__);
$calls = []; $failWrite = false; $failReadback = false; $beforeFresh = null; $reads = 0;
function add_action(...$args) {}
function get_option($key, $default = []) { return $key === 'wcus_nova_post_api_key' ? ($GLOBALS['np_key'] ?? '') : ['api_key' => 'fixture', 'cod' => 6]; }
function wc_get_order($id) { return $GLOBALS['order']; }
function wp_json_encode($value) { return json_encode($value); }
function is_wp_error($value) { return false; }
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return json_encode($r['data']); }
function wp_remote_post($url, $args) {
    return ['code' => 200, 'data' => ['success' => true, 'data' => [$GLOBALS['np_document']]]];
}
function wp_remote_request($url, $args) {
    $GLOBALS['calls'][] = [$args['method'], $url, json_decode($args['body'] ?? '{}', true)];
    if ($args['method'] === 'PUT') {
        if ($GLOBALS['failWrite']) { return ['code' => 503, 'data' => []]; }
        $GLOBALS['remote']['payments'][0]['status'] = 'paid';
        $GLOBALS['remote']['payments'][0]['payment_date'] = '2026-09-30 12:00:00';
    } else {
        ++$GLOBALS['reads'];
        if ($GLOBALS['reads'] === 2 && $GLOBALS['beforeFresh']) { ($GLOBALS['beforeFresh'])(); }
        if ($GLOBALS['reads'] === 3 && $GLOBALS['failReadback']) { return ['code' => 503, 'data' => []]; }
    }
    return ['code' => 200, 'data' => $GLOBALS['remote']];
}
class Maruderm_KeyCRM_Order_Status_Sync {
    static array $locks = [];
    static function lock($id) { if (isset(self::$locks[$id])) { return ''; } return self::$locks[$id] = 'fixture'; }
    static function unlock($id, $token) { unset(self::$locks[$id]); }
}
class WC_Order {
    public $date = null; public $status = 'keycrm-12'; public $method = 'cod'; public $total = '630.00';
    public array $meta = ['_keycrm_order_id' => 25]; public array $notes = []; public int $saves = 0;
    function get_payment_method() { return $this->method; }
    function get_meta($key) { return $this->meta[$key] ?? ''; }
    function get_total() { return $this->total; }
    function get_currency() { return 'UAH'; }
    function get_status() { return $this->status; }
    function get_date_paid() { return $this->date; }
    function set_date_paid($value) { $this->date = $value; }
    function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    function save() { ++$this->saves; }
    function add_order_note($note) { $this->notes[] = $note; }
}
require __DIR__ . '/../wp-content/mu-plugins/keycrm-cod-payment-sync.php';
$checks = 0;
function check($value, $name) { ++$GLOBALS['checks']; if (! $value) { throw new RuntimeException($name); } }
function fixture(): array {
    return ['id' => 25, 'source_id' => 2, 'source_uuid' => '6620', 'status_id' => 12, 'grand_total' => 630,
        'payments' => [['id' => 24, 'amount' => 630, 'payment_method_id' => 6, 'source_currency' => 'UAH',
            'status' => 'not_paid', 'is_expense' => false]],
        'shipping' => ['tracking_code' => '20451547327558', 'shipping_status' => 'delivered',
            'last_history' => ['tracking_code' => '20451547327558', 'shipping_status' => 'delivered']]];
}
function decision($r, $owner = false) { return Maruderm_KeyCRM_COD_Payment_Sync::confirmedPayment($r, 6620, 25, 6, '630.00', 'UAH', $owner); }
function reconcile($owner = false, $preview = false) {
    $sync = new Maruderm_KeyCRM_COD_Payment_Sync();
    // Disable pacing for local mocked tests only.
    (new ReflectionProperty($sync, 'lastRequest'))->setValue($sync, -100);
    return $sync->reconcileOrder(6620, $owner, $preview);
}
function resetFixture() {
    $GLOBALS['order'] = new WC_Order(); $GLOBALS['remote'] = fixture(); $GLOBALS['calls'] = [];
    $GLOBALS['reads'] = 0; $GLOBALS['failWrite'] = false; $GLOBALS['failReadback'] = false; $GLOBALS['beforeFresh'] = null;
    $GLOBALS['np_key'] = '';
}
$r = fixture();
check(decision($r) === null, 'Delivery is not confirmed payment');
$r['shipping']['last_history']['shipping_status'] = 'cash_received';
check(decision($r)['id'] === 24, 'Actual KeyCRM cash_received spelling confirms payment');
$r = fixture(); $r['shipping']['last_history']['shipping_status'] = 'cash_recived';
$r['payments'][] = ['id' => 99, 'payment_method_id' => 2, 'amount' => '630.00', 'source_currency' => 'UAH', 'status' => 'canceled', 'is_expense' => false];
check((int) (decision($r)['id'] ?? 0) === (int) $r['payments'][0]['id'], 'Cancelled replaced payment is ignored');
foreach (['invoice', 'transit', 'pickup', 'delivered', 'cash_on_delivery', 'returned', 'unknown'] as $status) {
    $r = fixture(); $r['shipping']['last_history']['shipping_status'] = $status;
    check(decision($r) === null, 'Do not assert payment from ' . $status);
}
$r = fixture(); $r['shipping']['last_history']['shipping_status'] = 'cash_recived';
check(decision($r)['id'] === 24, 'Explicit COD received can confirm existing payment');
check(decision(fixture(), true)['id'] === 24, 'Owner-confirmed completed-order repair');
foreach (['source_id' => 7, 'source_uuid' => '6621', 'id' => 26, 'grand_total' => 500, 'status_id' => 19] as $key => $value) {
    $r = fixture(); $r[$key] = $value; check(decision($r, true) === null, 'Reject identity/total/terminal conflict ' . $key);
}
foreach (['amount' => 500, 'payment_method_id' => 1, 'source_currency' => 'USD', 'is_expense' => true, 'status' => 'canceled', 'id' => 0] as $key => $value) {
    $r = fixture(); $r['payments'][0][$key] = $value; check(decision($r, true) === null, 'Reject payment conflict ' . $key);
}
$r = fixture(); $r['payments'][] = $r['payments'][0]; check(decision($r, true) === null, 'No automatic split payment');
$r['payments'] = []; check(decision($r, true) === null, 'Never fabricate a missing payment');
$r = fixture(); $r['shipping']['last_history']['shipping_status'] = 'cash_recived';
$r['shipping']['last_history']['tracking_code'] = 'other'; check(decision($r) === null, 'Reject stale tracking');

resetFixture(); check(reconcile() === 'awaiting_confirmation', 'Delivered order waits');
check(count($calls) === 1 && $order->date === null, 'No payment writes for delivery');
resetFixture(); check(reconcile(true, true) === 'confirmed', 'Read-only repair preview');
check(count($calls) === 1 && $order->saves === 0, 'Preview cannot write');
resetFixture(); check(reconcile(true) === 'updated', 'Repair recorded payment');
check($remote['payments'][0]['status'] === 'paid' && count($remote['payments']) === 1, 'One existing payment updated');
check($order->date !== null && $order->status === 'keycrm-12', 'Paid date set without reopening fulfillment');
check($order->meta['_keycrm_payment_id'] === 24, 'Stored exact payment ID');
check(array_keys($calls[2][2]) === ['status', 'payment_date'], 'Payment write has no stage or method mutation');
$before = $order->date; $notes = count($order->notes); $calls = []; $reads = 0;
check(reconcile() === 'matched' && count($calls) === 2, 'Repeated cron does not write payment');
check($order->date === $before && count($order->notes) === $notes && $order->saves === 1, 'Repeat preserves receipt and audit');
resetFixture(); $remote['payments'][0]['status'] = 'paid';
check(reconcile() === 'updated' && count($calls) === 2, 'CRM confirmation mirrors into Woo without another payment write');
resetFixture(); $failWrite = true;
try { reconcile(true); check(false, 'Write failure must throw'); } catch (RuntimeException $e) { check($order->date === null, 'Failed write cannot mark Woo paid'); }
check(Maruderm_KeyCRM_Order_Status_Sync::$locks === [], 'Failure releases lock');
$failWrite = false; $calls = []; $reads = 0;
check(reconcile(true) === 'updated', 'Fresh-read retry succeeds');
resetFixture(); $failReadback = true;
try { reconcile(true); check(false, 'Readback failure must throw'); } catch (RuntimeException $e) { check($order->date === null, 'Unverified result cannot mark Woo paid'); }
$failReadback = false; $calls = []; $reads = 0;
check(reconcile() === 'updated' && count($calls) === 2, 'Lost readback recovers without duplicate PUT');
resetFixture(); $beforeFresh = function () { $GLOBALS['remote']['payments'][0]['status'] = 'canceled'; };
check(reconcile(true) === 'review' && count($calls) === 2, 'Concurrent canceled payment cannot be overwritten');
resetFixture(); $beforeFresh = function () { $GLOBALS['order']->status = 'refunded'; };
check(reconcile(true) === 'review' && $order->date === null, 'Concurrent Woo refund preserved');
resetFixture(); Maruderm_KeyCRM_Order_Status_Sync::$locks[6620] = 'other';
check(reconcile(true) === 'busy' && $calls === [], 'Existing lock respected');
unset(Maruderm_KeyCRM_Order_Status_Sync::$locks[6620]);
resetFixture(); $np_key = 'fixture';
$remote['shipping']['delivery_service_id'] = 1;
$np_document = ['Number' => $remote['shipping']['tracking_code'], 'StatusCode' => '9', 'AfterpaymentOnGoodsCost' => 630];
check(reconcile(false, true) === 'confirmed' && $order->saves === 0, 'Verified payment-control preview never writes');
check(reconcile() === 'updated' && $remote['payments'][0]['status'] === 'paid', 'Delivered payment control reconciles website payment');
check($order->status === 'keycrm-12', 'Control payment preserves completed fulfillment');
resetFixture(); $np_key = 'fixture'; $remote['shipping']['delivery_service_id'] = 1;
$beforeFresh = function () { $GLOBALS['np_document']['AfterpaymentOnGoodsCost'] = 0; };
check(reconcile() === 'review' && $order->date === null && ! array_filter($calls, fn($c) => $c[0] === 'PUT'), 'Payment-control evidence is rechecked before writing');
echo "PASS: $checks COD payment reconciliation checks\n";
