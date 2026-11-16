<?php
/** Offline security checks: no WordPress bootstrap, customer records or provider calls. */

define('ABSPATH', __DIR__ . '/nonexistent-wordpress/');
define('DB_NAME', 'wholesale_fixture');
final class WP_Error {
    public function __construct(public string $code, public string $message, public array $data) {}
}
final class WP_REST_Server {}
final class WP_REST_Request {
    public function __construct(private string $route = '', private mixed $json = null) {}
    public function get_route(): string { return $this->route; }
    public function get_json_params(): mixed { return $this->json; }
}
final class WP_REST_Response {
    public array $headers = [];
    public function header(string $name, string $value): void { $this->headers[$name] = $value; }
}
final class WholesaleFixture {
    public static int $user = 0;
    public static array $meta = [];
    public static array $routes = [];
    public static array $filters = [];
    public static bool $nonce = false;
    public static bool $conflict = false;
    public static int $count = 0;
    public static int $revision = 0;
    public static ?Closure $beforeInsert = null;
}
final class wpdb {
    public string $usermeta = 'fixture_usermeta';
    public static array $locks = [];
    public bool $failAcquire = false;
    public function prepare(string $query, string $name): string { return str_replace('%s', "'" . $name . "'", $query); }
    public function get_var(string $query): string {
        preg_match("/'([^']+)'/", $query, $matches); $name = $matches[1];
        if (str_contains($query, 'RELEASE_LOCK')) {
            unset(self::$locks[$name]); return '1';
        }
        if ($this->failAcquire || isset(self::$locks[$name])) { return '0'; }
        self::$locks[$name] = spl_object_id($this); return '1';
    }
}
function get_current_user_id(): int { return WholesaleFixture::$user; }
function get_userdata(int $id): object|false { return $id > 0 && $id <= 20 ? (object) ['ID' => $id] : false; }
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function get_user_meta(int $id, string $key, bool $single): array { return WholesaleFixture::$meta[$id][$key] ?? []; }
function wp_cache_delete(int $id, string $group): void {}
function wp_slash(mixed $value): mixed { return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value); }
function wp_unslash(mixed $value): mixed { return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
function add_user_meta(int $id, string $key, array $value, bool $unique): bool {
    if (WholesaleFixture::$beforeInsert) {
        $callback = WholesaleFixture::$beforeInsert; WholesaleFixture::$beforeInsert = null; $callback();
    }
    if (isset(WholesaleFixture::$meta[$id][$key])) { return false; }
    WholesaleFixture::$meta[$id][$key] = [wp_unslash($value)]; return true;
}
function update_user_meta(int $id, string $key, array $value, array $before): bool {
    if (WholesaleFixture::$conflict || (WholesaleFixture::$meta[$id][$key] ?? []) !== [$before]) { return false; }
    WholesaleFixture::$meta[$id][$key] = [wp_unslash($value)]; return true;
}
function wp_generate_uuid4(): string { return 'fixture-revision-' . ++WholesaleFixture::$revision; }
function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
function esc_url_raw(string $value, array $protocols): string { return preg_match('#^https?://#', $value) ? $value : ''; }
function wp_http_validate_url(string $value): string|false { return filter_var($value, FILTER_VALIDATE_URL); }
function current_user_can(string $cap): bool { return user_can(get_current_user_id(), $cap); }
function user_can(int $id, string $cap): bool { return $id === 10 && $cap === 'maruderm_review_wholesale'; }
function add_action(string $hook, mixed $callback, int $priority = 10, int $args = 1): void {}
function add_filter(string $hook, mixed $callback, int $priority = 10, int $args = 1): void { WholesaleFixture::$filters[$hook] = $callback; }
function register_rest_route(string $namespace, string $route, array $handlers): void { WholesaleFixture::$routes[$namespace . $route] = $handlers; }
function check_admin_referer(string $action): void { if (! WholesaleFixture::$nonce) { throw new RuntimeException('nonce denied'); } }
function wp_die(string $message, string $title, array $args): never { throw new RuntimeException('denied ' . $args['response']); }
function get_user_locale(): string { return 'uk'; }
function esc_html(string $value): string { return htmlspecialchars($value); }
function absint(mixed $value): int { return abs((int) $value); }
function sanitize_key(string $value): string { return preg_replace('/[^a-z0-9_-]/', '', strtolower($value)); }
function check(bool $value, string $message): void {
    if (! $value) { throw new RuntimeException($message); }
    WholesaleFixture::$count++;
}
function errorIs(mixed $value, string $code): bool { return $value instanceof WP_Error && $value->code === $code; }

$wpdb = new wpdb();
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale.php';

$lock = new Maruderm\Wholesale\UserLock($wpdb, DB_NAME);
$store = new Maruderm\Wholesale\ApplicationStore($lock);
$access = new Maruderm\Wholesale\AccessPolicy($store);
$rest = new Maruderm\Wholesale\RestController($store, $access);
$admin = new Maruderm\Wholesale\AdminController($store, $access);
$server = new WP_REST_Server();
$request = new WP_REST_Request('/maruderm-wholesale/v1/quotes/12');
$business = ['company' => "LLC O'Name \\ Company", 'contactName' => 'Ірина', 'phone' => '+380501234567'];

check(errorIs($access->approved(), 'wholesale_login_required'), 'Guests denied');
check(errorIs($rest->read(), 'wholesale_login_required'), 'Guest application read denied');
check(errorIs($rest->submit(new WP_REST_Request('', $business)), 'wholesale_login_required'), 'Guest submission denied');
check(errorIs($access->guardPrivateRoutes(null, $server, $request), 'wholesale_login_required'), 'Guest quote denied');
check($access->guardPrivateRoutes('retail', $server, new WP_REST_Request('/maruderm/v1/account')) === 'retail', 'Retail routes unchanged');
check($access->mapCapability(['read'], 'read', 1, []) === ['read'], 'Retail capabilities unchanged');
check($access->mapCapability([], Maruderm\Wholesale\AccessPolicy::REVIEW, 10, []) === ['manage_woocommerce'], 'Review maps to existing staff authority');

WholesaleFixture::$user = 1;
check($rest->read()['status'] === 'not_applied', 'Existing users start without wholesale access');
check(errorIs($access->approved(), 'wholesale_approval_required'), 'Retail customer denied wholesale');
check(errorIs($rest->submit(new WP_REST_Request('', $business + ['status' => 'approved'])), 'wholesale_invalid_fields'), 'Cannot self approve');
check(errorIs($rest->submit(new WP_REST_Request('', $business + ['userId' => 2])), 'wholesale_invalid_fields'), 'Cannot target another account');
check(errorIs($rest->submit(new WP_REST_Request('', ['company' => []])), 'wholesale_invalid_fields'), 'Reject array fields');
check(errorIs($rest->submit(new WP_REST_Request('', ['company' => 'Name'])), 'wholesale_required_fields'), 'Required business fields enforced');
check(errorIs($rest->submit(new WP_REST_Request('', ['x'])), 'wholesale_json_object_required'), 'Reject JSON lists');
check(errorIs($rest->submit(new WP_REST_Request('', $business + ['website' => 'javascript:alert(1)'])), 'wholesale_invalid_website'), 'Unsafe URLs denied');
check(errorIs($rest->submit(new WP_REST_Request('', array_merge($business, ['company' => str_repeat('x', 501)]))), 'wholesale_invalid_fields'), 'Bound input lengths');
$pending = $rest->submit(new WP_REST_Request('', $business));
check(is_array($pending) && $pending['status'] === 'pending', 'Submission remains pending');
check($pending['business']['company'] === $business['company'], 'Preserve apostrophes and slashes');
check(! isset($pending['reviewedBy']) && ! isset($pending['revision']), 'Internal staff metadata omitted');
check(errorIs($access->approved(), 'wholesale_approval_required'), 'Pending denied');
check(errorIs($store->submit(1, $business), 'wholesale_application_exists'), 'Cannot overwrite pending review');
$revision = $store->get(1)['revision'];
check(errorIs($store->review(1, 'approved', $revision, 1), 'wholesale_review_forbidden'), 'Customer cannot invoke staff decision');
check(errorIs($store->review(1, 'approved', 'old', 10), 'wholesale_stale_review'), 'Stale review refused');
check(errorIs($store->review(1, 'revoked', $revision, 10), 'wholesale_stale_review'), 'Invalid transition refused');
WholesaleFixture::$conflict = true;
check(errorIs($store->review(1, 'approved', $revision, 10), 'wholesale_save_conflict'), 'Concurrent staff decision fails safely');
WholesaleFixture::$conflict = false;
$approved = $store->review(1, 'approved', $revision, 10);
check(is_array($approved) && $approved['reviewedBy'] === 10 && $approved['reviewedAt'] !== null, 'Staff approval and attribution persisted');
check($access->approved() === true, 'Approved account allowed');
check($access->guardPrivateRoutes('handler', $server, $request) === 'handler', 'Approved quote reaches object permission check');
check(errorIs($store->submit(1, $business), 'wholesale_application_exists'), 'Cannot alter approved business details');
check(errorIs($store->review(1, 'rejected', $revision, 10), 'wholesale_stale_review'), 'Old pending tab cannot change approval');
$revoked = $store->review(1, 'revoked', $approved['revision'], 10);
check($revoked['status'] === 'revoked' && errorIs($access->approved(), 'wholesale_approval_required'), 'Revocation effective with same user session');
check(errorIs($access->guardPrivateRoutes('cached private quote', $server, $request), 'wholesale_approval_required'), 'Revocation overrides a pre-dispatched result');
check($store->submit(1, $business)['status'] === 'pending', 'Revoked reapplication never restores approval');
$rejected = $store->review(1, 'rejected', $store->get(1)['revision'], 10);
check($rejected['status'] === 'rejected' && errorIs($access->approved(), 'wholesale_approval_required'), 'Rejected denied');
check($store->submit(1, $business)['status'] === 'pending', 'Rejected may reapply for fresh review');

foreach (['enquiries', 'enquiries/4', 'quotes', 'quotes/4/download'] as $path) {
    check(errorIs($access->guardPrivateRoutes(null, $server, new WP_REST_Request('/maruderm-wholesale/v1/' . $path)), 'wholesale_approval_required'), 'Protect private path ' . $path);
}
check(errorIs($access->guardPrivateRoutes(null, $server, new WP_REST_Request('/MARUDERM-WHOLESALE/v1/QUOTES/4')), 'wholesale_approval_required'), 'Match WordPress case-insensitive routing');
WholesaleFixture::$meta[1][Maruderm\Wholesale\ApplicationStore::META_KEY][] = $approved;
check(errorIs($access->approved(), 'wholesale_record_invalid'), 'Duplicate records fail closed');
WholesaleFixture::$meta[1][Maruderm\Wholesale\ApplicationStore::META_KEY] = [['status' => 'approved']];
check(errorIs($access->approved(), 'wholesale_record_invalid'), 'Corrupt records fail closed');
check(errorIs($store->get(99), 'wholesale_user_missing'), 'Unknown user refused');

$otherDb = new wpdb();
$otherStore = new Maruderm\Wholesale\ApplicationStore(new Maruderm\Wholesale\UserLock($otherDb, DB_NAME));
$racingResult = null;
WholesaleFixture::$beforeInsert = function () use ($otherStore, $business, &$racingResult): void {
    $racingResult = $otherStore->submit(2, $business);
};
check($store->submit(2, $business)['status'] === 'pending', 'First concurrent request succeeds');
check(errorIs($racingResult, 'wholesale_save_conflict'), 'Second worker cannot enter initial metadata insert');
check(count(WholesaleFixture::$meta[2][Maruderm\Wholesale\ApplicationStore::META_KEY]) === 1, 'Concurrent initial requests leave exactly one record');
check($store->get(2)['status'] === 'pending', 'Concurrent initial submission remains readable');
check(errorIs($otherStore->submit(2, $business), 'wholesale_application_exists'), 'Retry sees committed pending state');
check($store->review(2, 'approved', $store->get(2)['revision'], 10)['status'] === 'approved', 'Staff can review after concurrent submission');
$otherDb->failAcquire = true;
check(errorIs($otherStore->submit(3, $business), 'wholesale_save_conflict'), 'Unavailable DB lock fails closed');
check($store->get(3)['status'] === 'not_applied', 'Failed acquisition never creates a record');
$otherDb->failAcquire = false;
try { $lock->run(3, static function (): array { throw new RuntimeException('fixture exception'); }); }
catch (RuntimeException $e) { check($e->getMessage() === 'fixture exception', 'Write exceptions propagate'); }
check(wpdb::$locks === [], 'DB lock is released even on exception');
check($lock->run(3, static fn (): array => ['ok' => true]) === ['ok' => true], 'Lock can be acquired after exception');
$nested = $lock->run(3, fn (): array => ['result' => $lock->run(3, static fn (): array => [])]);
check(errorIs($nested['result'], 'wholesale_save_conflict'), 'Reentrant writes through same guard are refused');

WholesaleFixture::$user = 10;
check($access->reviewer(), 'Authorized staff can review');
check($access->guardPrivateRoutes(null, $server, $request) === null, 'Staff can reach staff quote handlers');
$rest->routes();
$handlers = WholesaleFixture::$routes['maruderm-wholesale/v1/application'];
check(count($handlers) === 2 && $handlers[0]['methods'] === 'GET' && $handlers[1]['methods'] === 'POST', 'Only own application routes registered');
check(is_callable($handlers[0]['permission_callback']) && is_callable($handlers[1]['permission_callback']), 'Both routes authenticate');
$response = $rest->privateResponse(new WP_REST_Response(), $server, $request);
check(str_contains($response->headers['Cache-Control'], 'no-store') && $response->headers['Vary'] === 'Authorization, Cookie', 'Private response never shared or cached');
check(isset($rest->privateResponse(new WP_REST_Response(), $server, new WP_REST_Request('/MARUDERM-WHOLESALE/v1/QUOTES'))->headers['Cache-Control']), 'Mixed-case private responses are also uncacheable');
$retailResponse = $rest->privateResponse(new WP_REST_Response(), $server, new WP_REST_Request('/wc/store/v1/cart'));
check($retailResponse->headers === [], 'Retail response headers unchanged');
check(isset(WholesaleFixture::$filters['rest_pre_dispatch'], WholesaleFixture::$filters['map_meta_cap']), 'Bootstrap installs access enforcement');

$_SERVER['REQUEST_METHOD'] = 'POST';
WholesaleFixture::$user = 1;
try { $admin->review(); check(false, 'Customer staff action unexpectedly allowed'); }
catch (RuntimeException $e) { check($e->getMessage() === 'denied 403', 'Direct staff action checks capability'); }
WholesaleFixture::$user = 10;
$_SERVER['REQUEST_METHOD'] = 'GET';
try { $admin->review(); check(false, 'GET staff action unexpectedly allowed'); }
catch (RuntimeException $e) { check($e->getMessage() === 'denied 403', 'Staff decisions require POST'); }
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['user_id' => '1'];
try { $admin->review(); check(false, 'Nonce-less staff action unexpectedly allowed'); }
catch (RuntimeException $e) { check($e->getMessage() === 'nonce denied', 'Staff decisions require valid nonce'); }

echo 'Wholesale access: ' . WholesaleFixture::$count . " offline security checks passed.\n";
