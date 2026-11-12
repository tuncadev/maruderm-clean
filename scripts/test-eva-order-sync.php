<?php
/** Offline regression suite: no WordPress boot, credentials, or external requests. */
define('ABSPATH', __DIR__ . '/fixtures-no-environment/');
define('HOUR_IN_SECONDS', 3600);
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-eva-order-sync/class-policy.php';
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-eva-order-sync/class-order-mapper.php';
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-eva-order-sync/class-synchronizer.php';

$checks = 0;
function check(bool $ok, string $name): void {
    global $checks; ++$checks;
    if (! $ok) { throw new RuntimeException($name); }
}
function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
class WC_Product {
    public function __construct(private int $id) {}
    public function get_sku($context = '') { return '8682397030758'; }
    public function get_parent_id() { return $GLOBALS['wc_parent'] ?? 0; }
    public function get_name($context = '') { return $GLOBALS['wc_name'] ?? 'Відновлювальний крем'; }
}
function get_posts($args) { return $GLOBALS['wc_ids'] ?? [100, 101]; }
function wc_get_product($id) { return new WC_Product($id); }
function pll_get_post_language($id, $field = '') { return $id === 101 ? 'ru' : 'uk'; }
function get_post_status($id) { return $GLOBALS['wc_parent_status'] ?? 'publish'; }
function update_option($name, $value, $autoload = null) { $GLOBALS['options'][$name] = $value; return true; }
function add_option($name, $value, $d = '', $a = null) { if (isset($GLOBALS['options'][$name])) { return false; } $GLOBALS['options'][$name] = $value; return true; }
function wp_generate_uuid4() { return 'lock'; }
function maybe_serialize($v) { return serialize($v); }
function wp_cache_delete($k, $g) { return true; }
function wc_get_logger() { return new class { public function __call($m, $a) { $GLOBALS['logs'][] = [$m, $a[0]]; } }; }
function current_user_can($c) { return true; }
function esc_html($s) { return htmlspecialchars((string) $s); }
function wp_json_encode($d, $f = 0) { return json_encode($d, $f); }
function is_wp_error($r) { return false; }
function wp_remote_retrieve_response_code($r) { return 200; }
function wp_remote_retrieve_body($r) { return json_encode($r); }
function wp_remote_post($url, $args) {
    $body = json_decode($args['body'], true);
    check($body['calledMethod'] === 'getStatusDocuments', 'Carrier access is read-only');
    return ['success' => true, 'data' => [$GLOBALS['np_document']]];
}
$GLOBALS['wpdb'] = new class { public $options = 'wp_options';
    public function delete($t, $where) { unset($GLOBALS['options'][$where['option_name']]); return 1; } };

function eva(string $id = '8-1', int $status = 1, array $extra = []): array {
    return array_replace_recursive([
        'id' => $id, 'status' => $status, 'created' => '2026-10-20T08:00:00Z', 'updated' => '2026-10-20T08:00:00Z',
        'customer' => ['email' => 'b@example.test', 'phone' => '+380671112233', 'first_name' => 'Олена', 'last_name' => 'Коваль', 'middle_name' => ''],
        'recipient' => ['phone' => '0671112233', 'first_name' => 'Олена', 'last_name' => 'Коваль', 'middle_name' => ''],
        'price' => 615.0, 'comment' => null, 'payment' => ['method' => 'cash_on_delivery', 'status' => 'pending'],
        'tracking_number' => null,
        'shipping' => ['method' => 'novaposhta_warehouse', 'price' => null, 'recipient' => [], 'address' => [
            'city' => 'Ужгород', 'region' => 'Закарпатська', 'city_id' => 'city-ref', 'warehouse_id' => 'wh-ref', 'warehouse_number' => 23]],
        'items' => [['id' => 'i1', 'article' => '8682397030758', 'sku' => '2597589', 'quantity' => 1, 'price' => '615.00', 'name' => 'Крем']],
    ], $extra);
}
function crm(int $id = 36, int $status = 8, string $uuid = '', string $ttn = ''): array {
    return ['id' => $id, 'source_id' => 9, 'source_uuid' => $uuid === '' ? null : $uuid, 'status_id' => $status, 'grand_total' => 615,
        'buyer' => ['phone' => '380671112233'], 'shipping' => ['tracking_code' => $ttn, 'recipient_phone' => '+380671112233'],
        'products' => [['sku' => '8682397030758', 'quantity' => 1, 'offer' => ['sku' => '8682397030758']]],
        'payments' => [['id' => 500 + $id, 'amount' => 615, 'source_currency' => 'UAH', 'payment_method_id' => 6, 'status' => 'not_paid', 'is_expense' => false]]];
}
$offers = ['8682397030758' => ['sku' => '8682397030758', 'product' => ['name' => 'Repair Cream'], 'order_name_uk' => 'Відновлювальний крем']];

