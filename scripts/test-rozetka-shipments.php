<?php
/** Offline shipment safety regressions; no credentials, WordPress boot or live carrier calls. */
define('ABSPATH', '/nonexistent-rozetka-fixture/');
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-keycrm-box-tagger/class-box-policy.php';
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-keycrm-box-tagger/class-box-tagger.php';
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-rozetka-shipments/class-policy.php';
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-rozetka-shipments/class-synchronizer.php';
$options = []; $checks = 0; $optionFail = false;
final class ConfirmationDatabaseFixture {
    public string $options = 'fixture_options';
    public array $reservations = [];
    public bool $fails = false;
    public function prepare($sql, ...$args): array { return [$sql, $args]; }
    public function query($prepared): int|false {
        [$sql, [$key, $value, $autoload]] = $prepared;
        check(str_starts_with($sql, 'INSERT IGNORE') && $value === '1' && $autoload === 'no',
            'Reservation acquires unique key without overwrite, and is not autoloaded');
        if ($this->fails) { return false; }
        if (isset($this->reservations[$key])) { return 0; }
        $this->reservations[$key] = true;
        return 1;
    }
}
$wpdb = new ConfirmationDatabaseFixture();
function get_option($key, $default = false) { global $options; return $options[$key] ?? $default; }
function update_option($key, $value, $autoload = false) { global $options, $optionFail; if ($optionFail) { return false; } $options[$key] = $value; return true; }
function check($ok, $name) { global $checks; ++$checks; if (! $ok) { throw new RuntimeException($name); } }
function blocked(callable $fn, string $name) { try { $fn(); } catch (RuntimeException $e) { check(true, $name); return; } throw new RuntimeException('Not blocked: ' . $name); }
function fixture(): array {
    return ['id' => 41, 'source_id' => 7, 'source_uuid' => '909923847', 'status_id' => 1,
        'created_at' => gmdate('c', time() - 3600), 'grand_total' => 1050, 'payment_status' => 'paid', 'tags' => [],
        'shipping' => ['delivery_service_id' => 4, 'tracking_code' => null],
        'payments' => [['id' => 186, 'amount' => 1050, 'status' => 'paid', 'actual_currency' => 'UAH', 'payment_method_id' => 11]],
        'products' => [
            ['sku' => 'A', 'quantity' => 1, 'offer' => ['sku' => 'A', 'weight' => 0.23, 'length' => 5, 'width' => 5, 'height' => 17.8]],
            ['sku' => 'B', 'quantity' => 1, 'offer' => ['sku' => 'B', 'weight' => 0.23, 'length' => 5.5, 'width' => 5.5, 'height' => 14.5]],
        ]];
}
function market(): array { return ['id' => 909923847, 'status' => 2, 'changed' => 'stable', 'ttn' => '', 'cost_with_discount' => 1050,
    'payment_type' => 'cash', 'payment_status' => 'Оплачено', 'total_quantity' => 2, 'delivery' => ['delivery_service_id' => 1, 'cost' => '0.00'],
    'purchases' => [['quantity' => 1, 'item' => ['article' => 'A']], ['quantity' => 1, 'item' => ['article' => 'B']]]]; }
function settings(): array { return ['sender' => ['type' => 'natural', 'city' => 'city', 'department' => 'branch', 'address' => 'address', 'name' => 'sender', 'phones' => ['phone'], 'carrier' => 1]]; }
function recipient(): array { return ['amount' => 1050, 'deliveryType' => 'W2W', 'departmentId' => 'branch', 'isReturnMoneyAllowed' => true]; }
$policy = Maruderm_Rozetka_Shipment_Policy::class;
$p = $policy::payload(fixture(), market(), settings(), recipient());
check($p['params'] === ['weight' => 0.46, 'length' => 25, 'width' => 17, 'height' => 9], 'Kilograms preserved and big box selected for long item');
check($p['has_paid'] && $p['cost'] === 0, 'Paid Apple Pay never creates COD');
check($p['payer'] === 'sender' && $p['carrier'] === 1 && $p['places'] === 1, 'Documented Marketplace contract');
// Order #46: Google Pay covers goods; Rozetka adds its delivery fee to the marketplace total.
$paidOrder = fixture(); $paidOrder['grand_total'] = 615;
$paidOrder['payments'][0]['amount'] = 615; $paidOrder['payments'][0]['payment_method_id'] = 14;
$paidMarket = market(); $paidMarket['cost_with_discount'] = '664.00';
$paidMarket['delivery']['cost'] = '49.00'; $paidMarket['payment_type'] = 'google_pay';
$paidRecipient = recipient(); $paidRecipient['amount'] = '615.00';
$p = $policy::payload($paidOrder, $paidMarket, settings(), $paidRecipient);
check($p['has_paid'] && $p['cost'] === 0 && $p['declared_insurance_cost'] === 615,
    'Paid Google Pay with separate delivery creates no COD and insures goods only');
