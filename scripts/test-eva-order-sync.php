<?php
/** Offline regression suite: no WordPress boot, credentials, or external requests. */
define('ABSPATH', __DIR__ . '/fixtures-no-environment/');
define('HOUR_IN_SECONDS', 3600);
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-eva-order-sync/class-policy.php';
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-eva-order-sync/class-order-mapper.php';
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-eva-order-sync/class-synchronizer.php';
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-eva-order-sync/class-client.php';
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-eva-order-sync/class-hold-observer.php';

$checks = 0;
function check(bool $ok, string $name): void {
    global $checks; ++$checks;
    if (! $ok) { throw new RuntimeException($name); }
}
function get_option($name, $default = false) { return $GLOBALS['fixture_stale_option_cache'][$name] ?? $GLOBALS['options'][$name] ?? $default; }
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
function update_option($name, $value, $autoload = null) { if (in_array($name,[Maruderm_Eva_Order_Synchronizer::STATE,Maruderm_Eva_Order_Synchronizer::LINKS],true)) {throw new LogicException('Unfenced state write forbidden');} if ((! empty($GLOBALS['fixture_fail_state_write']) && $name === Maruderm_Eva_Order_Synchronizer::STATE) || (! empty($GLOBALS['fixture_fail_links_write']) && $name === Maruderm_Eva_Order_Synchronizer::LINKS) || (! empty($GLOBALS['fixture_fail_review_write']) && $name === Maruderm_Eva_Order_Synchronizer::STATE && ! empty($value['creation_reviews']))) { return false; } $GLOBALS['options'][$name] = $value; if (isset($GLOBALS['fixture_after_option_write'])) { ($GLOBALS['fixture_after_option_write'])($name,$value); } return true; }
function add_option($name, $value, $d = '', $a = null) { if (isset($GLOBALS['options'][$name])) { return false; } $GLOBALS['options'][$name] = $value; return true; }
function wp_generate_uuid4() { static $serial = 0; return 'lock-' . ++$serial; }
function maybe_serialize($v) { return serialize($v); }
function wp_cache_delete($k, $g) { $GLOBALS['fixture_cache_deletions'][]=[$k,$g]; return true; }
function wc_get_logger() { return new class { public function __call($m, $a) { $GLOBALS['logs'][] = [$m, $a[0]]; } }; }
function current_user_can($c) { return $GLOBALS['can_manage_woocommerce'] ?? true; }
function get_current_screen() { return isset($GLOBALS['test_screen_id']) ? (object) ['id' => $GLOBALS['test_screen_id']] : null; }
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
$GLOBALS['wpdb'] = new class { public $options = 'wp_options'; public $last_error='';
    public function prepare($sql,...$args) { return [$sql,$args]; }
    public function query($params) {
        [$sql,$args]=$params;
        [$name,$value]=$args;
        if (str_starts_with($sql,'DELETE FROM')) {
            if(!str_contains($sql,'BINARY option_value = BINARY %s')) {throw new LogicException('Lease release must be byte-exact');}
            if(!empty($GLOBALS['fixture_fail_delete'])) return false;
            if(str_contains($sql,'UNIX_TIMESTAMP() >= %d')){
                if(($GLOBALS['fixture_db_time']??time())<$args[2]) return 0;
            }
            return $this->delete('', ['option_name'=>$name,'option_value'=>$value]);
        }
        if (str_contains($sql,'INSERT IGNORE') && !str_contains($sql,'ON DUPLICATE KEY UPDATE')) {
            if (isset($GLOBALS['fixture_before_lock_insert'])) { ($GLOBALS['fixture_before_lock_insert'])(); }
            if (isset($GLOBALS['options'][$name])) { return 0; }
            $GLOBALS['options'][$name] = unserialize($value);
            return 1;
        }
        if (!str_contains($sql,'FOR UPDATE') || !str_contains($sql,'BINARY eva_lease.option_value = BINARY %s')
            || !str_contains($sql,'UNIX_TIMESTAMP() < %d') || !str_contains($sql,'ON DUPLICATE KEY UPDATE')) {
            throw new LogicException('State upsert must be lease-fenced');
        }
        [$name,$value,$lockName,$lockValue,$expires]=$args;
        if (isset($GLOBALS['fixture_before_fenced_write'])) { ($GLOBALS['fixture_before_fenced_write'])($name,$value); }
        $actual=$GLOBALS['options'][$lockName]??null;
        if ($actual===null || serialize($actual)!==$lockValue || ($GLOBALS['fixture_db_time']??time()) >= $expires) {return 0;}
        $state=unserialize($value);
        if ((! empty($GLOBALS['fixture_fail_state_write']) && $name === Maruderm_Eva_Order_Synchronizer::STATE)
            || (! empty($GLOBALS['fixture_fail_links_write']) && $name === Maruderm_Eva_Order_Synchronizer::LINKS)
            || (! empty($GLOBALS['fixture_fail_review_write']) && $name === Maruderm_Eva_Order_Synchronizer::STATE && ! empty($state['creation_reviews']))) {return false;}
        $GLOBALS['options'][$name]=$state;
        if (isset($GLOBALS['fixture_after_option_write'])) { ($GLOBALS['fixture_after_option_write'])($name,$state); }
        return 1;
    }
    public function suppress_errors($s) {return false;}
    public function get_var($params) {
        if (is_string($params)) {
            if ($params==='SELECT UNIX_TIMESTAMP()') return array_key_exists('fixture_db_time',$GLOBALS)?$GLOBALS['fixture_db_time']:time();
            if ($params==='SELECT @@session.autocommit') return $GLOBALS['fixture_autocommit']??'1';
            if ($params==='SELECT @@session.in_transaction') return array_key_exists('fixture_in_transaction',$GLOBALS)?$GLOBALS['fixture_in_transaction']:'0';
            throw new LogicException('Unexpected query');
        }
        [$sql,$args]=$params;
        [$name]=$args;
        if (str_contains($sql,'information_schema.TABLES')) {return $GLOBALS['fixture_engine']??'InnoDB';}
        if (str_contains($sql,'information_schema.STATISTICS')) {return $GLOBALS['fixture_unique']??'1';}
        if (!empty($GLOBALS['fixture_lock_db_missing']) && $name==='maruderm_eva_order_sync_lock') { return null; }
        if (str_contains($sql,'UNIX_TIMESTAMP() < %d') && ($GLOBALS['fixture_db_time']??time()) >= $args[1]) {return null;}
        $value = $GLOBALS['options'][$name] ?? null;
        return $value === null ? null : serialize($value);
    }
    public function delete($t, $where) {
        $name = $where['option_name'];
        if (!isset($GLOBALS['options'][$name]) || serialize($GLOBALS['options'][$name]) !== $where['option_value']) { return 0; }
        unset($GLOBALS['options'][$name]); return 1;
    } };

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
    public ?array $evaListOnly = null;
    public array $evaDetailReads = [];
    public array $crm = [];
    public array $writes = [];
    public int $nextId = 100;
    public ?Closure $beforeWrite = null;
    public bool $throttle = false;
    public ?int $rejectOrderLookup = null;
    public function eva(string $method, string $path, ?array $body = null, ?callable $beforeDispatch = null): array {
        if ($this->throttle) { throw new RuntimeException('API HTTP 429', 429); }
        if ($method === 'GET' && str_starts_with($path, '/orders?')) {
            $orders = $this->evaListOnly === null ? $this->eva : array_intersect_key($this->eva, array_flip($this->evaListOnly));
            $list = array_values(array_map(fn($o) => array_diff_key($o, ['items' => 1, 'shipping' => 1]), $orders));
            return ['success' => true, 'data' => $list, 'pagination' => ['count' => count($list), 'page' => 1, 'page_size' => 100]];
        }
        preg_match('#^/orders/([^/]+)(/status)?$#', $path, $m);
        $id = rawurldecode($m[1]);
        if ($method === 'GET') { $this->evaDetailReads[] = $id; return ['success' => true, 'data' => $this->eva[$id]]; }
        if ($this->beforeWrite) { ($this->beforeWrite)($this); }
        if ($beforeDispatch !== null) { $beforeDispatch(); }
        $allowed = [1 => [9, 10, 11], 11 => [12, 9, 10], 12 => [9, 10]];
        check(in_array($body['status'], $allowed[$this->eva[$id]['status']] ?? [], true), 'Only permitted EVA transitions');
        check($body['status'] !== 12 || ! empty($body['tracking_number']), 'Status 12 carries TTN');
        $this->writes[] = ['eva', $id, $body];
        $this->eva[$id]['status'] = $body['status'];
        if (isset($body['tracking_number'])) { $this->eva[$id]['tracking_number'] = $body['tracking_number']; }
        return ['success' => true, 'data' => $this->eva[$id]];
    }
    public function crm(string $method, string $path, ?array $body = null, ?callable $beforeDispatch = null): array {
        if ($method === 'GET' && str_starts_with($path, '/offers?')) {
            return ['data' => str_contains($path, '8682397030758') ? [['sku' => '8682397030758', 'product' => ['name' => 'Repair Cream']]] : []];
        }
        if ($method === 'GET' && str_starts_with($path, '/order?')) {
            if ($this->rejectOrderLookup !== null) { throw new RuntimeException('Fixture order lookup interrupted', $this->rejectOrderLookup); }
            $rows = array_values($this->crm);
            if (preg_match('/filter\[source_uuid\]=([^&]+)/', $path, $m)) {
                $rows = array_values(array_filter($rows, fn($o) => (string) $o['source_uuid'] === rawurldecode($m[1])));
            }
            return ['data' => $rows, 'last_page' => 1];
        }
        if ($method === 'GET') { preg_match('#^/order/(\d+)#', $path, $m); return $this->crm[(int) $m[1]]; }
        if ($this->beforeWrite) { ($this->beforeWrite)($this); }
        if ($beforeDispatch !== null) { $beforeDispatch(); }
        $this->writes[] = ['crm', $method, $path, $body];
        if ($method === 'POST') {
            $id = $this->nextId++;
            $this->crm[$id] = crm($id, 1, $body['source_uuid']);
            $this->crm[$id]['products'] = $body['products'];
            $this->crm[$id]['ordered_at'] = $body['ordered_at'];
            $this->crm[$id]['grand_total'] = $body['payments'][0]['amount'];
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

// Operator health reads local aggregate evidence only, and does not make missing data look empty.
$health = [Maruderm_Eva_Order_Synchronizer::class, 'healthSummary'];
$now = strtotime('2026-11-30T11:00:00Z');
$verifiedAt = '2026-11-30T10:55:00Z';
$clean = ['preview' => false, 'orders' => []];
check($health([], $now) === ['open_holds' => null, 'oldest_hold_age_seconds' => null,
    'retry_without_hold' => null, 'last_verified_sync_at' => null], 'Never-ran health remains unavailable');
$known = ['checked_at' => $verifiedAt, 'last_run' => $clean];
check($health($known, $now) === ['open_holds' => 0, 'oldest_hold_age_seconds' => null,
    'retry_without_hold' => 0, 'last_verified_sync_at' => strtotime($verifiedAt)], 'Clean historical run verifies an empty queue');
$healthFixture = $known + ['import_holds' => ['8-hold-a' => 'not shown', '8-hold-b' => 'not shown'],
    'import_hold_since' => ['8-hold-a' => $now - 3660, '8-hold-b' => $now - 120],
    'retry' => ['8-hold-a' => true, '8-retry-only' => true]];
$summary = $health($healthFixture, $now);
check($summary['open_holds'] === 2 && $summary['oldest_hold_age_seconds'] === 3660 && $summary['retry_without_hold'] === 1,
    'Hold age is oldest first and retry counts do not double-count a hold');
unset($healthFixture['import_hold_since']['8-hold-a']);
check($health($healthFixture, $now)['oldest_hold_age_seconds'] === null, 'A legacy hold never invents its age');
$badRun = ['preview' => false, 'orders' => [['action' => 'error']]];
check($health(['checked_at' => $verifiedAt, 'last_run' => $badRun], $now)['last_verified_sync_at'] === null, 'Error run is not verified');
$budgetRun = ['preview' => false, 'budget_exhausted' => true, 'orders' => []];
check($health(['checked_at' => $verifiedAt, 'last_run' => $budgetRun], $now)['last_verified_sync_at'] === null, 'Budget cutoff is not verified');
check($health(['last_verified_sync_at' => $verifiedAt, 'last_run' => $badRun], $now)['last_verified_sync_at'] === strtotime($verifiedAt),
    'Latest error does not overwrite the previous verified timestamp');
check($health($known + ['import_holds' => null], $now)['open_holds'] === null, 'A missing or corrupt hold map does not show zero');

// Passive observer uses only each sanitized completed check, not polling frequency or real order IDs.
$source = [Maruderm_Eva_Order_Synchronizer::class, 'observerSummary'];
$evaluate = [Maruderm_Eva_Hold_Observer::class, 'evaluate'];
$sample = static fn($at, $holds = 0, $age = null, $retries = 0) =>
    ['observed_sync_at' => $at, 'open_holds' => $holds, 'oldest_hold_age_seconds' => $age, 'retry_without_hold' => $retries];
$isolatedSnapshot = $source(['checked_at' => gmdate('c', $now), 'last_verified_sync_at' => $verifiedAt, 'last_run' => $badRun,
    'retry' => ['8-private' => true], 'import_holds' => [], 'error' => 'do-not-copy@example.test'], $now);
check($isolatedSnapshot['observed_sync_at'] === $now && $isolatedSnapshot['last_verified_sync_at'] === strtotime($verifiedAt),
    'An error-containing completed check advances observation, not the last successful check');
check($isolatedSnapshot['retry_without_hold'] === 1 && ! str_contains(json_encode($isolatedSnapshot), 'private')
    && ! str_contains(json_encode($isolatedSnapshot), '@'), 'Observer receives only sanitized local aggregate evidence');
check($source(['checked_at' => gmdate('c', $now), 'last_run' => ['preview' => true, 'orders' => []]], $now)['observed_sync_at'] === null,
    'A preview is not a completed observation');
foreach ([$budgetRun, ['preview' => false, 'budget_exhausted' => null, 'orders' => []],
    ['preview' => false, 'collection_interrupted' => true, 'orders' => []],
    ['preview' => false, 'orders' => [['action' => null]]], ['preview' => false, 'orders' => ['bogus-key' => ['action' => 'matched']]]] as $invalidRun) {
    $invalidObservation = $source(['checked_at' => gmdate('c', $now), 'last_run' => $invalidRun,
        'import_holds' => [], 'retry' => []], $now);
    check($invalidObservation['observed_sync_at'] === null, 'Explicit partial and malformed reports do not count as completed observations');
}
[$f, $s] = fresh();
$f->eva['8-interrupted'] = eva('8-interrupted');
$f->rejectOrderLookup = 429;
$haltedRun = $s->sync($f, false);
check($haltedRun['collection_interrupted'] === true && $haltedRun['budget_exhausted'] === false && $f->writes === [],
    'Provider-throttled early exit flags a partial batch without writes');
check($source(['checked_at' => gmdate('c', $now), 'last_run' => $haltedRun, 'import_holds' => [], 'retry' => []], $now)['observed_sync_at'] === null,
    'A completed timestamp cannot turn an explicitly interrupted run into a valid sample');

$o = $evaluate([], null, $now);
check($o['signals'] === ['observer_unavailable'] && $o['state']['holds'] === 'unknown', 'Missing first observation signals unavailable, not clear');
check($evaluate([], $o['state'], $now + 1)['signals'] === [], 'Unavailable observation is deduplicated');
$o = $evaluate($sample($now, 1, 1799, 1), $o['state'], $now);
check($o['signals'] === ['observer_recovered'] && $o['state']['holds'] === 'pending' && $o['state']['consecutive_retry_checks'] === 1,
    'Recovery reports once while a young hold and short retry streak remain pending');
$o = $evaluate($sample($now, 0, null, 0), $o['state'], $now + 1);
check($o['signals'] === [] && $o['state']['holds'] === 'pending' && $o['state']['consecutive_retry_checks'] === 1,
    'An in-place update at the same completed timestamp neither resets a retry streak nor proves recovery');
$o = $evaluate($sample($now + 300, 1, 1800, 2), $o['state'], $now + 300);
check($o['signals'] === ['aging_holds_detected'] && $o['state']['consecutive_retry_checks'] === 2,
    'Age threshold raises a hold event without prematurely raising the retry event');
$o = $evaluate($sample($now + 600, 1, 2100, 1), $o['state'], $now + 600);
check($o['signals'] === ['retry_streak_detected'] && $o['state']['retry'] === 'sustained', 'Three distinct completed checks raise one sustained retry event');
$partial = $source(['checked_at' => gmdate('c', $now + 750), 'last_run' => $budgetRun,
    'import_holds' => [], 'retry' => []], $now + 750);
$partialResult = $evaluate($partial, $o['state'], $now + 750);
check($partialResult['signals'] === ['observer_unavailable'] && $partialResult['state']['observed_sync_at'] === $now + 600
    && $partialResult['state']['hold_signal_open'] && $partialResult['state']['retry_signal_open'],
    'Partial zero cannot clear either incident or advance the observation timestamp');
$partial['retry_without_hold'] = 3;
check($evaluate($partial, $o['state'], $now + 750)['state']['consecutive_retry_checks'] === 0,
    'Partial nonzero cannot advance a retry streak');
check($evaluate($sample($now + 600, 1, 2200, 1), $o['state'], $now + 700)['signals'] === [],
    'Repeated check does not duplicate aging or retry signals');
$o = $evaluate($sample($now + 600, 0, null, 0), $o['state'], $now + 1501);
check($o['signals'] === ['observer_stale'] && $o['state']['holds'] === 'unknown' && $o['state']['hold_signal_open']
    && $o['state']['retry_signal_open'], 'Stale zero never resolves either latched incident');
check($evaluate($sample($now + 600), $o['state'], $now + 1502)['signals'] === [], 'Continued stale is deduplicated');
$o = $evaluate($sample($now + 1510, 1, null, 1), $o['state'], $now + 1510);
check($o['signals'] === ['observer_recovered'] && $o['state']['holds'] === 'unknown' && $o['state']['retry'] === 'sustained',
    'Fresh legacy age is unknown and does not falsely resolve an active hold or repeat an active retry notification');
$o = $evaluate($sample($now + 1810), $o['state'], $now + 1810);
check($o['signals'] === ['aging_holds_cleared', 'retry_streak_cleared'] && $o['state']['holds'] === 'clear', 'A new verified zero clears both episodes once');
check($evaluate($sample($now + 1810), $o['state'], $now + 1812)['signals'] === [], 'Fresh zeros do not repeat recovery');
$o = $evaluate($sample($now + 2110, 1, 2000), $o['state'], $now + 2110);
check($o['signals'] === ['aging_holds_detected'], 'A new aging episode after a true zero can raise again');
$o = $evaluate($sample($now + 1800), $o['state'], $now + 2111);
check($o['signals'] === ['observer_unavailable'] && $o['state']['hold_signal_open'], 'Out-of-order evidence cannot clear an incident');
$o = $evaluate($sample($now + 2500, 0, null, -1), $o['state'], $now + 2400);
check($o['signals'] === [] && $o['state']['observer'] === 'unavailable', 'Future timestamps and invalid counts remain unavailable');

$o = $evaluate($sample($now, 0, null, 1), null, $now);
$o = $evaluate($sample($now + 300, 0, null, 1), $o['state'], $now + 300);
$o = $evaluate($sample($now + 1300, 0, null, 1), $o['state'], $now + 1300);
check($o['signals'] === [] && $o['state']['consecutive_retry_checks'] === 1, 'An observation gap cannot inflate a consecutive retry streak');

[$f, $s] = fresh();
$GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::ENABLED] = true;
$GLOBALS['test_screen_id'] = 'woocommerce_page_wc-orders';
$render = function ($s) { ob_start(); $s->notice(); return ob_get_clean(); };
$GLOBALS['can_manage_woocommerce'] = false;
check($render($s) === '', 'EVA health notice stays restricted to WooCommerce managers');
unset($GLOBALS['can_manage_woocommerce']);
$html = $render($s);
check(str_contains($html, 'Призупинені імпорти: невідомо') && ! str_contains($html, 'Призупинені імпорти: 0'),
    'Orders list displays missing data as unknown');
$GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::STATE] = ['last_verified_sync_at' => $verifiedAt,
    'import_holds' => ['8-never-print' => 'buyer@example.test'], 'retry' => ['8-never-print' => true]];