// Policy.
$now = strtotime('2026-10-20T10:00:00Z');
$d = fn($c, $e) => Maruderm_Eva_Order_Policy::decide($c, $e, $now);
check($d(crm(1, 1), eva())['action'] === 'waiting', 'New waits for manager confirmation');
check($d(crm(1, 1), eva('8-1', 1, ['created' => '2026-10-19T13:00:00Z']))['action'] === 'review', '24h confirmation warning');
foreach ([2, 8, 9, 10, 12] as $s) { check($d(crm(1, $s), eva())['target'] === 11, "CRM $s confirms seller on EVA"); }
check($d(crm(1, 4), eva())['action'] === 'waiting', 'Awaiting payment does not confirm');
check($d(crm(1, 20), eva())['action'] === 'waiting', 'Paid alone never confirms stock on EVA');
check($d(crm(1, 2), eva('8-1', 11))['action'] === 'waiting', 'Confirmed without TTN waits');
$r = $d(crm(1, 8, '', '20451234567890'), eva('8-1', 11));
check($r['target'] === 12 && $r['tracking_number'] === '20451234567890', 'TTN pushes buyer confirmation with tracking');
check($d(crm(1, 20, '', '20451234567890'), eva('8-1', 11))['action'] === 'waiting', 'Paid stage without TTN status waits');
check($d(crm(1, 8, '', '204'), eva('8-1', 12, ['tracking_number' => '204']))['action'] === 'matched', 'Same TTN matched');
check($d(crm(1, 8, '', '204'), eva('8-1', 12, ['tracking_number' => '205']))['action'] === 'review', 'TTN mismatch review');
check($d(crm(1, 2), eva('8-1', 12, ['tracking_number' => '205']))['action'] === 'review', 'TTN only on EVA review');
check($d(crm(1, 10, '', '204'), eva('8-1', 5, ['tracking_number' => '204']))['action'] === 'matched', 'Shipped tracked by carrier');
foreach ([9, 10] as $s) {
    foreach ([1, 2, 4, 20] as $c) { check($d(crm(1, $c), eva('8-1', $s))['target'] === 19, "EVA $s cancels CRM $c"); }
    foreach ([8, 9] as $c) {
        foreach (['invoice', ''] as $ship) {
            $o = crm(1, $c, '', '204'); $o['shipping']['shipping_status'] = $ship;
            check($d($o, eva('8-1', $s))['target'] === 19, "EVA $s cancels CRM $c with unsent TTN");
        }
        $o = crm(1, $c, '', '204'); $o['shipping']['shipping_status'] = 'transit';
        check($d($o, eva('8-1', $s))['action'] === 'review', "EVA $s after handover reviewed");
    }
    foreach ([10, 12] as $c) { check($d(crm(1, $c, '', '204'), eva('8-1', $s))['action'] === 'review', "EVA $s after dispatch reviewed"); }
    check($d(crm(1, 19), eva('8-1', $s))['action'] === 'matched', 'Both canceled');
}
foreach ([1, 11, 12] as $s) { check($d(crm(1, 19), eva('8-1', $s))['action'] === 'review', 'CRM cancel never invents EVA reason'); }
check($d(crm(1, 8), eva('8-1', 99))['action'] === 'review', 'Unknown EVA status fails closed');
check($d(crm(1, 12, '', '204'), eva('8-1', 7, ['tracking_number' => '204']))['action'] === 'matched', 'EVA delivered 7 permits payment reconciliation');
check($d(crm(1, 12, '', '204'), eva('8-1', 7, ['tracking_number' => '205']))['action'] === 'review', 'EVA delivered preserves TTN mismatch protection');
$wrong = crm(1, 2); $wrong['source_id'] = 2;
check(isset($d($wrong, eva())['identity_error']), 'Other sources isolated');