foreach (['missing_delivery', 'invalid_delivery', 'negative_delivery', 'excess_delivery', 'wrong_total', 'wrong_recipient', 'wrong_payment'] as $mode) {
    $o = $paidOrder; $rz = $paidMarket; $r = $paidRecipient;
    if ($mode === 'missing_delivery') { unset($rz['delivery']['cost']); }
    if ($mode === 'invalid_delivery') { $rz['delivery']['cost'] = 'unknown'; }
    if ($mode === 'negative_delivery') { $rz['delivery']['cost'] = '-49.00'; }
    if ($mode === 'excess_delivery') { $rz['delivery']['cost'] = '665.00'; }
    if ($mode === 'wrong_total') { $rz['cost_with_discount'] = '665.00'; }
    if ($mode === 'wrong_recipient') { $r['amount'] = '664.00'; }
    if ($mode === 'wrong_payment') { $o['payments'][0]['amount'] = 664; }
    blocked(fn() => $policy::payload($o, $rz, settings(), $r), 'Paid delivery reconciliation ' . $mode);
}
$o = fixture(); $o['payment_status'] = 'not_paid'; $o['payments'][0]['status'] = 'not_paid'; $o['payments'][0]['payment_method_id'] = 13;
$rz = market(); $rz['payment_status'] = 'Не оплачено';
check($policy::payload($o, $rz, settings(), recipient())['cost'] === 1050, 'Explicit unpaid COD amount');
$rz['cost_with_discount'] = '1099.00'; $rz['delivery']['cost'] = '49.00';
check($policy::payload($o, $rz, settings(), recipient())['cost'] === 1050, 'COD collects goods without adding Rozetka delivery fee');
$rz['payment_status'] = null;
check($policy::payload($o, $rz, settings(), recipient())['cost'] === 1050, 'Observed cash-on-receipt null online payment status');
$rz['payment_type'] = 'card';
blocked(fn() => $policy::payload($o, $rz, settings(), recipient()), 'Unknown/unpaid card is not COD');
$rz = market(); $rz['purchases'][0]['item']['article'] = 'other';
blocked(fn() => $policy::payload(fixture(), $rz, settings(), recipient()), 'Same total/quantity but wrong SKU rejected');
blocked(fn() => $policy::payload($o, market(), settings(), recipient()), 'Marketplace already paid prevents double collection');
foreach (['source', 'identity', 'total', 'split', 'currency', 'weight', 'dims', 'oversize', 'quantity', 'small_tag', 'tag_conflict'] as $mode) {
    $o = fixture();
    if ($mode === 'source') { $o['source_id'] = 2; }
    if ($mode === 'identity') { $o['source_uuid'] = '99'; }
    if ($mode === 'total') { $o['grand_total'] = 1049; }
    if ($mode === 'split') { $o['payments'][] = $o['payments'][0]; }
    if ($mode === 'currency') { $o['payments'][0]['actual_currency'] = 'USD'; }
    if ($mode === 'weight') { $o['products'][0]['offer']['weight'] = 0; }
    if ($mode === 'dims') { $o['products'][0]['offer']['height'] = 0; }
    if ($mode === 'oversize') { $o['products'][0]['offer']['height'] = 50; }
    if ($mode === 'quantity') { $o['products'][0]['quantity'] = 1.5; }
    if ($mode === 'small_tag') { $o['tags'] = [['id' => 5]]; }
    if ($mode === 'tag_conflict') { $o['tags'] = [['id' => 5], ['id' => 6]]; }
    blocked(fn() => $policy::payload($o, market(), settings(), recipient()), $mode);
}
foreach (['max_weight' => 0.4, 'max_physical_weight' => 0.4, 'max_length' => 24, 'max_cost' => 1000, 'max_volume_weight' => 0.5] as $key => $v) {
    $r = recipient(); $r['departmentRestrictions'][$key] = $v;
    blocked(fn() => $policy::payload(fixture(), market(), settings(), $r), 'Carrier limit ' . $key);
}
foreach ([2, 3, 8, 9] as $source) { $o = fixture(); $o['source_id'] = $source; check(! $policy::eligible($o, time()), 'Other sources untouched'); }
foreach ([10, 12, 19] as $stage) { $o = fixture(); $o['status_id'] = $stage; check(! $policy::eligible($o, time()), 'Later/terminal stage untouched'); }
foreach ([3, 7] as $tag) { $o = fixture(); $o['tags'] = [['id' => $tag]]; check(! $policy::eligible($o, time()), 'Manager opt-out/manual tag'); }
$o = fixture(); $o['created_at'] = gmdate('c'); check(! $policy::eligible($o, time()), 'Ten-minute delay');

