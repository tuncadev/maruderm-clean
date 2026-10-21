<?php
/** Offline regression suite: no WordPress boot, credentials, or external requests. */
define('ABSPATH', __DIR__ . '/fixtures-no-environment/');
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-keycrm-box-tagger/class-box-policy.php';
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-keycrm-box-tagger/class-box-tagger.php';

$checks = 0;
function check(bool $ok, string $name): void {
    global $checks; ++$checks;
    if (! $ok) { throw new RuntimeException($name); }
}
function wc_get_logger() { return new class { public function __call($m, $a) {} }; }

$P = 'Maruderm_KeyCRM_Box_Policy';
$tube = [4.3, 4.3, 13.3];   // most common product
$long = [5, 5, 17.8];       // longer than the small box
$wide = [6.5, 6.5, 18.9];    // only 2 fit the big box (real product size)
$line = fn($dims, $qty = 1, $sku = 'X') => ['sku' => $sku, 'quantity' => $qty, 'dims' => $dims];

check($P::capacity($tube, $P::BOXES['small']) === 4, 'Four tubes fit the small box');
check($P::capacity($long, $P::BOXES['small']) === 0, 'Long item does not fit the small box');
check($P::capacity($wide, $P::BOXES['big']) === 2, 'Two wide items fit the big box');
check($P::choose([$line($tube)])['box'] === 'small', 'One tube: small');
check($P::choose([$line($tube, 2)])['box'] === 'small', 'Two tubes: small');
check($P::choose([$line($tube), $line([2.5, 2.5, 7.8])])['box'] === 'small', 'Two mixed items: small');
check($P::choose([$line($tube, 3)])['box'] === 'big', 'Owner rule: three units go in the big box');
check($P::choose([$line($tube), $line($tube), $line($tube)])['box'] === 'big', 'Three lines: big');
check($P::choose([$line($long)])['box'] === 'big', 'Item too long for small: big');
check($P::choose([$line($wide, 2)])['box'] === 'big', 'Two wide items: big');
check($P::choose([$line($wide, 3)])['box'] === 'manual', 'Over capacity: manual');
check($P::choose([$line($wide, 2), $line($tube, 10)])['box'] === 'manual', 'Mixed overfill: manual');
$r = $P::choose([$line(null, 1, '868-missing')]);
check($r['box'] === 'big' && $r['missing'] === ['868-missing'], 'Missing sizes: big and flagged');
check($P::choose([])['box'] === 'manual', 'Empty order: manual');
check($P::choose([$line($tube, 0)])['box'] === 'manual', 'Zero quantity: manual');

// Tagger against an in-memory KeyCRM.
function order(int $id, array $over = []): array {
    return array_replace_recursive(['id' => $id, 'source_id' => 9, 'status_id' => 1, 'tags' => [],
        'shipping' => ['delivery_service_id' => 1, 'tracking_code' => null],
        'products' => [['quantity' => 1, 'offer' => ['sku' => 'A', 'length' => 13.3, 'width' => 4.3, 'height' => 4.3]]]], $over);
}
$store = [
    1 => order(1),
    2 => order(2, ['products' => [['quantity' => 3, 'offer' => ['sku' => 'A', 'length' => 13.3, 'width' => 4.3, 'height' => 4.3]]]]),
    3 => order(3, ['shipping' => ['tracking_code' => '2045']]),          // already has a TTN
    4 => order(4, ['shipping' => ['delivery_service_id' => 2]]),          // Rozetka delivery
    5 => order(5, ['tags' => [['id' => 6]]]),                              // box already chosen
    6 => order(6, ['status_id' => 19]),                                    // cancelled
    7 => order(7, ['source_id' => 6]),                                     // B2B source excluded
];
$writes = [];
$crm = function (string $method, string $path) use (&$store, &$writes) {
    if ($method === 'GET' && str_starts_with($path, '/order?')) { return ['data' => array_values($store), 'last_page' => 1]; }
    preg_match('#^/order/(\d+)(?:/tag/(\d+))?#', $path, $m);
    if ($method === 'POST') { $writes[] = [(int) $m[1], (int) $m[2]]; $store[(int) $m[1]]['tags'][] = ['id' => (int) $m[2]]; return []; }
    return $store[(int) $m[1]];
};
$t = new Maruderm_KeyCRM_Box_Tagger();
$preview = $t->tag($crm, true);
check(array_column($preview['orders'], 'id') === [1, 2] && $writes === [], 'Preview lists only eligible orders and writes nothing');
$t->tag($crm, false);
check($writes === [[1, 5], [2, 6]], 'Small and big tags written');
$t->tag($crm, false);
check(count($writes) === 2, 'Idempotent: tagged orders are skipped');
$store[8] = order(8);
$crmRace = function (string $method, string $path) use (&$store, $crm) {
    if ($method === 'GET' && $path === '/order/8?include=products.offer,shipping,tags') { $store[8]['shipping']['tracking_code'] = '2045'; }
    return $crm($method, $path);
};
$report = $t->tag($crmRace, false);
check(count($writes) === 2 && array_column($report['orders'], 'action', 'id')[8] === 'skipped', 'TTN added meanwhile: no tag');

echo "KeyCRM box tagger: {$checks} checks passed\n";