// Mapper.
$p = Maruderm_Eva_Order_Mapper::payload(eva(), $offers);
check($p['source_id'] === 9 && $p['source_uuid'] === '8-1', 'Source identity');
check($p['products'] === [['sku' => '8682397030758', 'name' => 'Відновлювальний крем', 'price' => 615.0, 'quantity' => 1]], 'Verified Ukrainian order name and EVA price, not English catalog or EVA title');
check($p['shipping']['warehouse_ref'] === 'wh-ref' && $p['shipping']['delivery_service_id'] === 1 && $p['shipping']['shipping_receive_point'] === 'Відділення №23', 'Nova Poshta branch');
check($p['payments'][0]['payment_method_id'] === 6 && $p['payments'][0]['status'] === 'not_paid', 'COD unpaid');
check($p['ordered_at'] === '2026-10-20 08:00:00' && $p['buyer']['full_name'] === 'Коваль Олена', 'UTC date and name');
check(str_starts_with(Maruderm_Eva_Order_Mapper::payload(eva('8-1', 1, ['shipping' => ['method' => 'novaposhta_packstation']]), $offers)['shipping']['shipping_receive_point'], 'Поштомат'), 'Parcel locker');
$throws = function (array $order, array $o) { try { Maruderm_Eva_Order_Mapper::payload($order, $o); return false; } catch (RuntimeException $e) { return true; } };
foreach (['', 'Repair Cream'] as $invalidName) {
    $invalidOffers = $offers;
    $invalidOffers['8682397030758']['order_name_uk'] = $invalidName;
    check($throws(eva(), $invalidOffers), 'Missing or English-only Ukrainian name blocks import');
}
$resolver = new ReflectionMethod(Maruderm_Eva_Order_Synchronizer::class, 'ukrainianName');
$syncForNames = new Maruderm_Eva_Order_Synchronizer();
check($resolver->invoke($syncForNames, '8682397030758') === 'Відновлювальний крем', 'Russian SKU twin excluded');
foreach ([[], [100, 102]] as $ids) {
    $GLOBALS['wc_ids'] = $ids;
    try { $resolver->invoke($syncForNames, '8682397030758'); check(false, 'Missing or duplicate Ukrainian SKU must block'); }
    catch (RuntimeException $e) { check(true, 'Missing or duplicate Ukrainian SKU blocked'); }
}
$GLOBALS['wc_ids'] = [100];
$GLOBALS['wc_parent'] = 200;
check($resolver->invoke($syncForNames, '8682397030758') === 'Відновлювальний крем', 'Variation uses parent language');
$GLOBALS['wc_parent_status'] = 'draft';
try { $resolver->invoke($syncForNames, '8682397030758'); check(false, 'Draft parent must block'); }
catch (RuntimeException $e) { check(true, 'Draft parent blocked'); }
unset($GLOBALS['wc_ids'], $GLOBALS['wc_parent'], $GLOBALS['wc_parent_status']);
check($throws(eva(), []), 'Unknown SKU never becomes a one-off product');
foreach (['ukrposhta_postoffice', 'novaposhta_doors', 'meestexpress_warehouse'] as $m) {
    check($throws(eva('8-1', 1, ['shipping' => ['method' => $m]]), $offers), "$m requires manual handling");
}
check($throws(eva('8-1', 1, ['price' => 700]), $offers), 'Total mismatch');
check($throws(eva('8-1', 1, ['payment' => ['method' => 'crypto']]), $offers), 'Unknown payment');
check($throws(eva('8-1', 1, ['payment' => ['method' => 'LIQPAY', 'status' => 'authorized']]), $offers), 'LiqPay is not used: manual handling');