$before = $GLOBALS['options'];
$html = $render($s);
check(str_contains($html, 'Призупинені імпорти: 1') && str_contains($html, 'Повторні спроби без призупинення: 0')
    && ! str_contains($html, 'buyer@example.test') && ! str_contains($html, '8-never-print'),
    'Summary renders counts only, not IDs, reason text, or buyer data');
check($GLOBALS['options'] === $before && $f->writes === [], 'Rendering does not write state or contact providers');
$GLOBALS['test_screen_id'] = 'plugins';
check($render($s) === '', 'A summary without a legacy warning stays on the orders-list screen');
unset($GLOBALS['test_screen_id']);

// Late imports must not execute the KeyCRM New-order automations, even on cursor overlap or a regression.
foreach ([5, 7, 12] as $status) {
    foreach ([null, '20450000000008'] as $ttn) {
        [$f, $s] = fresh();
        $f->eva['8-held'] = eva('8-held', $status, ['tracking_number' => $ttn]);
        $report = $s->sync($f, true);
        check($report['orders'][0]['action'] === 'review' && $f->writes === [], 'Late preview holds without writes');
        check(! isset(get_option(Maruderm_Eva_Order_Synchronizer::STATE, [])['import_holds']), 'Late preview does not persist the hold');
        $report = $s->sync($f, false);
        check($report['orders'][0]['action'] === 'review' && $f->writes === [] && $f->crm === [], 'Late order never creates a KeyCRM order');
        check(isset(get_option(Maruderm_Eva_Order_Synchronizer::STATE)['import_holds']['8-held']), 'Late hold persists');
        $firstSeen = get_option(Maruderm_Eva_Order_Synchronizer::STATE)['import_hold_since']['8-held'] ?? null;
        check(is_int($firstSeen), 'A new hold gets an observed timestamp');
        $GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::STATE]['import_hold_since']['8-held'] = $firstSeen - 300;
        $f->eva['8-held']['status'] = 1;
        $f->eva['8-held']['tracking_number'] = null;
        $report = $s->sync($f, false);
        check($report['orders'][0]['action'] === 'review' && $f->writes === [], 'Regressed order does not clear the hold');
        check(get_option(Maruderm_Eva_Order_Synchronizer::STATE)['import_hold_since']['8-held'] === $firstSeen - 300, 'Recheck preserves first-observed age');
    }
}
foreach ([1, 11] as $status) {
    [$f, $s] = fresh();
    $f->eva['8-fresh'] = eva('8-fresh', $status);
    $s->sync($f, false);
    $s->sync($f, false);
    check(count($f->writes) === 1 && $f->writes[0][0] === 'crm' && $f->writes[0][1] === 'POST', 'Explicit fresh status creates once across replay');
}
foreach ([[1, '20450000000008'], [11, '20450000000008'], [11, ['malformed']], ['1oops', null], [99, null]] as [$status, $ttn]) {
    [$f, $s] = fresh();
    $f->eva['8-risky'] = eva('8-risky', 1, ['tracking_number' => $ttn]);
    $f->eva['8-risky']['status'] = $status;
    $report = $s->sync($f, false);
    check($report['orders'][0]['action'] === 'review' && $f->writes === [], 'Conflicting tracking or malformed/unknown status holds without writes');
}