final class ShipmentFixture {
    public array $o; public array $rz; public array $created = []; public array $writes = [];
    public string $mode = ''; public int $reads = 0; public int $marketReads = 0;
    public ?Closure $beforeConfirm = null;
    public ?Closure $beforeCreate = null;
    public int $shipmentListReads = 0;
    public function __construct() {
        global $wpdb;
        $wpdb->reservations = [];
        $this->o = fixture(); $this->rz = market();
    }
    public function crm($method, $path, $body = null): array {
        if (str_contains($path, 'filter[')) { return ['data' => [$this->o], 'last_page' => 1]; }
        if ($method === 'PUT') {
            if ($body === ['status_id' => 2]) {
                $this->writes[] = $body;
                if ($this->beforeConfirm) { ($this->beforeConfirm)(); }
                if ($this->mode === 'confirmation_timeout') { throw new RuntimeException('timeout'); }
                $this->o['status_id'] = 2;
                return $this->o;
            }
            check(array_keys($body) === ['shipping'], 'Link never changes money, stage, products or stock');
            $this->writes[] = $body;
            if ($this->mode === 'link_failure') { throw new RuntimeException('network'); }
            $this->o['shipping'] = $body['shipping'];
            return $this->o;
        }
        ++$this->reads;
        if ($this->mode === 'cancel') { $this->o['status_id'] = 19; }
        if ($this->mode === 'changed') { $this->o['products'][0]['offer']['weight'] = 0.4; }
        return $this->o;
    }
    public function order($id, $expanded = false, $withConfirmation = false): array {
        ++$this->marketReads;
        if ($this->mode === 'market_cancel' && $this->marketReads > 1) { $this->rz['status'] = 45; }
        if ($this->mode === 'available_edge_removed' && $this->marketReads > 1) { $this->rz['status_available'] = []; }
        if (! $withConfirmation) { return array_diff_key($this->rz, ['status_available' => true]); }
        return $this->rz;
    }
    public function delivery($method, $path, $body = null): array {
        if ($method === 'POST') {
            $this->created[] = $body;
            if ($this->beforeCreate) { ($this->beforeCreate)(); }
            if ($this->mode !== 'lost_before_create') { $this->rz['ttn'] = 'RMP-test'; $this->rz['status'] = 80; }
            if (in_array($this->mode, ['lost_after_create', 'lost_before_create'])) { throw new RuntimeException('timeout'); }
            return ['order_id' => 909923847, 'ttn' => 'RMP-test'];
        }
        if ($path === '/delivery-rozetka/settings') { return settings(); }
        if (str_contains($path, 'get-user-info')) { return recipient(); }
        ++$this->shipmentListReads;
        if ($this->mode === 'cancel_during_preflight' && $this->shipmentListReads === 2) {
            $this->o['status_id'] = 19;
        }
        return ['models' => $this->rz['ttn'] ? [['order_id' => 909923847, 'ttn' => $this->rz['ttn']]] : [], '_meta' => ['totalCount' => $this->rz['ttn'] ? 1 : 0]];
    }
}
$sync = new Maruderm_Rozetka_Shipments();
$c = new ShipmentFixture(); $options = [];
check($sync->sync($c)['orders'][0]['action'] === 'would_create', 'Read-only preview');
check(! $c->created && ! $c->writes && ! $options, 'Preview does not persist attempts or write');
check($sync->sync($c, false)['orders'][0]['action'] === 'created', 'Create, marketplace verify, link and CRM verify');
check(count($c->created) === 1 && count($c->writes) === 1, 'Exactly one create and link');
check($sync->sync($c, false)['orders'][0]['action'] === 'matched' && count($c->created) === 1, 'Replay is idempotent');
foreach (['cancel', 'changed', 'market_cancel'] as $mode) {
    $c = new ShipmentFixture(); $c->mode = $mode; $options = [];
    check($sync->sync($c, false)['orders'][0]['action'] === 'review' && ! $c->created, 'Concurrent change ' . $mode);
}
foreach (['lost_before_create', 'lost_after_create', 'link_failure'] as $mode) {
    $c = new ShipmentFixture(); $c->mode = $mode; $options = [];
    check($sync->sync($c, false)['orders'][0]['action'] === 'review', 'Failure recorded ' . $mode);
    $c->mode = '';
    $r = $sync->sync($c, false);
    check(count($c->created) === 1, 'Never repeat uncertain create ' . $mode);
    check($r['orders'][0]['action'] === ($mode === 'lost_before_create' ? 'review' : 'linked'), 'GET recovery ' . $mode);
}
$c = new ShipmentFixture(); $options = []; $c->rz['ttn'] = 'RMP-existing'; $c->rz['status'] = 80;
check($sync->sync($c, false)['orders'][0]['action'] === 'linked' && ! $c->created, 'Existing marketplace shipment adopted without create');
$c = new ShipmentFixture(); $options = []; $c->o['shipping']['tracking_code'] = 'manual';
check($sync->sync($c, false)['orders'][0]['action'] === 'review' && ! $c->created, 'Never overwrite manual tracking');
$c = new ShipmentFixture(); $options = []; $optionFail = true;
check($sync->sync($c, false)['orders'][0]['action'] === 'review' && ! $c->created, 'A failed durable attempt write prevents carrier creation');
$optionFail = false;
$c = new ShipmentFixture(); $options = [];
$c->beforeCreate = function () use ($sync, $c) {
    global $options;
    unset($options[Maruderm_Rozetka_Shipments::STATE]);
    check($sync->sync($c, false)['orders'][0]['action'] === 'review' && count($c->created) === 1,
        'A second worker with empty shipment list and no audit state cannot repeat the carrier POST');
};
check($sync->sync($c, false)['orders'][0]['action'] === 'created' && count($c->created) === 1,
    'Exactly one carrier POST across overlapping workers');

