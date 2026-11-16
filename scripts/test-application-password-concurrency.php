<?php
/** Installed WP password class + hook dispatcher; in-memory records, no database. */
define('ABSPATH', dirname(__DIR__) . '/');
define('DB_NAME', 'fixture');
define('DAY_IN_SECONDS', 86400);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require ABSPATH . 'wp-includes/plugin.php';

require ABSPATH . 'wp-includes/class-wp-error.php';
class WP_REST_Response { public function __construct(public array $data, public int $status = 200) {} }
class WP_REST_Request {
    public function __construct(private array $body) {}
    public function get_json_params(): array { return $this->body; }
    public function get_param(string $key): mixed { return $this->body[$key] ?? null; }
}
class WP_User {
    public string $user_email = 'fixture@example.invalid', $user_login = 'fixture', $display_name = 'Fixture', $first_name = 'Fixture', $last_name = '';
    public function __construct(public int $ID) {}
}
final class PasswordFixture {
    public static array $records = [];
    public static array $cache = [];
    public static array $locks = [];
    public static array $guards = [];
    public static string $request = 'bootstrap';
    public static ?string $pauseWriter = null;
    public static int $checks = 0;
    public static int $writes = 0;
}
class wpdb {
    public string $usermeta = 'fixture_usermeta';
    public bool $deny = false;
    public function prepare(string $query, string $key): string { return str_replace('%s', "'" . $key . "'", $query); }
    public function get_var(string $query): string {
        preg_match("/'([^']+)'/", $query, $match); $name = $match[1]; $owner = spl_object_id($this);
        if (str_contains($query, 'RELEASE_LOCK')) {
            if ((PasswordFixture::$locks[$name] ?? null) === $owner) { unset(PasswordFixture::$locks[$name]); return '1'; }
            return '0';
        }
        if ($this->deny) { return '0'; }
        while (isset(PasswordFixture::$locks[$name]) && PasswordFixture::$locks[$name] !== $owner) {
            if (!Fiber::getCurrent()) { return '0'; }
            Fiber::suspend('waiting for shared password lock');
        }
        PasswordFixture::$locks[$name] = $owner;
        return '1';
    }
}
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function wp_is_application_passwords_available(): bool { return true; }
function wp_authenticate(...$args): WP_User { return new WP_User(1); }
function get_userdata(int $id): WP_User { return new WP_User($id); }
function wp_get_current_user(): WP_User { return new WP_User(1); }
function get_current_user_id(): int { return 1; }
function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
function wp_generate_password(...$args): string { return 'fixture-only-password'; }
function wp_generate_uuid4(): string { static $next = 0; return 'fixture-' . ++$next; }
function wp_fast_hash(string $value): string { return hash('sha256', $value); }
function get_main_network_id(): int { return 1; }
function get_network_option(...$args): bool { return true; }
function __(string $value): string { return $value; }
function wp_cache_delete(int $id, string $group): void { unset(PasswordFixture::$cache[PasswordFixture::$request][$id]); }
function get_user_meta(int $id, string $key, bool $single = false): mixed {
    $filtered = apply_filters('get_user_metadata', null, $id, $key, $single, 'user');
    if ($filtered !== null) { return $filtered; }
    PasswordFixture::$cache[PasswordFixture::$request][$id] ??= PasswordFixture::$records;
    return PasswordFixture::$cache[PasswordFixture::$request][$id];
}
function update_user_meta(int $id, string $key, array $value): bool {
    $filtered = apply_filters('update_user_metadata', null, $id, $key, $value, '');
    if ($filtered !== null) { return (bool) $filtered; }
    if (PasswordFixture::$pauseWriter === PasswordFixture::$request && Fiber::getCurrent()) {
        PasswordFixture::$pauseWriter = null;
        Fiber::suspend('native array read completed before write');
    }
    PasswordFixture::$records = $value;
    PasswordFixture::$writes++;
    wp_cache_delete($id, 'user_meta');
    return true;
}
function check(bool $value, string $reason): void { if (!$value) { throw new RuntimeException($reason); } PasswordFixture::$checks++; }