// A second direct read closes the long offer-discovery window before the side-effecting provider call.
[$f, $s] = fresh();
$f->eva['8-race'] = eva('8-race');
$wrapped = new class($f) {
    private int $reads = 0;
    public function __construct(private Fixture $f) {}
    public function eva($method, $path, $body = null, ?callable $beforeDispatch = null) {
        if ($method === 'GET' && $path === '/orders/8-race' && ++$this->reads === 2) {
            $this->f->eva['8-race']['status'] = 5;
            $this->f->eva['8-race']['tracking_number'] = '20450000000008';
        }
        return $this->f->eva($method, $path, $body, $beforeDispatch);
    }
    public function crm($method, $path, $body = null, ?callable $beforeDispatch = null) { return $this->f->crm($method, $path, $body, $beforeDispatch); }
};
$report = $s->sync($wrapped, false);
check($report['orders'][0]['action'] === 'review' && $f->writes === [], 'Fresh-to-shipped race holds before POST');
check(isset(get_option(Maruderm_Eva_Order_Synchronizer::STATE)['import_holds']['8-race']), 'Fresh-to-shipped race persists the hold');

foreach (['metadata', 'financial', 'recipient', 'sku'] as $change) {
    [$f, $s] = fresh();
    $f->eva['8-drift'] = eva('8-drift');
    $readDrift = new class($f, $change) {
        private int $reads = 0;
        public function __construct(private Fixture $f, private string $change) {}
        public function eva($method, $path, $body = null, ?callable $beforeDispatch = null) {
            $result = $this->f->eva($method, $path, $body, $beforeDispatch);
            if ($method !== 'GET' || $path !== '/orders/8-drift' || ++$this->reads !== 2) { return $result; }
            $row = &$result['data'];
            switch ($this->change) {
                case 'metadata':
                    $row = array_reverse($row, true);
                    $row['provider_noise'] = 'irrelevant value';
                    $row['updated'] = '2026-10-20T08:00:01Z';
                    break;
                case 'financial':
                    $row['items'][0]['price'] = '620.00';
                    $row['price'] = 620.0;
                    break;
                case 'recipient':
                    $row['recipient']['phone'] = '0500000008';
                    break;
                case 'sku':
                    $row['items'][0]['article'] = '8682397030000';
                    break;
            }
            return $result;
        }
        public function crm($method, $path, $body = null, ?callable $beforeDispatch = null) { return $this->f->crm($method, $path, $body, $beforeDispatch); }
    };
    $report = $s->sync($readDrift, false);
    if ($change === 'metadata') {
        $s->sync($f, false);
        check($report['orders'][0]['action'] === 'created' && count($f->writes) === 1, 'Irrelevant metadata and key order do not stop one valid import');
    } else {
        check($report['orders'][0]['action'] === 'error' && $f->writes === [] && $f->crm === [], 'Changed mapped ' . $change . ' does not reach POST');
        check(isset(get_option(Maruderm_Eva_Order_Synchronizer::STATE)['retry']['8-drift']), 'A changed payload is retried from new data, not posted stale');
    }
}

[$f, $s] = fresh();
$f->eva['8-linked'] = eva('8-linked', 5, ['tracking_number' => '20450000000008']);
$f->crm[66] = crm(66, 1, '8-linked', '20450000000009');
$report = $s->sync($f, false);
check(array_column($report['orders'], 'action') === ['linked', 'review'] && $f->writes === [], 'Known source ID links without replacing a conflicting TTN');
$f->eva['8-linked']['status'] = 1;
$f->eva['8-linked']['tracking_number'] = null;
$f->crm[66]['status_id'] = 2;
$report = $s->sync($f, false);
check($report['orders'][0]['action'] === 'review' && $f->writes === [], 'A linked late hold prevents writes after source regression');
$f->eva['8-linked']['status'] = 5;
$f->eva['8-linked']['tracking_number'] = '20450000000009';
$report = $s->sync($f, false);
check($report['orders'][0]['action'] === 'matched' && $f->writes === [], 'Matching existing TTN resolves a linked late hold without rewriting');
$closedState = get_option(Maruderm_Eva_Order_Synchronizer::STATE);
check(! isset($closedState['import_holds']['8-linked']) && ! isset($closedState['import_hold_since']['8-linked'])
    && $health($closedState, time())['open_holds'] === 0, 'Verified link removes the hold and its timestamp from aggregate health');
$f->eva['8-linked']['tracking_number'] = null;
$f->crm[66]['status_id'] = 10;
$report = $s->sync($f, false);
check($report['orders'][0]['action'] === 'review' && $f->writes === [], 'Already-linked shipped order with a missing EVA TTN requires review');

[$f, $s] = fresh();
$f->eva['8-ambiguous'] = eva('8-ambiguous', 5, ['tracking_number' => '20450000000008']);
$f->crm[66] = crm(66, 10, '', '20450000000009');
$report = $s->sync($f, false);
check($report['orders'][0]['action'] === 'review' && $f->writes === [] && ! isset(get_option(Maruderm_Eva_Order_Synchronizer::LINKS)['8-ambiguous']), 'Matching phone/total is insufficient when late tracking conflicts');
$f->crm[67] = crm(67, 10, '', '20450000000008');
$f->crm[68] = crm(68, 10, '', '20450000000008');
$report = $s->sync($f, false);
check($report['orders'][0]['action'] === 'error' && $f->writes === [], 'Multiple exact late tracking matches do not auto-link');
unset($f->crm[68]);
$f->evaListOnly = [];
$report = $s->sync($f, false);
check($report['orders'][0]['action'] === 'adopted' && $f->writes === [], 'One exact late tracking match adopts without an EVA changed-order entry');