// Activation config and marketplace stage are independent from existing shipment processing.
function confirmationFixture(): ShipmentFixture {
    $c = new ShipmentFixture();
    $c->o['payment_status'] = 'not_paid';
    $c->o['payments'][0]['status'] = 'not_paid';
    $c->o['payments'][0]['payment_method_id'] = 13;
    $c->rz['status'] = 26;
    $c->rz['status_available'] = [['parent_id' => 26, 'child_id' => 2, 'id' => 250]];
    $c->rz['payment_status'] = null;
    return $c;
}
function confirmationOptions(): array {
    global $wpdb;
    $wpdb->reservations = [];
    return [Maruderm_Rozetka_Shipments::CONFIRM_ENABLED => '1',
        Maruderm_Rozetka_Shipments::CONFIRM_CUTOFF => (string) (time() - 7200)];
}
$c = confirmationFixture(); $options = [];
check($sync->sync($c, false)['orders'][0]['action'] === 'review' && ! $c->writes && ! $c->created,
    'Default off prevents auto-confirm');
foreach (['not-a-timestamp', '0', (string) (time() + 3600), (string) (time() - 1200)] as $badCutoff) {
    $c = confirmationFixture(); $options = confirmationOptions();
    $options[Maruderm_Rozetka_Shipments::CONFIRM_CUTOFF] = $badCutoff;
    check($sync->sync($c, false)['orders'][0]['action'] !== 'confirmation_queued' && ! $c->writes && ! $c->created,
        'Bad activation cutoff or old order never confirms ' . $badCutoff);
}
$c = confirmationFixture(); $options = confirmationOptions(); $before = $options;
check($sync->sync($c)['orders'][0]['action'] === 'would_confirm' && $options === $before && ! $c->writes && ! $c->created,
    'Preview of confirm does not mutate options or either system');
