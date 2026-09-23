<?php
/** Offline regression suite: no WordPress boot, credentials, or external requests. */
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-rozetka-status-sync/class-policy.php';
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-rozetka-status-sync/class-synchronizer.php';
$checks = 0;
function check(bool $ok, string $name): void {
    global $checks; ++$checks;
    if (! $ok) { throw new RuntimeException($name); }
}
function crm(int $status = 8): array {
    return ['id' => 20, 'source_id' => 7, 'source_uuid' => '906635623', 'status_id' => $status];
}
function rz(int $status = 6): array {
    return ['id' => 906635623, 'status' => $status, 'status_group' => Maruderm_Rozetka_Status_Policy::dictionary()[$status]['group'] ?? 1, 'changed' => '2026-09-22 16:36:57'];
}
$dict = Maruderm_Rozetka_Status_Policy::dictionary();
check(count($dict) === 86, 'All 86 audited statuses are classified');
foreach ($dict as $id => $entry) {
    check($entry['name_uk'] !== '', 'Ukrainian label present');
    $d = Maruderm_Rozetka_Status_Policy::decide(crm(), rz($id));
    check(in_array($d['action'], ['sync', 'review', 'keycrm_owned'], true), 'Every status has an explicit outcome');
    if (! $entry['active']) { check($d['action'] === 'review', 'Disabled statuses never write'); }
}
foreach ([3,4,5,58,59,60,63,64,65,66,67,73,76,81,82] as $id) {
    check(Maruderm_Rozetka_Status_Policy::decide(crm(), rz($id))['target'] === 10, 'Delivery maps to 10');
}
check(Maruderm_Rozetka_Status_Policy::decide(crm(), rz(6))['target'] === 12, 'Order20 completion regression');
foreach ([11,12,13,16,17,18,20,24,25,28,29,30,31,33,37,38,40,42,43,45,49,50,51,75,77] as $id) {
    check(Maruderm_Rozetka_Status_Policy::decide(crm(), rz($id))['target'] === 19, 'Explicit cancellation maps to 19');
}
foreach ([15,19,46,56,57,62,68,69,71,72,78,83,84,85,86,87,88,89,90,91,92] as $id) {
    check(Maruderm_Rozetka_Status_Policy::decide(crm(), rz($id))['action'] === 'review', 'Exceptions never auto-close or refund');
}
foreach ([1,2,7,26,27,47,48,52,53,54,55,61,70,74,79,80] as $id) {
    check(Maruderm_Rozetka_Status_Policy::decide(crm(), rz($id))['action'] === 'keycrm_owned', 'Early processing remains CRM-owned');
}
check(Maruderm_Rozetka_Status_Policy::decide(crm(12), rz())['action'] === 'matched', 'Idempotent completion');
check(Maruderm_Rozetka_Status_Policy::decide(crm(19), rz())['action'] === 'review', 'Canceled CRM cannot be reopened');
check(Maruderm_Rozetka_Status_Policy::decide(crm(12), rz(11))['action'] === 'review', 'Completed CRM cannot be canceled automatically');
check(Maruderm_Rozetka_Status_Policy::decide(crm(999), rz())['action'] === 'review', 'Unknown CRM stage');
check(Maruderm_Rozetka_Status_Policy::decide(crm(), rz(999))['action'] === 'review', 'New Rozetka ID fails closed');
$wrong = rz(); $wrong['status_group'] = 3;
check(Maruderm_Rozetka_Status_Policy::decide(crm(), $wrong)['action'] === 'review', 'Dictionary mismatch');
$wrong = crm(); $wrong['source_id'] = 2;
check(isset(Maruderm_Rozetka_Status_Policy::decide($wrong, rz())['identity_error']), 'Website identity isolated');
$wrong = rz(); $wrong['id']++;
check(isset(Maruderm_Rozetka_Status_Policy::decide(crm(), $wrong)['identity_error']), 'Order UUID checked');