$wpdb = new wpdb();
require ABSPATH . 'wp-includes/class-wp-application-passwords.php';
require ABSPATH . 'wp-content/mu-plugins/maruderm-headless-auth.php';
require ABSPATH . 'wp-content/mu-plugins/maruderm-wholesale/class-auth-controller.php';

function selectRequest(string $name): Maruderm\Auth\ApplicationPasswordGuard {
    PasswordFixture::$request = $name;
    foreach (['get_user_metadata', 'update_user_metadata', 'add_user_metadata', 'delete_user_metadata'] as $hook) { remove_all_filters($hook); }
    remove_all_actions('application_password_failed_authentication');
    PasswordFixture::$guards[$name] ??= new Maruderm\Auth\ApplicationPasswordGuard(new wpdb(), 'fixture');
    Maruderm\Auth\ApplicationPasswordGuard::install(PasswordFixture::$guards[$name]);
    return PasswordFixture::$guards[$name];
}
function seed(): void {
    foreach (PasswordFixture::$guards as $guard) { $guard->releaseAll(); }
    PasswordFixture::$records = []; PasswordFixture::$cache = []; PasswordFixture::$guards = []; PasswordFixture::$locks = []; PasswordFixture::$writes = 0;
    foreach (['retail' => MARUDERM_HEADLESS_APP_PASSWORD_NAME, 'wholesale' => Maruderm\Wholesale\AuthController::SESSION_PREFIX] as $type => $prefix) {
        for ($i = 1; $i <= 5; $i++) {
            PasswordFixture::$records[] = ['uuid' => $type . '-' . $i, 'name' => $prefix . ' fixture', 'created' => $i, 'password' => 'fixture-hash', 'app_id' => '', 'last_used' => 0, 'last_ip' => null];
        }
    }
}
function pair(callable $first, callable $second): array {
    seed();
    // Simulate caches warmed by identity/authentication before either request locks.
    PasswordFixture::$cache['first'][1] = PasswordFixture::$records;
    PasswordFixture::$cache['second'][1] = PasswordFixture::$records;
    $a = selectRequest('first'); PasswordFixture::$pauseWriter = 'first';
    $fiberA = new Fiber($first);
    check($fiberA->start() === 'native array read completed before write', 'First native mutation paused at its actual whole-array write');
    $b = selectRequest('second'); $fiberB = new Fiber($second);
    check($fiberB->start() === 'waiting for shared password lock', 'Competing request waits before reading shared array');
    selectRequest('first'); $fiberA->resume(); check($fiberA->isTerminated(), 'First request completed'); $resultA = $fiberA->getReturn(); $a->releaseAll();
    selectRequest('second'); $fiberB->resume(); check($fiberB->isTerminated(), 'Second request completed after first request released'); $resultB = $fiberB->getReturn(); $b->releaseAll();
    check(PasswordFixture::$locks === [], 'All request-owned locks released');
    return [$resultA, $resultB];
}
function wholeLogin(): array|WP_Error {
    return (new Maruderm\Wholesale\AuthController(Maruderm\Auth\ApplicationPasswordGuard::current()))->login(new WP_REST_Request(['identifier' => 'fixture', 'password' => 'fixture-only']));
}
function hasUuid(string $uuid): bool { return (bool) array_filter(PasswordFixture::$records, static fn (array $item): bool => $item['uuid'] === $uuid); }
function groupCount(string $prefix): int { return count(array_filter(PasswordFixture::$records, static fn (array $item): bool => str_starts_with($item['name'], $prefix . ' '))); }