[$f, $s] = fresh();
for ($n = 1; $n <= 7; $n++) {
    $id = '8-held-' . $n;
    $f->eva[$id] = eva($id, 7);
    $GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::STATE]['import_holds'][$id] = 'Fixture hold';
    $GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::STATE]['retry'][$id] = true;
}
$f->eva['8-fresh-priority'] = eva('8-fresh-priority');
$f->evaListOnly = ['8-fresh-priority'];
$s->sync($f, false);
check($f->evaDetailReads[0] === '8-fresh-priority' && count($f->writes) === 1, 'Fresh intake precedes held rechecks even when holds were in retry');
$detailHolds = fn(Fixture $f) => array_values(array_filter($f->evaDetailReads, fn($id) => str_starts_with($id, '8-held-')));
check($detailHolds($f) === ['8-held-1', '8-held-2', '8-held-3', '8-held-4', '8-held-5'], 'Only five holds are revisited each cycle');
$f->evaDetailReads = [];
$f->evaListOnly = [];
$s->sync($f, false);
check($detailHolds($f) === ['8-held-6', '8-held-7', '8-held-1', '8-held-2', '8-held-3'] && count($f->writes) === 1, 'Recheck rotation reaches later holds without new provider writes');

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
    public function eva($m, $p, $b = null, ?callable $beforeDispatch = null) { return $this->f->eva($m, $p, $b, $beforeDispatch); }
    public function crm($m, $p, $b = null, ?callable $beforeDispatch = null) {
        // The second read of the order (fresh read before write) sees a manager cancellation.
        if ($m === 'GET' && str_starts_with($p, '/order/') && ++$this->reads === 2) { $this->f->crm[(int) substr($p, 7)]['status_id'] = 19; }
        return $this->f->crm($m, $p, $b, $beforeDispatch);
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
    public function crm($method, $path, $body = null, ?callable $beforeDispatch = null) {
        $order = ['id' => 100, 'source_id' => 9, 'source_uuid' => '8-1', 'grand_total' => 615.0, 'ordered_at' => '2026-10-20 08:00:00',
            'products' => [['sku' => '8682397030758', 'name' => 'Repair Cream', 'quantity' => 1, 'price' => 615.0]]];
        if ($method === 'POST') { if ($beforeDispatch !== null) $beforeDispatch(); return ['id' => 100]; }
        return str_starts_with($path, '/order?') ? ['data' => [$order], 'last_page' => 1] : $order;
    }
};
$create = new ReflectionMethod(Maruderm_Eva_Order_Synchronizer::class, 'create');
try {
    $createState = ['creation_reviews' => []];
    $reflectSync = new Maruderm_Eva_Order_Synchronizer();
    (new ReflectionMethod(Maruderm_Eva_Order_Synchronizer::class,'acquireLease'))->invoke($reflectSync);
    (new ReflectionProperty(Maruderm_Eva_Order_Synchronizer::class,'deadline'))->setValue($reflectSync,microtime(true)+170);
    (new ReflectionProperty(Maruderm_Eva_Order_Synchronizer::class,'monotonicDeadline'))->setValue($reflectSync,hrtime(true)/1e9+170);
    $create->invokeArgs($reflectSync, [$wrongNameClient, Maruderm_Eva_Order_Mapper::payload(eva(), $offers), &$createState]);
    check(false, 'English name in CRM read-back must be reported');
} catch (RuntimeException $e) { check(str_contains($e->getMessage(), 'розбіжностями'), 'Read-back detects name mismatch despite correct SKU and total'); } finally { (new ReflectionMethod(Maruderm_Eva_Order_Synchronizer::class,'releaseLease'))->invoke($reflectSync); }

// Discovery completeness: test the actual synchronizer against the observed
// data/pagination.count envelope without assuming stable provider ordering.
final class PaginatedEvaFixture
{
    public ?array $visible = null;
    public ?string $rejectDetail = null;
    public ?string $deadlineAfterDetail = null;
    public ?Maruderm_Eva_Order_Synchronizer $synchronizer = null;
    public string $fault = '';
    public array $offsets = [];
    public function __construct(public Fixture $inner) {}
    public function eva($method, $path, $body = null, ?callable $beforeDispatch = null): array
    {
        if ($method === 'GET' && str_starts_with($path, '/orders?')) {
            parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
            $offset = (int) $query['offset'];
            $this->offsets[] = $offset;
            $ids = $this->visible ?? array_keys($this->inner->eva);
            $ids = array_values(array_filter($ids, fn($id) => strtotime($this->inner->eva[$id]['updated']) >= strtotime($query['updated_from'])));
            $rows = array_map(fn($id) => array_intersect_key($this->inner->eva[$id], ['id' => true, 'updated' => true]),
                array_slice($ids, $offset, (int) $query['limit']));
            $page = ['success' => true, 'data' => $rows, 'pagination' => ['count' => count($ids), 'page' => intdiv($offset, 100) + 1, 'page_size' => 100]];
            if ($this->fault === 'missing_count') { unset($page['pagination']['count']); }
            if ($this->fault === 'malformed_data') { $page['data'] = ['invalid' => true]; }
            if ($this->fault === 'short_page' && count($rows) > 1) { array_pop($page['data']); }
            if ($this->fault === 'changing_count' && $offset > 0) { $page['pagination']['count']++; }
            if ($this->fault === 'duplicate_id' && $offset > 0 && $rows !== []) { $page['data'][0] = ['id' => $ids[0], 'updated' => $this->inner->eva[$ids[0]]['updated']]; }
            if ($this->fault === 'invalid_timestamp' && $rows !== []) { $page['data'][0]['updated'] = null; }
            if ($this->fault === 'relative_timestamp' && $rows !== []) { $page['data'][0]['updated'] = 'tomorrow'; }
            if ($this->fault === 'future_timestamp' && $rows !== []) { $page['data'][0]['updated'] = gmdate('c',time()+3600); }
            if ($this->fault === 'before_cursor' && $rows !== []) { $page['data'][0]['updated'] = gmdate('c',strtotime($query['updated_from'])-1); }
            if ($this->fault === 'page_429' && $offset > 0) { throw new RuntimeException('Fixture listing interrupted', 429); }
            return $page;
        }
        if ($method === 'GET') {
            $id = rawurldecode(substr($path, strlen('/orders/')));
            if ($id === $this->rejectDetail) { $this->rejectDetail = null; throw new RuntimeException('Fixture detail interrupted', 429); }
            if ($id === $this->deadlineAfterDetail && $this->synchronizer !== null) {
                (new ReflectionProperty(Maruderm_Eva_Order_Synchronizer::class, 'deadline'))->setValue($this->synchronizer, microtime(true) - 1);
            }
        }
        return $this->inner->eva($method, $path, $body, $beforeDispatch);
    }
    public function crm($method, $path, $body = null, ?callable $beforeDispatch = null): array { return $this->inner->crm($method, $path, $body, $beforeDispatch); }
}
function paginatedFixture(int $count, bool $sameTimestamp = false, bool $descending = false): array
{
    [$inner, $s] = fresh();
    for ($i = 0; $i < $count; $i++) {
        $id = '8-fixture-scan-' . $i;
        $stamp = gmdate('c', strtotime('2026-10-20T00:00:00Z') + ($sameTimestamp ? 0 : $i * 60));
        $inner->eva[$id] = eva($id, 9, ['created' => $stamp, 'updated' => $stamp]);
    }
    $f = new PaginatedEvaFixture($inner);
    if ($descending) { $f->visible = array_reverse(array_keys($inner->eva)); }
    return [$f, $s];
}
$stateKey = Maruderm_Eva_Order_Synchronizer::STATE;
$cleanRun = new ReflectionMethod(Maruderm_Eva_Order_Synchronizer::class, 'cleanRun');
foreach ([[false,true],[false,false],[true,false]] as [$same,$descending]) {
    [$f,$s] = paginatedFixture(1001,$same,$descending);
    $previewBefore = $GLOBALS['options'];
    $preview = $s->sync($f,true);
    check($preview['discovery_incomplete'] && $GLOBALS['options'] === $previewBefore && $f->inner->writes === [], 'Incomplete preview is read-only');
    $r = $s->sync($f,false);
    $state = get_option($stateKey,[]);
    check($r['discovery_incomplete'] && $r['discovery_reason'] === 'page_limit' && ! $cleanRun->invoke(null,$r)
        && ! isset($state['eva_cursor']), '1,001-row scan is incomplete regardless of ordering or shared timestamp');
    check(count($state['collection_pending']) === 1000 && $state['discovery_progress']['next_offset'] === 1000
        && $state['discovery_progress']['expected_count'] === 1001 && $f->inner->evaDetailReads === [] && $f->inner->writes === [],
        'Incomplete scan retains validated IDs and diagnostic position without actions');
    $r = $s->sync($f,false);
    check($r['discovery_incomplete'] && ! isset(get_option($stateKey)['eva_cursor']) && count(get_option($stateKey)['collection_pending']) === 1000,
        'Repeated overflow never advances watermark or doubles pending rows');
    // Simulate a later independently complete listing of the one remaining order;
    // pending rows from the earlier partial scan must be processed even when omitted now.
    $remaining = array_values(array_diff(array_keys($f->inner->eva),array_keys(get_option($stateKey)['collection_pending'])));
    check(count($remaining) === 1,'One synthetic row remains outside capped discovery');
    $f->visible = $remaining;
    $r = $s->sync($f,false);
    check(! $r['discovery_incomplete'] && ! $r['queue_incomplete'] && $cleanRun->invoke(null,$r)
        && count(array_unique($f->inner->evaDetailReads)) === 1001 && $f->inner->writes === []
        && get_option($stateKey)['collection_pending'] === [] && ! isset(get_option($stateKey)['discovery_progress']),
        'Complete later scan resumes all retained IDs without skipped rows or writes');
}
[$f,$s] = paginatedFixture(1001);
$s->sync($f,false);
ob_start(); $s->notice(); $notice = ob_get_clean();
check(str_contains($notice,'Неповний пошук EVA') && str_contains($notice,'Необроблені виявлені замовлення: 1000')
    && ! str_contains($notice,'8-fixture-scan-'), 'Blocked discovery notice exposes only aggregate pending count, not order IDs');
[$f,$s] = paginatedFixture(1000);
$r = $s->sync($f,false);
check(! $r['discovery_incomplete'] && $cleanRun->invoke(null,$r) && count($f->inner->evaDetailReads) === 1000,
    'Exactly 1,000 distinct rows and matching count are a complete positive control');
