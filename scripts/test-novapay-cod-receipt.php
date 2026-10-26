<?php
/** Offline carrier evidence: no WordPress boot or real API. */
define('ABSPATH', __DIR__);
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-novapay-cod-receipt.php';
$checks = 0; $calls = []; $key = 'fixture'; $http = 200;
$document = ['Number' => '20451568750712', 'StatusCode' => '9', 'AfterpaymentOnGoodsCost' => 490];
$response = ['success' => true, 'data' => [$document]];
function check($ok, $message) { ++$GLOBALS['checks']; if (! $ok) { throw new RuntimeException($message); } }
function get_option($name, $default = '') { return $GLOBALS['key']; }
function wp_json_encode($v) { return json_encode($v); }
function is_wp_error($v) { return false; }
function wp_remote_post($url, $args) { $GLOBALS['calls'][] = [$url, json_decode($args['body'], true)]; return []; }
function wp_remote_retrieve_response_code($v) { return $GLOBALS['http']; }
function wp_remote_retrieve_body($v) { return json_encode($GLOBALS['response']); }
$shipping = ['tracking_code' => $document['Number'], 'delivery_service_id' => 1,
    'last_history' => ['tracking_code' => $document['Number'], 'shipping_status' => 'delivered']];
$received = fn($s = null, $total = 490) => Maruderm_NovaPay_COD_Receipt::received($s ?? $shipping, $total);
check($received(), 'Delivered payment control confirms exact total');
check($calls[0][1]['calledMethod'] === 'getStatusDocuments' && $calls[0][1]['modelName'] === 'TrackingDocument', 'Only carrier read method used');
check($calls[0][1]['methodProperties']['Documents'] === [['DocumentNumber' => $document['Number']]], 'Exact TTN requested');
foreach ([0, 489.99, 490.01] as $total) { check(! $received(null, $total), 'Mismatched total rejected'); }
foreach ([['AfterpaymentOnGoodsCost' => 0], ['AfterpaymentOnGoodsCost' => ''], ['Number' => '999'], ['StatusCode' => '8'], ['StatusCode' => '102']] as $over) {
    $response['data'] = [array_replace($document, $over)];
    check(! $received(), 'Unpaid, wrong shipment or returned shipment rejected');
}
$response['data'] = [$document]; $before = count($calls);
foreach (['cash_received', 'cash_recived'] as $status) {
    $s = $shipping; $s['last_history']['shipping_status'] = $status;
    check($received($s), 'Both cash-received spellings accepted');
}
check(count($calls) === $before, 'Explicit cash receipt needs no carrier lookup');
$s['last_history']['tracking_code'] = '999'; check(! $received($s), 'Stale history rejected');
$s = $shipping; $s['delivery_service_id'] = 2; check(! $received($s), 'Other carriers excluded');
$s['delivery_service_id'] = 1; $s['last_history']['shipping_status'] = 'cash_on_delivery';
check(! $received($s), 'Transfer pending is not received');
$key = ''; check(! $received(), 'Missing credentials fail closed'); $key = 'fixture';
foreach ([['success' => false, 'data' => [$document]], ['success' => true, 'data' => []], ['success' => true, 'data' => [$document, $document]], ['success' => true, 'data' => [$document], 'errors' => ['fixture']]] as $invalid) {
    $response = $invalid;
    try { $received(); check(false, 'Invalid response must throw'); } catch (RuntimeException $e) { check(str_contains($e->getMessage(), 'response invalid'), 'Invalid API response cannot confirm payment'); }
}
$response = ['success' => true, 'data' => [$document]]; $http = 503;
try { $received(); check(false, 'HTTP failure must throw'); } catch (RuntimeException $e) { check(str_contains($e->getMessage(), 'response invalid'), 'HTTP failure cannot confirm payment'); }
echo "PASS: $checks NovaPay carrier evidence checks\n";