[$whole, $retail] = pair('wholeLogin', static fn () => maruderm_issue_session_response(1));
check(is_array($whole) && $whole['success'] && $retail->status === 200, 'Both issuers report successful login');
check(hasUuid($whole['credentials']['uuid']) && hasUuid($retail->data['credentials']['uuid']), 'Neither successful credential is lost, including warmed-cache second writer');
check(groupCount(MARUDERM_HEADLESS_APP_PASSWORD_NAME) === 5 && groupCount(Maruderm\Wholesale\AuthController::SESSION_PREFIX) === 5, 'Both original per-group caps retained');
[$retail, $whole] = pair(static fn () => maruderm_issue_session_response(1), 'wholeLogin');
check($retail->status === 200 && is_array($whole) && $whole['success'], 'Reverse issuer order succeeds');
check(hasUuid($retail->data['credentials']['uuid']) && hasUuid($whole['credentials']['uuid']), 'Reverse order preserves both issued passwords');

[$whole, $logout] = pair('wholeLogin', static fn () => maruderm_handle_logout(new WP_REST_Request(['uuid' => 'retail-5'])));
check(is_array($whole) && $logout->status === 200, 'Concurrent wholesale creation and retail logout succeed');
check(hasUuid($whole['credentials']['uuid']) && !hasUuid('retail-5'), 'Logout does not erase new wholesale credential or resurrect removed token');
[$deleted, $whole] = pair(static fn () => WP_Application_Passwords::delete_application_password(1, 'retail-5'), 'wholeLogin');
check($deleted === true && is_array($whole), 'Native deletion and wholesale login both succeed');
check(!hasUuid('retail-5') && hasUuid($whole['credentials']['uuid']), 'Native deletion cannot be overwritten by stale creation');
[$usage, $retail] = pair(static fn () => WP_Application_Passwords::record_application_password_usage(1, 'wholesale-5'), static fn () => maruderm_issue_session_response(1));
check($usage === true && $retail->status === 200, 'Native last-used writer participates in shared boundary');
check(hasUuid($retail->data['credentials']['uuid']), 'Usage update cannot lose successful retail credential');
$usageItem = array_values(array_filter(PasswordFixture::$records, static fn (array $item): bool => $item['uuid'] === 'wholesale-5'))[0];
check($usageItem['last_used'] > 0, 'Subsequent issuer preserves native usage update');

seed(); $deniedDb = new wpdb(); $deniedDb->deny = true;
$denied = new Maruderm\Auth\ApplicationPasswordGuard($deniedDb, 'fixture');
foreach (['get_user_metadata', 'update_user_metadata', 'add_user_metadata', 'delete_user_metadata'] as $hook) { remove_all_filters($hook); }
remove_all_actions('application_password_failed_authentication');
Maruderm\Auth\ApplicationPasswordGuard::install($denied);
$before = PasswordFixture::$records;
check($denied->beforeRead(null, 1, '_application_passwords') === false, 'Unavailable lock denies password read');
$deniedDb->deny = false;
check($denied->beforeWrite(null, 1, '_application_passwords') === false, 'Failed read cannot later become an unlocked empty-array overwrite');
check(PasswordFixture::$records === $before, 'Lock failure writes no records');
check($denied->beforeRead(null, 1, 'unrelated_key') === null, 'Unrelated user metadata unaffected');
check($denied->beforeDelete(null, 1, '_application_passwords', null, true) === false, 'Unscoped cross-user metadata delete rejected');
$failure = new WP_Error('incorrect_password', 'fixture');
do_action('application_password_failed_authentication', $failure);
check($failure->get_error_data()['status'] === 503, 'Native busy authentication is503, not a session-clearing401');
selectRequest('healthy');
$failure = new WP_Error('incorrect_password', 'fixture');
do_action('application_password_failed_authentication', $failure);
check($failure->get_error_data() === null, 'Real invalid credentials retain normal native status handling');

echo 'Application Password concurrency: ' . PasswordFixture::$checks . " installed-core/hook checks passed; zero real records written.\n";