// Trusted fixed response-receipt time, zero undocumented clock tolerance,
// and an inclusive updated_from lower bound. Explicit offsets are respected.
$instantCheck = new ReflectionMethod(Maruderm_Eva_Order_Synchronizer::class, 'discoveryUpdateInstant');
$bound = strtotime('2026-10-20T08:00:00Z');
check($instantCheck->invoke(null,'2026-10-20T08:00:00Z',$bound,$bound+0.5) === [$bound,''], 'Exact updated_from boundary accepted');
check($instantCheck->invoke(null,'2026-10-20T10:00:00.500000+02:00',$bound,$bound+0.5) === [$bound,''], 'Exact collected-at fractional boundary accepted with explicit timezone');
check($instantCheck->invoke(null,'2026-10-20T08:00:00.500001Z',$bound,$bound+0.5) === [null,'future_updated_at'], 'Even fractional future timestamp beyond receipt is incomplete');
check($instantCheck->invoke(null,'2026-10-20T07:59:59.999999Z',$bound,$bound+0.5) === [null,'updated_before_cursor'], 'Timestamp before requested lower bound is incomplete');
[$f,$s] = paginatedFixture(1);
$boundary = time();
$f->inner->eva['8-fixture-scan-0']['updated'] = gmdate('c',$boundary);
$r = $s->sync($f,false);
check(! $r['discovery_incomplete'] && get_option($stateKey)['eva_cursor'] === $boundary && $f->inner->writes === [], 'Actual scan accepts current-time source update and does not write cancelled fixture');
foreach (['missing_count','malformed_data','short_page','changing_count','duplicate_id','invalid_timestamp','relative_timestamp','future_timestamp','before_cursor','page_429'] as $fault) {
    [$f,$s] = paginatedFixture(101);
    $f->fault = $fault;
    $r = $s->sync($f,false);
    check($r['discovery_incomplete'] && ! $cleanRun->invoke(null,$r)
        && ! isset(get_option($stateKey)['eva_cursor']) && $f->inner->evaDetailReads === [] && $f->inner->writes === [],
        'Malformed or interrupted discovery does not act or advance: '.$fault);
    if ($fault === 'future_timestamp' || $fault === 'before_cursor') {
        check($r['discovery_reason'] === ($fault === 'future_timestamp' ? 'future_updated_at' : 'updated_before_cursor'),
            'Timestamp-bound failure reports precise sanitized reason');
    }
    if (in_array($fault,['changing_count','duplicate_id','page_429'],true)) {
        check(count(get_option($stateKey)['collection_pending']) === 100,'Previously validated page remains pending: '.$fault);
    }
    $obs = Maruderm_Eva_Order_Synchronizer::observerSummary(['last_run'=>$r,'checked_at'=>gmdate('c',$now)],$now);
    check($obs['observed_sync_at'] === null,'Incomplete discovery cannot present a completed observer sample');
}
// 429 after one successful synthetic create: save failed ID and unattempted successor.
[$inner,$s] = fresh();
foreach ([60,20,0] as $i => $minutes) {
    $id = '8-fixture-retry-'.$i;
    $stamp = gmdate('c',strtotime('2026-10-20T00:00:00Z')+$minutes*60);
    $phone = '05011111'.sprintf('%02d',$i);
    $inner->eva[$id] = eva($id,1,['created'=>$stamp,'updated'=>$stamp,'customer'=>['phone'=>$phone],'recipient'=>['phone'=>$phone]]);
}
$f = new PaginatedEvaFixture($inner); $f->rejectDetail = '8-fixture-retry-1';
$r = $s->sync($f,false); $state = get_option($stateKey,[]);
check($r['collection_interrupted'] && $r['queue_incomplete'] && ! isset($state['eva_cursor'])
    && isset($state['retry']['8-fixture-retry-1'],$state['collection_pending']['8-fixture-retry-2']),
    '429 holds cursor, saves failed and unattempted IDs separately');
check(count(array_filter($inner->writes,fn($w)=>$w[0]==='crm' && $w[1]==='POST'))===1,'First synthetic order created once before interruption');
$f->visible = [];
$r = $s->sync($f,false);
check(! $r['queue_incomplete'] && ! $r['collection_interrupted'] && get_option($stateKey)['collection_pending'] === []
    && get_option($stateKey)['retry'] === [] && count(get_option(Maruderm_Eva_Order_Synchronizer::LINKS)) === 3,
    'Interrupted work resumes even when no IDs appear again in listing');
$posts = array_values(array_filter($inner->writes,fn($w)=>$w[0]==='crm' && $w[1]==='POST'));
check(count($posts)===3 && count(array_unique(array_map(fn($w)=>$w[3]['source_uuid'],$posts)))===3, 'Exactly one synthetic create for each ID, no duplicate on restart');
[$f,$s] = paginatedFixture(3);
$f->synchronizer = $s; $f->deadlineAfterDetail = '8-fixture-scan-0';
$r = $s->sync($f,false);
check($r['budget_exhausted'] && $r['queue_incomplete'] && ! isset(get_option($stateKey)['eva_cursor']) && count(get_option($stateKey)['collection_pending'])===2,
    'Budget cutoff preserves both unattempted rows before advancing cursor');
$f->deadlineAfterDetail = null; $f->visible = [];
$r = $s->sync($f,false);
check(! $r['queue_incomplete'] && count(array_unique($f->inner->evaDetailReads))===3 && $f->inner->writes===[],
    'Budget-cutoff pending rows resume without listing or writes');
[$f,$s] = paginatedFixture(1);
$GLOBALS['fixture_fail_state_write'] = true;
try { $s->sync($f,false); check(false,'Unverified pending persistence must block action'); }
catch (RuntimeException $e) { check($f->inner->evaDetailReads===[] && $f->inner->writes===[], 'Pending persistence failure blocks all order actions'); }
unset($GLOBALS['fixture_fail_state_write']);
[$inner,$s] = fresh();
$inner->eva['8-fixture-link-save'] = eva('8-fixture-link-save');
$f = new PaginatedEvaFixture($inner);
$GLOBALS['fixture_fail_links_write'] = true;
try { $s->sync($f,false); check(false,'Unverified link persistence may not commit cursor'); }
catch (RuntimeException $e) {
    $state = get_option($stateKey,[]);
    check(isset($state['collection_pending']['8-fixture-link-save'],$state['creation_reviews']['8-fixture-link-save']) && ! isset($state['eva_cursor'])
        && count(array_filter($inner->writes,fn($w)=>$w[0]==='crm' && $w[1]==='POST'))===1,
        'Link persistence failure leaves pending ID and old cursor for exact source_uuid recovery');
}
unset($GLOBALS['fixture_fail_links_write']);
$f->visible=[];
$r = $s->sync($f,false);
check(isset(get_option(Maruderm_Eva_Order_Synchronizer::LINKS)['8-fixture-link-save'])
    && get_option($stateKey)['collection_pending']===[] && count(array_filter($inner->writes,fn($w)=>$w[0]==='crm' && $w[1]==='POST'))===1,
    'Pending link is recovered after restart without duplicate create');