// COD receipt through NovaPay.
$cod = fn(string $history, string $ttn = '204', array $over = []) => array_replace_recursive(crm(1, 12, '8-1', '204'), ['shipping' => ['last_history' => ['shipping_status' => $history, 'tracking_code' => $ttn]]], $over);
check(Maruderm_Eva_Order_Policy::codReceipt($cod('cash_recived'))['id'] === 501, 'Cash received confirms payment');
check(Maruderm_Eva_Order_Policy::codReceipt($cod('cash_received'))['id'] === 501, 'Actual KeyCRM cash_received spelling confirms payment');
foreach (['delivered', 'cash_on_delivery', 'transit', ''] as $h) { check(Maruderm_Eva_Order_Policy::codReceipt($cod($h)) === null, "Delivery state $h is not a receipt"); }
check(Maruderm_Eva_Order_Policy::codReceipt($cod('cash_recived', '999')) === null, 'Receipt for another TTN ignored');
check(Maruderm_Eva_Order_Policy::codReceipt($cod('cash_recived', '204', ['grand_total' => 700])) === null, 'Amount mismatch reviewed');
check(Maruderm_Eva_Order_Policy::codReceipt($cod('cash_recived', '204', ['status_id' => 19])) === null, 'Canceled never marked paid');
check(Maruderm_Eva_Order_Policy::codReceipt($cod('cash_recived', '204', ['payments' => [['status' => 'paid']]])) === null, 'Already paid is idempotent');
$split = $cod('cash_recived'); $split['payments'][] = $split['payments'][0];
check(Maruderm_Eva_Order_Policy::codReceipt($split) === null, 'Split payments need manual review');
$withCancelled = $cod('cash_recived'); $withCancelled['payments'][] = ['id' => 9, 'payment_method_id' => 2, 'amount' => 615, 'status' => 'canceled'];
check(Maruderm_Eva_Order_Policy::codReceipt($withCancelled)['id'] === 501, 'Cancelled payments are ignored');
check(Maruderm_Eva_Order_Policy::codReceipt($cod('cash_recived', '204', ['payments' => [['payment_method_id' => 1]]])) === null, 'Non-COD method untouched');
check($throws(eva('8-1', 1, ['items' => [['article' => '8682397030758', 'quantity' => 0, 'price' => '615']]]), $offers), 'Zero quantity');
check(Maruderm_Eva_Order_Mapper::candidates(eva('8-1', 12, ['tracking_number' => '204']), [crm(36, 8, '', '204'), crm(37, 8, '', '999')]) === [36], 'Adopt by TTN');
check(Maruderm_Eva_Order_Mapper::candidates(eva(), [crm(36, 1)]) === [36], 'Adopt by phone, SKUs and total');
check(Maruderm_Eva_Order_Mapper::candidates(eva(), [crm(36, 1, '8-9')]) === [], 'Linked orders never adopted');
$other = crm(36, 1); $other['grand_total'] = 500;
check(Maruderm_Eva_Order_Mapper::candidates(eva(), [$other]) === [], 'Different total not adopted');
check(count(Maruderm_Eva_Order_Mapper::candidates(eva(), [crm(36, 1), crm(37, 1)])) === 2, 'Ambiguity surfaced');