$payment = $c->o['payments'];
check($sync->sync($c, false)['orders'][0]['action'] === 'confirmation_queued'
    && $c->writes === [['status_id' => 2]] && $c->o['payments'] === $payment && ! $c->created,
    'Confirmed COD writes only status, never payment or shipment');
check($sync->sync($c, false)['orders'][0]['action'] === 'review' && ! $c->created && count($c->writes) === 1,
    'Status 26 after successful CRM write never creates a TTN or repeats confirmation');
$c->rz['status'] = 2;
check($sync->sync($c, false)['orders'][0]['action'] === 'created' && count($c->created) === 1
    && $c->created[0]['has_paid'] === false && $c->created[0]['cost'] === 1050 && $c->o['payments'] === $payment,
    'Only a later real marketplace status 2 ships and collects unchanged COD');
check($sync->sync($c, false)['orders'][0]['action'] === 'matched' && count($c->created) === 1,
    'Rerun after shipping is idempotent');

foreach (['cancel', 'changed', 'market_cancel', 'cancel_during_preflight', 'available_edge_removed', 'confirmation_timeout'] as $mode) {
    $c = confirmationFixture(); $c->mode = $mode; $options = confirmationOptions();
    check($sync->sync($c, false)['orders'][0]['action'] === 'review' && ! $c->created
        && count($c->writes) === ($mode === 'confirmation_timeout' ? 1 : 0),
        'Pre-write race or network failure fails closed ' . $mode);
    if ($mode === 'confirmation_timeout') {
        $c->mode = '';
        check($sync->sync($c, false)['orders'][0]['action'] === 'review' && count($c->writes) === 1 && ! $c->created,
            'Uncertain status write is not automatically replayed');
    }
}
$c = confirmationFixture(); $options = confirmationOptions(); $optionFail = true;
check($sync->sync($c, false)['orders'][0]['action'] === 'review' && ! $c->writes && ! $c->created,
    'Failed durable guard prevents the status write');
$optionFail = false;
$c = confirmationFixture(); $options = confirmationOptions(); $wpdb->fails = true;
check($sync->sync($c, false)['orders'][0]['action'] === 'review' && ! $c->writes,
    'Failed atomic reservation prevents a status write');
$wpdb->fails = false;
$c = confirmationFixture(); $options = confirmationOptions();
$c->beforeConfirm = function () use ($sync, $c) {
    global $options;
    // Simulate an overlapping runner holding stale state while the first PUT is in flight.
    unset($options[Maruderm_Rozetka_Shipments::STATE]);
    check($sync->sync($c, false)['orders'][0]['action'] === 'review' && count($c->writes) === 1 && ! $c->created,
        'An overlapping runner without audit state cannot repeat the reserved status write');
};
check($sync->sync($c, false)['orders'][0]['action'] === 'confirmation_queued' && count($c->writes) === 1,
    'Exactly one status PUT across overlapping runs');