// Post-create evidence: synthetic remote writes only; immutable original
// expectation is persisted before an attempt and resolved by read-only lookup.
final class CreateReadbackFixture
{
    public string $readbackFault = '';
    public string $lookupFault = '';
    public string $lookupAfterPostFault = '';
    public string $postFault = '';
    public int $attempts = 0;
    public array $readbacks = [];
    public function __construct(public Fixture $inner) {}
    public function eva($m,$p,$b=null, ?callable $beforeDispatch = null): array { return $this->inner->eva($m,$p,$b, $beforeDispatch); }
    public function crm($m,$p,$b=null, ?callable $beforeDispatch = null): array
    {
        if ($m === 'POST' && $p === '/order') {
            if ($beforeDispatch !== null) { $beforeDispatch(); }
            $this->attempts++;
            $review = get_option(Maruderm_Eva_Order_Synchronizer::STATE,[])['creation_reviews'][$b['source_uuid']] ?? null;
            check(is_array($review) && ($review['expected']['source_uuid'] ?? null) === $b['source_uuid'],
                'Intent evidence is durably stored before synthetic POST');
            if ($this->postFault === 'lost_before_response') { throw new RuntimeException('Fixture unknown POST outcome'); }
            $r = $this->inner->crm($m,$p,$b, $beforeDispatch);
            if ($this->postFault === 'missing_uuid_after_create') { $this->inner->crm[$r['id']]['source_uuid'] = null; }
            if ($this->postFault === 'lost_after_create') { throw new RuntimeException('Fixture created then response lost'); }
            if ($this->postFault === 'invalid_id') { return ['id'=>true]; }
            return $r;
        }
        if ($m === 'GET' && str_starts_with($p,'/order?') && str_contains($p,'filter[source_uuid]')) {
            $fault = $this->attempts > 0 && $this->lookupAfterPostFault !== '' ? $this->lookupAfterPostFault : $this->lookupFault;
            if ($fault !== '') {
                preg_match('/filter\[source_uuid\]=([^&]+)/',$p,$parts);
                $uuid = rawurldecode($parts[1]);
                $row = ['id'=>100,'source_id'=>9,'source_uuid'=>$uuid];
                return match($fault) {
                    'missing_data' => ['last_page'=>1],
                    'nonlist' => ['data'=>['row'=>$row],'last_page'=>1],
                    'missing_page' => ['data'=>[]],
                    'next_page' => ['data'=>[],'last_page'=>2],
                    'wrong_page' => ['data'=>[],'last_page'=>1,'current_page'=>2],
                    'wrong_total' => ['data'=>[],'last_page'=>1,'total'=>1],
                    'duplicate' => ['data'=>[$row,$row],'last_page'=>1],
                    'wrong_uuid' => ['data'=>[array_replace($row,['source_uuid'=>'wrong'])],'last_page'=>1],
                    'wrong_source' => ['data'=>[array_replace($row,['source_id'=>2])],'last_page'=>1],
                    'bad_id' => ['data'=>[array_replace($row,['id'=>true])],'last_page'=>1],
                    default => throw new LogicException('Unknown lookup fixture'),
                };
            }
        }
        $r = $this->inner->crm($m,$p,$b, $beforeDispatch);
        if ($m !== 'GET' || ! str_contains($p,'?include=products.offer')) { return $r; }
        $this->readbacks[] = $p;
        switch ($this->readbackFault) {
            case 'same_total': $r['products'][0]['quantity']=1; $r['products'][0]['price']=200; break;
            case 'missing_quantity': unset($r['products'][0]['quantity']); break;
            case 'missing_price': unset($r['products'][0]['price']); break;
            case 'missing_time': unset($r['ordered_at']); break;
            case 'shifted_time': $r['ordered_at']='2026-10-20 06:00:00'; break;
            case 'wrong_name': $r['products'][0]['name']='Wrong name'; break;
            case 'wrong_id': $r['id']=999; break;
            case 'wrong_uuid': $r['source_uuid']='wrong'; break;
            case 'wrong_source': $r['source_id']=2; break;
            case 'conflicting_sku': $r['products'][0]['offer']=['sku'=>'wrong']; break;
            case 'fractional_quantity': $r['products'][0]['quantity']='2.5'; break;
            case 'subcent_price': $r['products'][0]['price']='100.001'; break;
            case 'missing_total': unset($r['grand_total']); break;
            case 'explicit_utc': $r['ordered_at']='2026-10-20T08:00:00Z'; $r['products'][0]['quantity']='2.000';
                $r['products'][0]['price']='100.0000'; $r['products'][0]['offer']=['sku'=>$r['products'][0]['sku']];
                unset($r['products'][0]['sku']); $r['grand_total']='200.00'; break;
        }
        return $r;
    }
}
function newCreateFixture(): array
{
    [$inner,$s] = fresh();
    $id = '8-fixture-verification';
    $inner->eva[$id] = eva($id,1,['price'=>200.0,'items'=>[['id'=>'i1','article'=>'8682397030758','sku'=>'2597589','quantity'=>2,'price'=>'100.00','name'=>'Крем']]]);
    return [new CreateReadbackFixture($inner),$s,$id];
}
foreach (['same_total','missing_quantity','missing_price','missing_time','shifted_time','wrong_name','wrong_id','wrong_uuid','wrong_source',
    'conflicting_sku','fractional_quantity','subcent_price','missing_total'] as $fault) {
    [$f,$s,$id] = newCreateFixture();
    $f->readbackFault = $fault;
    $r = $s->sync($f,false);
    $state = get_option($stateKey,[]);
    $review = $state['creation_reviews'][$id] ?? null;
    $expected = $review['expected'] ?? [];
    check($r['creation_review_pending'] && ! $cleanRun->invoke(null,$r) && $f->attempts===1
        && ! isset(get_option(Maruderm_Eva_Order_Synchronizer::LINKS,[])[$id]),
        'Create mismatch remains unresolved and unlinked: '.$fault);
    check(($review['crm_id'] ?? null)===100 && ($expected['ordered_at'] ?? null)==='2026-10-20 08:00:00'
        && ($expected['lines'][0][2] ?? null)===2 && ($expected['lines'][0][3] ?? null)===10000
        && ($expected['total_cents'] ?? null)===20000 && ! array_key_exists('buyer',$expected) && ! array_key_exists('shipping',$expected),
        'Original sanitized quantity/unit/time/total evidence retained: '.$fault);
    // Simulate an existing link from interrupted persistence, and a state that would
    // ordinarily trigger downstream EVA status update. No such action while unresolved.
    $GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::LINKS] = [$id=>['crm'=>100,'closed'=>false]];
    $f->inner->crm[100]['status_id']=8;
    $f->inner->crm[100]['shipping']['tracking_code']='20400000000000';
    $f->inner->eva[$id]['status']=11;
    $f->inner->eva[$id]['items'][0]['quantity']=1;
    $f->inner->eva[$id]['items'][0]['price']='200.00';
    $f->inner->evaListOnly=[];
    $writes = count($f->inner->writes);
    $r = $s->sync($f,false);
    check(get_option($stateKey)['creation_reviews'][$id]['expected']===$expected && $r['creation_review_pending']
        && $f->attempts===1 && count($f->inner->writes)===$writes,
        'Read-only retry retains original evidence and excludes unresolved status/payment reconciliation: '.$fault);
    $health = Maruderm_Eva_Order_Synchronizer::healthSummary(get_option($stateKey),time());
    check($health['open_holds']===1 && $health['oldest_hold_age_seconds']!==null, 'Unresolved create is an observable durable hold: '.$fault);
    $obs=Maruderm_Eva_Order_Synchronizer::observerSummary(get_option($stateKey)+['last_run'=>$r,'checked_at'=>gmdate('c')],time());
    check($obs['open_holds']===1 && $obs['observed_sync_at']!==null && ! $cleanRun->invoke(null,$r),
        'Completed read-only review remains observable without green verification: '.$fault);
    $previewBefore = $GLOBALS['options'];
    $s->sync($f,true);
    check($GLOBALS['options']===$previewBefore && count($f->inner->writes)===$writes,'Unresolved preview persists nothing: '.$fault);
    // Positive readback of original data permits linking, with existing manager push disabled.
    $f->readbackFault='';
    $GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::PUSH]=false;
    $r = $s->sync($f,false);
    check(! $r['creation_review_pending'] && get_option($stateKey)['creation_reviews']===[]
        && get_option(Maruderm_Eva_Order_Synchronizer::LINKS)[$id]['crm']===100 && $f->attempts===1
        && count($f->inner->writes)===$writes,
        'Matching original readback clears review without duplicate create: '.$fault);
}
[$f,$s,$id] = newCreateFixture();
$f->readbackFault='explicit_utc';
$r=$s->sync($f,false);
check(! $r['creation_review_pending'] && $f->attempts===1 && isset(get_option(Maruderm_Eva_Order_Synchronizer::LINKS)[$id]),
    'Exact numeric strings, linked SKU and explicit UTC normalize without guessing values');
foreach (['missing_data','nonlist','missing_page','next_page','wrong_page','wrong_total','duplicate','wrong_uuid','wrong_source','bad_id'] as $fault) {
    [$f,$s,$id] = newCreateFixture();$f->lookupFault=$fault;
    $r=$s->sync($f,false);
    check($f->attempts===0 && $f->inner->writes===[] && isset(get_option($stateKey)['retry'][$id])
        && ! isset(get_option(Maruderm_Eva_Order_Synchronizer::LINKS,[])[$id]) && ! $cleanRun->invoke(null,$r),
        'Malformed/ambiguous/incomplete UUID lookup is never evidence of absence: '.$fault);
}
[$f,$s,$id] = newCreateFixture();$f->lookupAfterPostFault='next_page';
$r=$s->sync($f,false);
check($r['creation_review_pending'] && $f->attempts===1 && get_option($stateKey)['creation_reviews'][$id]['crm_id']===100,
    'Incomplete lookup after synthetic POST retains known response ID and durable intent');
$s->sync($f,false);
check($f->attempts===1 && count($f->inner->writes)===1,'Incomplete post-create lookup does not retry POST');
foreach (['lost_before_response','lost_after_create','invalid_id'] as $fault) {
    [$f,$s,$id]=newCreateFixture();$f->postFault=$fault;
    $r=$s->sync($f,false);
    check($r['creation_review_pending'] && $f->attempts===1 && isset(get_option($stateKey)['creation_reviews'][$id]),
        'Unknown POST outcome is retained as unresolved intent: '.$fault);
    $f->postFault='';$f->inner->evaListOnly=[];
    $r=$s->sync($f,false);
    check($f->attempts===1,'Unknown POST outcome never posts a second time: '.$fault);
    if ($fault==='lost_before_response') {
        check($r['creation_review_pending'] && $f->inner->writes===[],'Empty lookup after uncertain POST is read-only hold, not permission to create');
    } else {
        check(! $r['creation_review_pending'] && isset(get_option(Maruderm_Eva_Order_Synchronizer::LINKS)[$id]) && count($f->inner->writes)===1,
            'Exact original readback resolves a lost/malformed response without duplicate create');
    }
}
[$f,$s,$id]=newCreateFixture();$f->readbackFault='wrong_name';$s->sync($f,false);
$f->inner->crm[101]=$f->inner->crm[100];$f->inner->crm[101]['id']=101;unset($f->inner->crm[100]);$f->readbackFault='';
$r=$s->sync($f,false);
check($r['creation_review_pending'] && get_option($stateKey)['creation_reviews'][$id]['crm_id']===100 && $f->attempts===1
    && !isset(get_option(Maruderm_Eva_Order_Synchronizer::LINKS,[])[$id]),'A different ID returned for the same UUID cannot replace known create identity');
[$f,$s,$id]=newCreateFixture();
$GLOBALS['fixture_fail_review_write']=true;
try { $s->sync($f,false); check(false,'Unverified create intent persistence must stop'); }
catch (RuntimeException $e) { check($f->attempts===0 && $f->inner->writes===[], 'No synthetic POST if original expectation persistence fails'); }
unset($GLOBALS['fixture_fail_review_write']);
[$f,$s,$id]=newCreateFixture();
$GLOBALS['options'][$stateKey]=['creation_reviews'=>null];
try { $s->sync($f,false); check(false,'Corrupt creation review map must block'); }
catch (RuntimeException $e) { check($f->attempts===0 && $f->inner->writes===[],'Corrupt creation review state cannot be treated as absence'); }

// Unknown create identity must not reconcile an indistinguishable manual link.
[$f,$s,$id]=newCreateFixture();$f->postFault='lost_before_response';$s->sync($f,false);
$manual='8-fixture-manual-link';$f->inner->eva[$manual]=eva($manual,1);
$f->inner->crm[40]=crm(40,2,'');
$GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::LINKS]=[$manual=>['crm'=>40,'closed'=>false]];
$f->inner->evaListOnly=[];
$r=$s->sync($f,false);
check(array_column($r['orders'],'action','eva')[$manual]==='review' && $f->inner->writes===[] && $f->attempts===1,
    'Unknown create identity blocks ambiguous UUID-less linked status operations');


// A source-wide UUID-less candidate cache is not an ownership map. Distinct
// source UUIDs with the same content must never both adopt one CRM order.
[$f,$s]=fresh();
$f->eva['8-fixture-claim-first']=eva('8-fixture-claim-first');
$f->eva['8-fixture-claim-second']=eva('8-fixture-claim-second');
$f->crm[36]=crm(36,2);
$r=$s->sync($f,false);
$links=get_option(Maruderm_Eva_Order_Synchronizer::LINKS,[]);$state=get_option($stateKey,[]);
check(count($links)===1 && $links['8-fixture-claim-first']['crm']===36 && !isset($links['8-fixture-claim-second'])
    && isset($state['import_holds']['8-fixture-claim-first'],$state['import_holds']['8-fixture-claim-second'])
    && $f->writes===[],
    'Repeated UUID-less candidate is quarantined; original link also held, no duplicate adoption/create or status push');