// Synchronizer against in-memory EVA and KeyCRM.
final class Fixture {
    public array $eva = [];
    public array $crm = [];
    public array $writes = [];
    public int $nextId = 100;
    public ?Closure $beforeWrite = null;
    public bool $throttle = false;
    public function eva(string $method, string $path, ?array $body = null): array {
        if ($this->throttle) { throw new RuntimeException('API HTTP 429', 429); }
        if ($method === 'GET' && str_starts_with($path, '/orders?')) {
            $list = array_values(array_map(fn($o) => array_diff_key($o, ['items' => 1, 'shipping' => 1]), $this->eva));
            return ['success' => true, 'data' => $list, 'pagination' => ['count' => count($list), 'page' => 1, 'page_size' => 100]];
        }
        preg_match('#^/orders/([^/]+)(/status)?$#', $path, $m);
        $id = rawurldecode($m[1]);
        if ($method === 'GET') { return ['success' => true, 'data' => $this->eva[$id]]; }
        if ($this->beforeWrite) { ($this->beforeWrite)($this); }
        $allowed = [1 => [9, 10, 11], 11 => [12, 9, 10], 12 => [9, 10]];
        check(in_array($body['status'], $allowed[$this->eva[$id]['status']] ?? [], true), 'Only permitted EVA transitions');
        check($body['status'] !== 12 || ! empty($body['tracking_number']), 'Status 12 carries TTN');
        $this->writes[] = ['eva', $id, $body];
        $this->eva[$id]['status'] = $body['status'];
        if (isset($body['tracking_number'])) { $this->eva[$id]['tracking_number'] = $body['tracking_number']; }
        return ['success' => true, 'data' => $this->eva[$id]];
    }
    public function crm(string $method, string $path, ?array $body = null): array {
        if ($method === 'GET' && str_starts_with($path, '/offers?')) {
            return ['data' => str_contains($path, '8682397030758') ? [['sku' => '8682397030758', 'product' => ['name' => 'Repair Cream']]] : []];
        }
        if ($method === 'GET' && str_starts_with($path, '/order?')) {
            $rows = array_values($this->crm);
            if (preg_match('/filter\[source_uuid\]=([^&]+)/', $path, $m)) {
                $rows = array_values(array_filter($rows, fn($o) => (string) $o['source_uuid'] === rawurldecode($m[1])));
            }
            return ['data' => $rows, 'last_page' => 1];
        }
        if ($method === 'GET') { preg_match('#^/order/(\d+)#', $path, $m); return $this->crm[(int) $m[1]]; }
        if ($this->beforeWrite) { ($this->beforeWrite)($this); }
        $this->writes[] = ['crm', $method, $path, $body];
        if ($method === 'POST') {
            $id = $this->nextId++;
            $this->crm[$id] = crm($id, 1, $body['source_uuid']);
            $this->crm[$id]['products'] = $body['products'];
            return ['id' => $id];
        }
        if (preg_match('#^/order/(\d+)/payment/(\d+)$#', $path, $m)) {
            foreach ($this->crm[(int) $m[1]]['payments'] as &$payment) { if ($payment['id'] === (int) $m[2]) { $payment['status'] = $body['status']; } }
            return [];
        }
        preg_match('#^/order/(\d+)$#', $path, $m);
        $this->crm[(int) $m[1]]['status_id'] = $body['status_id'];
        return $this->crm[(int) $m[1]];
    }
}
function fresh(): array {
    $GLOBALS['options'] = [Maruderm_Eva_Order_Synchronizer::SINCE => '2026-10-19T00:00:00Z', Maruderm_Eva_Order_Synchronizer::PUSH => true];
    return [new Fixture(), new Maruderm_Eva_Order_Synchronizer()];
}
$writes = fn(Fixture $f) => count($f->writes);

// Preview never writes and shows adoption of today's hand-entered order.
[$f, $s] = fresh();
$f->eva['8-083089592'] = eva('8-083089592', 12, ['tracking_number' => '204']);
$f->crm[36] = crm(36, 8, '', '204');
$f->eva['8-2'] = eva('8-2', 1, ['customer' => ['phone' => '0500000000'], 'recipient' => ['phone' => '0500000000']]);
$report = $s->sync($f, true);
$actions = array_column($report['orders'], 'action', 'eva');
check($actions['8-2'] === 'would_create' && $writes($f) === 0, 'Preview reports creation without writing');
check(in_array('would_adopt', array_column(array_filter($report['orders'], fn($r) => $r['eva'] === '8-083089592'), 'action'), true), 'Preview adopts manual order');
check(! isset($GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::LINKS]), 'Preview persists nothing');

// Run: adopt manual order, create new one, then idempotent.
$s->sync($f, false);
$links = get_option(Maruderm_Eva_Order_Synchronizer::LINKS);
check($links['8-083089592']['crm'] === 36, 'Manual order adopted locally');
check(! array_filter($f->writes, fn($w) => $w[0] === 'crm' && $w[2] === '/order/36'), 'Adopted order itself untouched');
$created = $links['8-2']['crm'];
check($f->crm[$created]['source_uuid'] === '8-2' && count(array_filter($f->writes, fn($w) => $w[1] === 'POST')) === 1, 'New EVA order created once');
$before = $writes($f);
$s->sync($f, false);
check($writes($f) === $before, 'Repeat run is idempotent');
unset($GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::LINKS]['8-2']);
$GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::STATE]['eva_cursor'] = 0;
$s->sync($f, false);
check(count(array_filter($f->writes, fn($w) => $w[1] === 'POST')) === 1 && get_option(Maruderm_Eva_Order_Synchronizer::LINKS)['8-2']['crm'] === $created, 'Lost link recovered by source_uuid, no duplicate');