foreach ([['apple_pay', 11, true], ['google_pay', 14, true], ['card', 2, true], ['card', 10, true],
    ['card', 12, true], ['card', 11, false], ['card', 9, false], ['apple_pay', 14, false],
    ['no_cash', 3, false], ['no_cash', 11, false], ['money_transfer', 16, false], ['cash', 13, false],
    ['credit', 2, false], ['part_pay', 2, false], ['unknown', 14, false]] as [$type, $method, $allow]) {
    $c = confirmationFixture(); $c->o['payment_status'] = 'paid'; $c->o['payments'][0]['status'] = 'paid';
    $c->rz['payment_status'] = 'Оплачено'; $c->rz['payment_type'] = $type;
    $c->o['payments'][0]['payment_method_id'] = $method;
    $options = confirmationOptions();
    check($sync->sync($c, false)['orders'][0]['action'] === ($allow ? 'confirmation_queued' : 'review')
        && count($c->writes) === (int) $allow && ! $c->created, 'Paid method allowlist ' . $type);
    if ($allow) {
        $c->rz['status'] = 2;
        check($sync->sync($c, false)['orders'][0]['action'] === 'created'
            && $c->created[0]['has_paid'] === true && $c->created[0]['cost'] === 0, 'Online shipment is not COD ' . $type);
    }
}
foreach (['unpaid_online', 'partial', 'opt_out', 'other_source', 'wrong_service', 'already_tracked', 'unknown_stage', 'bank_alias', 'ambiguous_summary', 'malformed_amount', 'expense', 'missing_changed', 'missing_available', 'wrong_edge', 'edge_id_not_child'] as $mode) {
    $c = confirmationFixture(); $options = confirmationOptions();
    if ($mode === 'unpaid_online') { $c->rz['payment_type'] = 'google_pay'; }
    if ($mode === 'partial') { $c->o['payments'][0]['amount'] = 10; }
    if ($mode === 'opt_out') { $c->o['tags'][] = ['id' => 3]; }
    if ($mode === 'other_source') { $c->o['source_id'] = 8; }
    if ($mode === 'wrong_service') { $c->o['shipping']['delivery_service_id'] = 1; }
    if ($mode === 'already_tracked') { $c->o['shipping']['tracking_code'] = 'manual'; }
    if ($mode === 'unknown_stage') { $c->rz['status'] = 1; }
    if ($mode === 'bank_alias') { $c->o['payments'][0]['payment_method_id'] = 16; }
    if ($mode === 'ambiguous_summary') { $c->o['payment_status'] = 'part_paid'; }
    if ($mode === 'malformed_amount') { $c->o['payments'][0]['amount'] = '1050 CHF'; }
    if ($mode === 'expense') { $c->o['payments'][0]['is_expense'] = true; }
    if ($mode === 'missing_changed') { unset($c->rz['changed']); }
    if ($mode === 'missing_available') { unset($c->rz['status_available']); }
    if ($mode === 'wrong_edge') { $c->rz['status_available'] = [['parent_id' => 2, 'child_id' => 26]]; }
    if ($mode === 'edge_id_not_child') { $c->rz['status_available'] = [['parent_id' => 26, 'child_id' => 3, 'id' => 2]]; }
    $sync->sync($c, false);
    check(! $c->writes && ! $c->created, 'Ineligible confirmation does not write ' . $mode);
}

// The shared HTTP client must not replay shipment POSTs, even on a failed envelope or expired auth.
putenv('ROZETKA_API_BASE_URL=https://api-seller.rozetka.com.ua');
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-rozetka-status-sync/class-client.php';
$httpCalls = []; $httpCode = 503;
function get_transient($key) { return $key === 'maruderm_rozetka_status_token' ? 'fixture' : false; }
function wp_remote_request($url, $args) { global $httpCalls, $httpCode; $httpCalls[] = $args['method']; return ['code' => $httpCode, 'body' => '{"success":false}']; }
function is_wp_error($r) { return false; }
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_body($r) { return $r['body']; }
function wp_json_encode($r) { return json_encode($r); }
foreach ([503, 401, 200] as $httpCode) {
    $httpCalls = [];
    blocked(fn() => (new Maruderm_Rozetka_Status_Client())->delivery('POST', '/delivery-rozetka/create-order-ttn', []), 'POST failure ' . $httpCode);
    check(count($httpCalls) === 1, 'POST never retried on ' . $httpCode);
}
$httpCalls = [];
try { (new Maruderm_Rozetka_Status_Client())->delivery('DELETE', '/delivery-rozetka/settings'); } catch (InvalidArgumentException $e) { check(! $httpCalls, 'Other marketplace writes refused'); }
echo "PASS: $checks Rozetka shipment safety checks\n";