$s->sync($f,false);
check(count(get_option(Maruderm_Eva_Order_Synchronizer::LINKS,[]))===1 && $f->writes===[],
    'Claim collision remains held across restart without blind create');
[$f,$s,$id]=newCreateFixture();$f->readbackFault='wrong_name';$s->sync($f,false);
check(get_option($stateKey)['creation_reviews'][$id]['crm_id']===100,'Fixture establishes a known reserved create identity');
$f->inner->crm[100]['source_uuid']=null;
$other='8-fixture-reserved-claim';
$f->inner->eva[$other]=$f->inner->eva[$id];
$f->inner->eva[$other]['id']=$other;
$f->inner->evaListOnly=[$other];
$r=$s->sync($f,false);
check(!isset(get_option(Maruderm_Eva_Order_Synchronizer::LINKS,[])[$other])
    && isset(get_option($stateKey)['import_holds'][$other],get_option($stateKey)['creation_reviews'][$id])
    && $f->attempts===1 && count($f->inner->writes)===1,
    'Known creation-review reservation is visible as a collision, not filtered into permission to create');
// A newly created unresolved record was not in the source-wide cache before POST.
[$f,$s,$id]=newCreateFixture();
$other='8-fixture-new-reservation';
$f->inner->eva[$other]=$f->inner->eva[$id];
$f->inner->eva[$other]['id']=$other;
$f->postFault='missing_uuid_after_create';
$r=$s->sync($f,false);
check($f->attempts===1 && count($f->inner->writes)===1
    && isset(get_option($stateKey)['creation_reviews'][$id],get_option($stateKey)['import_holds'][$other])
    && !isset(get_option(Maruderm_Eva_Order_Synchronizer::LINKS,[])[$other]),
    'POST invalidates prior manual list: newly visible unresolved reserved candidate is held, not duplicated');
[$f,$s]=fresh();
$a='8-fixture-distinct-a';$b='8-fixture-distinct-b';
$f->eva[$a]=eva($a);
$f->eva[$b]=eva($b,1,['customer'=>['phone'=>'+380501234567'],'recipient'=>['phone'=>'+380501234567']]);
$f->crm[36]=crm(36,1);
$f->crm[37]=crm(37,1);
$f->crm[37]['buyer']['phone']='380501234567';
$f->crm[37]['shipping']['recipient_phone']='+380501234567';
$r=$s->sync($f,false);
$links=get_option(Maruderm_Eva_Order_Synchronizer::LINKS,[]);
check(($links[$a]['crm']??null)===36 && ($links[$b]['crm']??null)===37
    && empty(get_option($stateKey)['import_holds']) && $f->writes===[],
    'Independent unique UUID-less records still adopt without false collision');
$s->sync($f,false);
check(get_option(Maruderm_Eva_Order_Synchronizer::LINKS,[])===$links && empty(get_option($stateKey)['import_holds']) && $f->writes===[],
    'Same source retaining its own link is not a collision');
[$f,$s]=fresh();
$a='8-fixture-old-claim';$b='8-fixture-direct-new-claim';
$f->eva[$a]=eva($a);$f->eva[$b]=eva($b);
$f->crm[36]=crm(36,2,$b);
$GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::LINKS]=[$a=>['crm'=>36,'closed'=>false]];
$r=$s->sync($f,false);
check(!isset(get_option(Maruderm_Eva_Order_Synchronizer::LINKS,[])[$b])
    && isset(get_option($stateKey)['import_holds'][$a],get_option($stateKey)['import_holds'][$b]) && $f->writes===[],
    'Exact UUID lookup conflicting with an existing local claim is quarantined, not double-linked');


// Deadline/lease dispatch barriers: all in-memory, no real HTTP / WordPress.
$lockKey='maruderm_eva_order_sync_lock';
$clock = new ReflectionProperty(Maruderm_Eva_Order_Synchronizer::class,'deadline');
$mono = new ReflectionProperty(Maruderm_Eva_Order_Synchronizer::class,'monotonicDeadline');
$successor=['owner'=>'successor','expires'=>time()+240];
[$f,$s]=fresh();
$f->eva['8-fixture-deadline']=eva('8-fixture-deadline');
$GLOBALS['options'][$lockKey]=$successor;
try { $s->sync($f,false); check(false,'Active lease must block competing runner'); }
catch (RuntimeException $e) { check($f->writes===[] && $f->evaDetailReads===[] && get_option($lockKey)===$successor,'Active lease not overwritten or released'); }
$r=$s->sync($f,true);
check($r['preview'] && $f->writes===[] && get_option($lockKey)===$successor,'Preview is read-only without acquiring a competing lease');
[$f,$s]=fresh();
$f->eva['8-fixture-lease-race']=eva('8-fixture-lease-race');
$GLOBALS['fixture_before_lock_insert']=function()use($lockKey,$successor){$GLOBALS['options'][$lockKey]=$successor;};
try { $s->sync($f,false); check(false,'Competing insert must block'); }
catch (RuntimeException $e) { check(get_option($lockKey)===$successor && $f->writes===[],'Atomic unique insert cannot overwrite a contender'); }
unset($GLOBALS['fixture_before_lock_insert']);
[$f,$s]=fresh();
$GLOBALS['options'][$lockKey]=['owner'=>'stale','expires'=>time()-5];
$f->eva['8-fixture-expired-lease']=eva('8-fixture-expired-lease');
$r=$s->sync($f,false);
check(count($f->writes)===1 && get_option($lockKey)===false,'Expired lease removed by exact comparison and valid successor creates once');
$s->sync($f,false);
check(count($f->writes)===1,'Valid successor rerun is idempotent');
[$f,$s]=fresh();
$id='8-fixture-before-intent';$f->eva[$id]=eva($id);
$client=new class($f,$s,$id) {
    private int $reads=0;
    public function __construct(private Fixture $inner,private Maruderm_Eva_Order_Synchronizer $sync,private string $id) {}
    public function eva($m,$p,$b=null,?callable $beforeDispatch=null) {
        $r=$this->inner->eva($m,$p,$b,$beforeDispatch);
        if ($m==='GET' && $p==='/orders/'.$this->id && ++$this->reads===2) {
            (new ReflectionProperty(Maruderm_Eva_Order_Synchronizer::class,'deadline'))->setValue($this->sync,microtime(true)-1);
        }
        return $r;
    }
    public function crm($m,$p,$b=null,?callable $beforeDispatch=null) {return $this->inner->crm($m,$p,$b,$beforeDispatch);}
};
$r=$s->sync($client,false);
check($r['budget_exhausted'] && $f->writes===[] && isset(get_option($stateKey)['retry'][$id]) && empty(get_option($stateKey)['creation_reviews']),
    'Deadline expired during final EVA read: no intent or POST, durable retry');
$s->sync($f,false);
check(count($f->writes)===1 && isset(get_option(Maruderm_Eva_Order_Synchronizer::LINKS)[$id]),'Known no-dispatch retry creates once on fresh run');
foreach(['wall','monotonic','reserve'] as $kind) {
    [$f,$s]=fresh();
    $id='8-fixture-dispatch-'.$kind;$f->eva[$id]=eva($id);
    $f->beforeWrite=function()use($s,$kind,$clock,$mono){
        if($kind==='monotonic'){$mono->setValue($s,hrtime(true)/1e9-1);}
        else {$clock->setValue($s,microtime(true)+($kind==='reserve'?5:-1));}
    };
    $r=$s->sync($f,false);
    check($f->writes===[] && isset(get_option($stateKey)['creation_reviews'][$id]) && $r['creation_review_pending'],
        "Final dispatch barrier rejects $kind deadline with durable original intent");
    $f->beforeWrite=null;$s->sync($f,false);
    check($f->writes===[] && isset(get_option($stateKey)['creation_reviews'][$id]),'Durable intent with absent remote evidence remains read-only, no blind POST');
}
[$f,$s]=fresh();
$id='8-fixture-after-intent';$f->eva[$id]=eva($id);
$GLOBALS['fixture_after_option_write']=function($name,$value)use($stateKey,$id,$clock,$s){if($name===$stateKey && isset($value['creation_reviews'][$id])){$clock->setValue($s,microtime(true)-1);}};
$r=$s->sync($f,false);
unset($GLOBALS['fixture_after_option_write']);
check($f->writes===[] && isset(get_option($stateKey)['creation_reviews'][$id]) && $r['budget_exhausted'],'Deadline elapsed during verified intent save blocks before transport');
[$f,$s]=fresh();
$id='8-fixture-new-owner';$f->eva[$id]=eva($id);
$sentinel=['successor'=>'preserve'];
$f->beforeWrite=function()use($lockKey,$successor,$stateKey,$sentinel){
    $GLOBALS['options'][$lockKey]=$successor;
    $GLOBALS['options'][$stateKey]=$sentinel;
};
try { $s->sync($f,false); check(false,'Lease loss must terminate old writer'); }
catch(RuntimeException $e){check($f->writes===[] && get_option($lockKey)===$successor && get_option($stateKey)===$sentinel,'No POST, stale-owner state overwrite, or successor unlock after lease loss');}
[$f,$s]=fresh();
$id='8-fixture-db-loss';$f->eva[$id]=eva($id);
$f->beforeWrite=function(){ $GLOBALS['fixture_lock_db_missing']=true; };
try { $s->sync($f,false); check(false,'Missing DB lease evidence must terminate writer'); }
catch(RuntimeException $e){check($f->writes===[] && isset(get_option($stateKey)['creation_reviews'][$id]),'Direct DB lease missing blocks despite still-present cached option and keeps intent');}
unset($GLOBALS['fixture_lock_db_missing']);