final class FixtureClient {
    public array $remote;
    public array $market;
    public array $writes = [];
    public int $reads = 0;
    public int $marketReads = 0;
    public string $mode = '';
    public function __construct() { $this->remote = crm(); $this->market = rz(); }
    public function crm(string $method, string $path, ?array $body = null): array {
        if (str_contains($path, '?filter')) {
            return ['data' => [$this->remote], 'last_page' => 3];
        }
        if ($method === 'PUT') {
            check(array_keys($body) === ['status_id'], 'No payment, shipment, product or stock writes');
            $this->writes[] = $body;
            if ($this->mode === 'write_fail') { throw new RuntimeException('API HTTP 503', 503); }
            if ($this->mode !== 'readback_fail') { $this->remote['status_id'] = $body['status_id']; }
            return $this->remote;
        }
        ++$this->reads;
        if ($this->mode === 'read_fail') { throw new RuntimeException('API HTTP 429', 429); }
        if ($this->mode === 'concurrent') { $this->remote['status_id'] = 19; }
        if ($this->mode === 'identity') { $this->remote['source_id'] = 3; }
        return $this->remote;
    }
    public function order(string $id): array {
        ++$this->marketReads;
        if ($this->mode === 'market_fail') { throw new RuntimeException('API HTTP 401', 401); }
        if ($this->mode === 'market_change' && $this->marketReads > 1) { return rz(12); }
        return $this->market;
    }
}
$sync = new Maruderm_Rozetka_Status_Synchronizer();
$c = new FixtureClient(); $r = $sync->reconcile($c);
check($r['orders'][0]['target'] === 12 && $c->writes === [], 'Preview is read-only');
check($r['next_page'] === 2, 'Pagination advances');
check($sync->reconcile($c, true, 3)['next_page'] === 1, 'Full scan cycles to first page');
$r = $sync->reconcile($c, false);
check($r['orders'][0]['action'] === 'updated' && count($c->writes) === 1, 'Status updated and read back');
$r = $sync->reconcile($c, false);
check($r['orders'][0]['action'] === 'matched' && count($c->writes) === 1, 'Repeat produces no write');
foreach (['read_fail','concurrent','identity','market_fail','market_change'] as $mode) {
    $c = new FixtureClient(); $c->mode = $mode; $r = $sync->reconcile($c, false);
    check($c->writes === [] && $r['orders'][0]['action'] === 'error', 'Failure or race preserves order: ' . $mode);
}
foreach (['write_fail','readback_fail'] as $mode) {
    $c = new FixtureClient(); $c->mode = $mode; $r = $sync->reconcile($c, false);
    check(count($c->writes) === 1 && $r['orders'][0]['action'] === 'error', 'No blind write retry: ' . $mode);
}
$c = new FixtureClient(); $c->remote['source_id'] = 2; $r = $sync->reconcile($c, false);
check($c->marketReads === 0 && $c->writes === [], 'Reject incorrect list source before any marketplace request');