// Push is opt-in: by default the manager pastes the TTN into EVA and nothing is written there.
$GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::PUSH] = false;
$f->crm[$created]['status_id'] = 8;
$f->crm[$created]['shipping']['tracking_code'] = '20450000000001';
$report = $s->sync($f, false);
check(! array_filter($f->writes, fn($w) => $w[0] === 'eva') && in_array('manual', array_column($report['orders'], 'action'), true), 'EVA untouched while push is disabled');
$f->eva['8-2']['status'] = 12;
$f->eva['8-2']['tracking_number'] = '20450000000001';
check(array_column($s->sync($f, false)['orders'], 'action', 'eva')['8-2'] === 'matched', 'Hand-pasted TTN matches');
$f->eva['8-2']['tracking_number'] = '20450000000009';
check(array_column($s->sync($f, false)['orders'], 'action', 'eva')['8-2'] === 'review', 'Mistyped pasted TTN is reviewed');
$f->eva['8-2']['status'] = 1;
$f->eva['8-2']['tracking_number'] = null;

// Manager confirmation, then TTN: both EVA steps in one run when push is enabled.
$GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::PUSH] = true;
$s->sync($f, false);
check($f->eva['8-2']['status'] === 12 && $f->eva['8-2']['tracking_number'] === '20450000000001', 'EVA reaches 12 with TTN');
check(array_column(array_filter($f->writes, fn($w) => $w[0] === 'eva'), 2) === [['status' => 11], ['status' => 12, 'tracking_number' => '20450000000001']], 'Sequential permitted transitions');

// Completion waits for NovaPay's receipt, marks the COD payment paid, then closes the link.
$f->crm[$created]['status_id'] = 12;
$f->eva['8-2']['status'] = 7;
$f->crm[$created]['shipping']['last_history'] = ['shipping_status' => 'delivered', 'tracking_code' => '20450000000001'];
$s->sync($f, false);
check(empty(get_option(Maruderm_Eva_Order_Synchronizer::LINKS)['8-2']['closed']) && $f->crm[$created]['payments'][0]['status'] === 'not_paid', 'Delivered but unpaid stays open');
$f->crm[$created]['shipping']['last_history'] = ['shipping_status' => 'cash_received', 'tracking_code' => '20450000000001'];
$preview = $s->sync($f, true);
check(in_array('would_mark_paid', array_column($preview['orders'], 'payment'), true) && $f->crm[$created]['payments'][0]['status'] === 'not_paid', 'Preview reports receipt without writing');
$s->sync($f, false);
check($f->crm[$created]['payments'][0]['status'] === 'paid' && $f->crm[$created]['status_id'] === 12, 'COD marked paid, stage preserved');
check(get_option(Maruderm_Eva_Order_Synchronizer::LINKS)['8-2']['closed'] === true, 'Completed and paid orders leave the queue');
check(count(array_filter($f->writes, fn($w) => $w[0] === 'crm' && str_contains($w[2], '/payment/'))) === 1, 'Exactly one payment update');
[$f, $s] = fresh();
$f->eva['8-3'] = eva('8-3', 1, ['customer' => ['phone' => '0501111111'], 'recipient' => ['phone' => '0501111111']]);
$s->sync($f, false);
$id = get_option(Maruderm_Eva_Order_Synchronizer::LINKS)['8-3']['crm'];
$f->eva['8-3']['status'] = 9;
$s->sync($f, false);
check($f->crm[$id]['status_id'] === 19, 'EVA buyer cancellation cancels KeyCRM');
$f->eva['8-4'] = eva('8-4', 10, ['customer' => ['phone' => '0502222222'], 'recipient' => ['phone' => '0502222222']]);
$s->sync($f, false);
check(! isset(get_option(Maruderm_Eva_Order_Synchronizer::LINKS)['8-4']), 'Orders canceled before import are not created');
$f->eva['8-5'] = eva('8-5', 1, ['created' => '2026-10-18T00:00:00Z', 'customer' => ['phone' => '0503333333'], 'recipient' => ['phone' => '0503333333']]);
$s->sync($f, false);
check(! isset(get_option(Maruderm_Eva_Order_Synchronizer::LINKS)['8-5']), 'Orders before the start date are ignored');

// Unmapped SKU is retried and reported, never created.
$f->eva['8-6'] = eva('8-6', 1, ['customer' => ['phone' => '0504444444'], 'recipient' => ['phone' => '0504444444'],
    'items' => [['id' => 'x', 'article' => '000', 'sku' => '1', 'quantity' => 1, 'price' => '615.00', 'name' => 'X']]]);