// Exercise actual client's final dispatch callback through a synthetic HTTP sink.
function get_transient($name){return false;}
function wp_remote_request($url,$args){$GLOBALS['fixture_transport'][]=$args['method'];return ['synthetic'=>true];}
$GLOBALS['fixture_transport']=[];
$transport=new Maruderm_Eva_Order_Client();
$request=new ReflectionMethod(Maruderm_Eva_Order_Client::class,'request');
try{$request->invoke($transport,'POST','https://example.invalid','',[],function(){throw new RuntimeException('synthetic final dispatch veto');});check(false,'Transport must honor final callback');}
catch(RuntimeException $e){check($GLOBALS['fixture_transport']===[] && $e->getMessage()==='synthetic final dispatch veto','Actual client final callback prevents synthetic HTTP dispatch');}
$result=$request->invoke($transport,'POST','https://example.invalid','',[],function(){});
check($GLOBALS['fixture_transport']===['POST'] && $result===['synthetic'=>true],'Actual client passes exactly one request when final callback accepts');


// Model the independent review's exact interleaving: former owner pauses after
// PHP precheck, successor takes the lease and persists newer state, former SQL
// statement resumes. InnoDB behavior of this statement still needs real DB QA.
foreach (['state','links'] as $lane) {
    [$f,$s]=fresh();
    $id='8-fixture-fenced-'.$lane;$f->eva[$id]=eva($id);
    $target=$lane==='state'?$stateKey:Maruderm_Eva_Order_Synchronizer::LINKS;
    $successorState=['successor_intent'=>['expected'=>'original durable evidence']];
    $successorLinks=['8-fixture-successor'=>['crm'=>995,'closed'=>false]];
    $GLOBALS['fixture_before_fenced_write']=function($name,$value)use($target,$lockKey,$successor,$stateKey,$successorState,$successorLinks){
        if($name!==$target){return;}
        // New owner appears after former check but before modeled SQL statement.
        $GLOBALS['options'][$lockKey]=$successor;
        $GLOBALS['options'][$stateKey]=$successorState;
        $GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::LINKS]=$successorLinks;
    };
    try{$s->sync($f,false);check(false,'Lost lease at fenced statement must stop');}
    catch(RuntimeException $e){
        check(get_option($lockKey)===$successor && get_option($stateKey)===$successorState
            && get_option(Maruderm_Eva_Order_Synchronizer::LINKS)===$successorLinks,
            "Former $lane write cannot overwrite successor's durable state or links");
        check(count($f->writes)===($lane==='state'?0:1),'No follow-on synthetic action after lost lease');
    }
    unset($GLOBALS['fixture_before_fenced_write']);
}
[$f,$s]=fresh();
$id='8-fixture-fenced-intent';$f->eva[$id]=eva($id);
$GLOBALS['fixture_before_fenced_write']=function($name,$value)use($lockKey,$successor,$stateKey,$id){
    if($name===$stateKey && isset(unserialize($value)['creation_reviews'][$id])){
        $GLOBALS['options'][$lockKey]=$successor;
        $GLOBALS['options'][$stateKey]=['creation_reviews'=>['8-fixture-successor'=>['expected'=>'newer intention']]];
    }
};
try{$s->sync($f,false);check(false,'Successor wins before intent persistence');}
catch(RuntimeException $e){check($f->writes===[] && array_keys(get_option($stateKey)['creation_reviews'])===['8-fixture-successor'],'Durable pre-POST intent cannot clobber successor review; zero POST');}
unset($GLOBALS['fixture_before_fenced_write']);
[$f,$s]=fresh();
$id='8-fixture-authoritative-read';$f->eva[$id]=eva($id);
$r=$s->sync($f,false);
$links=get_option(Maruderm_Eva_Order_Synchronizer::LINKS);
$state=get_option($stateKey);
$GLOBALS['fixture_stale_option_cache']=[$stateKey=>[],Maruderm_Eva_Order_Synchronizer::LINKS=>[]];
$GLOBALS['fixture_cache_deletions']=[];
$r=$s->sync($f,false);
check(count($f->writes)===1 && $GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::LINKS]===$links,
    'Stale object-cache state and links cannot hide authoritative existing link or provoke duplicate');
foreach([$stateKey,Maruderm_Eva_Order_Synchronizer::LINKS,'alloptions','notoptions'] as $key){
    check(in_array([$key,'options'],$GLOBALS['fixture_cache_deletions'],true),'Only relevant option cache keys invalidated after fenced saves');
}
unset($GLOBALS['fixture_stale_option_cache']);
foreach(['fixture_engine'=>'MyISAM','fixture_autocommit'=>'0','fixture_in_transaction'=>'1','fixture_unique'=>'0'] as $key=>$value){
    [$f,$s]=fresh();
    $f->eva['8-fixture-storage-unsupported']=eva('8-fixture-storage-unsupported');
    $GLOBALS[$key]=$value;
    try{$s->sync($f,false);check(false,'Unsupported storage must block');}
    catch(RuntimeException $e){check($f->writes===[] && $f->evaDetailReads===[],'Unsupported storage configuration fails before work');}
    unset($GLOBALS[$key]);
}
[$f,$s]=fresh();
$GLOBALS['fixture_in_transaction']=null;
try{$s->sync($f,false);check(false,'Unknown transaction status must block');}
catch(RuntimeException $e){check($f->writes===[] && $f->evaDetailReads===[],'Unknown transaction status cannot prove durable intent');}
unset($GLOBALS['fixture_in_transaction']);
[$f,$s]=fresh();
$id='8-fixture-db-clock';$f->eva[$id]=eva($id);
$f->beforeWrite=function()use($lockKey){$GLOBALS['fixture_db_time']=get_option($lockKey)['expires'];};
try{$s->sync($f,false);check(false,'DB clock expiry must stop');}
catch(RuntimeException $e){check($f->writes===[] && isset(get_option($stateKey)['creation_reviews'][$id]),'DB clock expiry blocks HTTP dispatch and preserves prior intent');}
unset($GLOBALS['fixture_db_time']);
[$f,$s]=fresh();
$id='8-fixture-fenced-failure';$f->eva[$id]=eva($id);
$GLOBALS['fixture_fail_review_write']=true;
try{$s->sync($f,false);check(false,'Fenced intent SQL failure must stop');}
catch(RuntimeException $e){check($f->writes===[] && empty(get_option($stateKey)['creation_reviews']),'Atomic statement error leaves prior durable queue, no intent or POST');}
unset($GLOBALS['fixture_fail_review_write']);
$s->sync($f,false);
check(count($f->writes)===1,'Safe retry after failed intent SQL creates once');


// DB-clock expiry is evaluated in the atomic stale-takeover DELETE, not by the
// caller's wall clock. Release of this runner's own token remains separate.
[$f,$s]=fresh();
$id='8-fixture-fast-php-clock';$f->eva[$id]=eva($id);
$old=['owner'=>'db-still-active','expires'=>time()-5];
$GLOBALS['options'][$lockKey]=$old;
$GLOBALS['fixture_db_time']=time()-60;
try{$s->sync($f,false);check(false,'PHP clock ahead cannot steal active DB lease');}
catch(RuntimeException $e){check(get_option($lockKey)===$old && $f->writes===[] && $f->evaDetailReads===[],'Fast PHP clock: authoritative DB clock protects current owner');}
unset($GLOBALS['fixture_db_time']);
[$f,$s]=fresh();
$id='8-fixture-slow-php-clock';$f->eva[$id]=eva($id);
$GLOBALS['options'][$lockKey]=['owner'=>'db-expired','expires'=>time()+30];
$GLOBALS['fixture_db_time']=time()+60;
$f->beforeWrite=function()use($lockKey){
    $lock=get_option($lockKey);
    check($lock['owner']!=='db-expired' && $lock['expires']===$GLOBALS['fixture_db_time']+240,'Successor lease expiry is derived from DB clock');
};
$r=$s->sync($f,false);
check(count($f->writes)===1 && get_option($lockKey)===false,'Slow PHP clock: expired DB lease taken over and own token released');
unset($GLOBALS['fixture_db_time']);
[$f,$s]=fresh();
$GLOBALS['options'][$lockKey]=['owner'=>'boundary','expires'=>time()];
$GLOBALS['fixture_db_time']=$GLOBALS['options'][$lockKey]['expires'];
$f->eva['8-fixture-db-boundary']=eva('8-fixture-db-boundary');
$s->sync($f,false);
check(count($f->writes)===1 && get_option($lockKey)===false,'Equality boundary: DB expiry is inclusive and successor is valid');
unset($GLOBALS['fixture_db_time']);

// Cron callback must return cleanly even when preflight/read/write/cleanup fail;
// the next callback in the same simulated hook runs, and no real client HTTP
// is permitted by the fixture. No state changes if lease was never acquired.
foreach(['fixture_engine'=>'MyISAM','fixture_autocommit'=>'0','fixture_in_transaction'=>null,'fixture_db_time'=>null] as $key=>$value){
    [$f,$s]=fresh();
    $GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::ENABLED]=true;
    $sentinel=['checked_at'=>'last-verified','creation_reviews'=>[]];
    $GLOBALS['options'][$stateKey]=$sentinel;
    $GLOBALS[$key]=$value;
    $GLOBALS['logs']=[];$GLOBALS['fixture_transport']=[];
    $s->run();$peerRan=true;
    check($peerRan && count($GLOBALS['logs'])===1 && $GLOBALS['logs'][0][0]==='error'
        && get_option($stateKey)===$sentinel && get_option($lockKey)===false && $GLOBALS['fixture_transport']===[],
        'Unsupported/unknown preflight is logged without disrupting peer hook or changing state');
    unset($GLOBALS[$key]);
}
[$f,$s]=fresh();
$GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::ENABLED]=true;
unset($GLOBALS['options'][Maruderm_Eva_Order_Synchronizer::SINCE]);
$GLOBALS['fixture_fail_state_write']=true;
$GLOBALS['fixture_fail_delete']=true;
$GLOBALS['logs']=[];$GLOBALS['fixture_transport']=[];
$s->run();$peerRan=true;
check($peerRan && count($GLOBALS['logs'])===3 && $GLOBALS['fixture_transport']===[],
    'Initial run error, state-report failure and cleanup failure are independently logged; peer hook continues');
unset($GLOBALS['fixture_fail_state_write'],$GLOBALS['fixture_fail_delete']);

echo "EVA order sync: {$checks} checks passed\n";