// Transport: expired HTTP-200 sessions, missing credentials, no redirect or write retries.
define('ABSPATH', __DIR__ . '/fixtures-no-environment/');
define('HOUR_IN_SECONDS', 3600);
function get_option($name, $default = false) {
    if ($name === 'maruderm_rozetka_status_sync_enabled') { return true; }
    return ['api_key' => 'fixture'];
}
function absint($value) { return abs((int) $value); }
function get_transient($name) { return $name === 'maruderm_rozetka_status_backoff' ? ($GLOBALS['backoff'] ?? false) : ''; }
function set_transient($name, $value, $ttl) {
    if ($name === 'maruderm_rozetka_status_backoff') {
        check($ttl === 730, 'Honor Retry-After beyond the next cron run'); $GLOBALS['backoff'] = true;
    } else { check($ttl === 43200, 'Bounded auth cache'); }
}
function wp_json_encode($data) { return json_encode($data); }
function is_wp_error($data) { return false; }
function wp_remote_retrieve_response_code($data) { return $data['code']; }
function wp_remote_retrieve_body($data) { return json_encode($data['data']); }
function wp_remote_retrieve_header($data, $name) { return '730'; }
function wp_remote_request($url, $args) {
    $GLOBALS['http_calls'][] = [$url, $args];
    (new ReflectionProperty(Maruderm_Rozetka_Status_Client::class, 'last_request'))->setValue($GLOBALS['http_client'], 0);
    check($args['redirection'] === 0, 'Credentials never follow redirects');
    if ($args['method'] === 'POST') {
        check(str_ends_with($url, '/sites'), 'Only login may POST to Rozetka');
        check(json_decode($args['body'], true)['password'] === base64_encode('fixture-password'), 'Password encoded once');
    }
    return array_shift($GLOBALS['http_responses']);
}
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-rozetka-status-sync/class-client.php';
putenv('ROZETKA_API_BASE_URL=https://api-seller.rozetka.com.ua');
putenv('ROZETKA_API_ACCESS_TOKEN=expired-fixture');
putenv('ROZETKA_SYNC_USERNAME=fixture-user');
putenv('ROZETKA_SYNC_PASSWORD=fixture-password');
$http_client = new Maruderm_Rozetka_Status_Client(); $http_calls = [];
$http_responses = [
    ['code' => 200, 'data' => ['success' => false]],
    ['code' => 200, 'data' => ['content' => ['access_token' => 'refreshed-fixture']]],
    ['code' => 200, 'data' => ['success' => true, 'content' => rz()]],
];
check($http_client->order('906635623')['status'] === 6 && count($http_calls) === 3, 'HTTP200 expired session refreshed once');
$http_responses = [['code' => 429, 'data' => []]]; $http_calls = [];
try { $http_client->order('906635623'); check(false, '429 must stop'); }
catch (RuntimeException $e) { check($e->getCode() === 429 && count($http_calls) === 1, '429 stops without immediate retry'); }
try { $http_client->order('906635623'); check(false, 'Backoff must prevent subsequent requests'); }
catch (RuntimeException $e) { check($e->getCode() === 429 && count($http_calls) === 1, 'Persisted backoff prevents another runner requesting early'); }
$backoff = false;
$http_responses = [['code' => 503, 'data' => []]]; $http_calls = [];
try { $http_client->crm('PUT', '/order/20', ['status_id' => 12]); check(false, 'Write failure must stop'); }
catch (RuntimeException $e) { check($e->getCode() === 503 && count($http_calls) === 1, 'Ambiguous write never retried'); }
putenv('ROZETKA_API_BASE_URL=https://unexpected.example');
try { $http_client->order('906635623'); check(false, 'Untrusted host must stop'); }
catch (RuntimeException $e) { check(str_contains($e->getMessage(), 'адреса'), 'Untrusted credential destination rejected'); }
require_once __DIR__ . '/../wp-content/mu-plugins/maruderm-transactional-emails/class-keycrm-ttn-status-synchronizer.php';
$carrier = new Maruderm_KeyCRM_TTN_Status_Synchronizer();
$targetMethod = new ReflectionMethod($carrier, 'target_status'); $targetMethod->setAccessible(true);
$tracked = crm(); $tracked['shipping'] = ['tracking_code' => 'fixture', 'shipping_status' => 'delivered'];
check($targetMethod->invoke($carrier, $tracked) === null, 'Carrier reconciler yields Rozetka to its own policy');
$tracked['source_id'] = 3;
check($targetMethod->invoke($carrier, $tracked) === 12, 'Prom carrier reconciliation remains active');
$tracked['source_id'] = 2;
check($targetMethod->invoke($carrier, $tracked) === 12, 'Website carrier reconciliation remains active');
echo "PASS: $checks Rozetka status checks\n";