$report = $s->sync($f, false);
check(array_column($report['orders'], 'action', 'eva')['8-6'] === 'error' && isset(get_option(Maruderm_Eva_Order_Synchronizer::STATE)['retry']['8-6']), 'Unknown SKU queued for review');

// A concurrent change between decision and write aborts the write.
[$f, $s] = fresh();
$f->eva['8-7'] = eva('8-7', 1, ['customer' => ['phone' => '0505555555'], 'recipient' => ['phone' => '0505555555']]);
$s->sync($f, false);
$id = get_option(Maruderm_Eva_Order_Synchronizer::LINKS)['8-7']['crm'];
$f->crm[$id]['status_id'] = 2;
$calls = 0;
$f->beforeWrite = null;
$orig = $f->crm[$id];
$fixture = $f;
$wrapped = new class($fixture) {
    private int $reads = 0;
    public function __construct(private Fixture $f) {}
    public function eva($m, $p, $b = null) { return $this->f->eva($m, $p, $b); }
    public function crm($m, $p, $b = null) {
        // The second read of the order (fresh read before write) sees a manager cancellation.
        if ($m === 'GET' && str_starts_with($p, '/order/') && ++$this->reads === 2) { $this->f->crm[(int) substr($p, 7)]['status_id'] = 19; }
        return $this->f->crm($m, $p, $b);
    }
};
$before = $writes($f);
$report = $s->sync($wrapped, false);
check($writes($f) === $before && in_array('error', array_column($report['orders'], 'action'), true), 'Stale decision is not written');

// 429 stops the batch.
[$f, $s] = fresh();
$f->throttle = true;
try { $s->sync($f, false); check(false, '429 should propagate from listing'); } catch (RuntimeException $e) { check($e->getCode() === 429, '429 stops the run'); }

// Missing start date blocks every run.
$GLOBALS['options'] = [];
try { $s->sync(new Fixture(), true); check(false, 'Start date required'); } catch (RuntimeException $e) { check(true, 'Start date required'); }

// EVA delivered 7 and verified payment control: update the existing payment once.
[$f, $s] = fresh();
$f->eva['8-control'] = eva('8-control', 7, ['tracking_number' => '20451568750712']);
$f->crm[40] = crm(40, 12, '8-control', '20451568750712');
$f->crm[40]['shipping'] += ['delivery_service_id' => 1, 'last_history' => ['shipping_status' => 'delivered', 'tracking_code' => '20451568750712']];
$GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::LINKS] = ['8-control' => ['crm' => 40, 'closed' => false]];
$GLOBALS['options']['wcus_nova_post_api_key'] = 'fixture';
$GLOBALS['np_document'] = ['Number' => '20451568750712', 'StatusCode' => '9', 'AfterpaymentOnGoodsCost' => 615];
$report = $s->sync($f, true);
check(in_array('would_mark_paid', array_column($report['orders'], 'payment'), true) && $f->writes === [], 'Payment control preview makes no writes');
$s->sync($f, false);
check($f->crm[40]['payments'][0]['status'] === 'paid' && $f->crm[40]['status_id'] === 12, 'EVA 7 control payment paid with completed stage preserved');
check(count($f->writes) === 1 && $f->writes[0][2] === '/order/40/payment/540', 'Only existing payment updated, no order, TTN or fiscal operation');
$s->sync($f, false);
check(count($f->writes) === 1, 'Payment-control retry is idempotent');
$wrongNameClient = new class {
    public function crm($method, $path, $body = null) {
        $order = ['id' => 100, 'source_id' => 9, 'source_uuid' => '8-1', 'grand_total' => 615.0,
            'products' => [['sku' => '8682397030758', 'name' => 'Repair Cream']]];
        return str_starts_with($path, '/order?') ? ['data' => [$order]] : $order;
    }
};
$create = new ReflectionMethod(Maruderm_Eva_Order_Synchronizer::class, 'create');
try {
    $create->invoke(new Maruderm_Eva_Order_Synchronizer(), $wrongNameClient, Maruderm_Eva_Order_Mapper::payload(eva(), $offers));
    check(false, 'English name in CRM read-back must be reported');
} catch (RuntimeException $e) { check(str_contains($e->getMessage(), 'розбіжностями'), 'Read-back detects name mismatch despite correct SKU and total'); }
echo "EVA order sync: {$checks} checks passed\n";
