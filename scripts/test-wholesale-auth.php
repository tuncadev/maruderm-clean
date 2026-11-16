<?php
/** Offline auth-group isolation checks; no WordPress records or external calls. */
define('ABSPATH', __DIR__ . '/fixture/');
define('DB_NAME', 'fixture');
class WP_Error {
    public function __construct(public string $code, public string $message, public array $data = []) {}
}
class WP_REST_Response { public function __construct(public array $data, public int $status = 200) {} }
class WP_REST_Request {
    public function __construct(private mixed $input = null) {}
    public function get_json_params(): mixed { return $this->input; }
    public function get_param(string $key): mixed { return is_array($this->input) ? ($this->input[$key] ?? null) : null; }
}
class WP_User {
    public string $user_email = 'customer@example.invalid';
    public string $user_login = 'customer';
    public string $display_name = 'Customer';
    public string $first_name = 'Customer';
    public string $last_name = '';
    public array $roles = ['customer'];
    public function __construct(public int $ID) {}
}
final class AuthFixture {
    public static int $current = 1;
    public static ?string $authenticatedUuid = null;
    public static bool $available = true;
    public static bool $denyLogin = false;
    public static bool $denyRegistration = false;
    public static bool $emailExists = false;
    public static array $registration = [];
    public static array $routes = [];
    public static int $checks = 0;
}
class wpdb {
    public string $usermeta = 'fixture_usermeta';
    public bool $busy = false;
    public function prepare(string $query, string $key): string { return $query; }
    public function get_var(string $query): string { return str_contains($query, 'RELEASE_LOCK') || !$this->busy ? '1' : '0'; }
}
class WP_Application_Passwords {
    public static array $items = [];
    public static array $deleted = [];
    public static int $next = 100;
    public static bool $failCreate = false;
    public static function get_user_application_passwords(int $id): array { return array_values(self::$items[$id] ?? []); }
    public static function get_user_application_password(int $id, string $uuid): ?array { return self::$items[$id][$uuid] ?? null; }
    public static function delete_application_password(int $id, string $uuid): bool {
        if (!isset(self::$items[$id][$uuid])) { return false; }
        self::$deleted[] = $uuid; unset(self::$items[$id][$uuid]); return true;
    }
    public static function create_new_application_password(int $id, array $input): array|WP_Error {
        if (self::$failCreate) { return new WP_Error('fixture_secret_failure', 'Never expose this private provider text'); }
        $key = 'fixture-' . ++self::$next;
        $item = ['name' => $input['name'], 'uuid' => $key, 'created' => self::$next];
        self::$items[$id][$key] = $item; return ['fixture-token', $item];
    }
}
function add_action(...$args): void {}
function add_filter(...$args): void {}
function wp_cache_delete(...$args): void {}
function register_rest_route(string $namespace, string $path, array $config): void { AuthFixture::$routes[$namespace . $path] = $config; }
function get_current_user_id(): int { return AuthFixture::$current; }
function is_user_logged_in(): bool { return AuthFixture::$current > 0; }
function rest_get_authenticated_app_password(): ?string { return AuthFixture::$authenticatedUuid; }
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function wp_is_application_passwords_available(): bool { return AuthFixture::$available; }
function wp_authenticate(string $login, string $password): WP_User|WP_Error { return AuthFixture::$denyLogin ? new WP_Error('private_login_reason', 'private details') : new WP_User(1); }
function get_userdata(int $id): WP_User { return new WP_User($id); }
function sanitize_email(string $value): string { return filter_var($value, FILTER_SANITIZE_EMAIL); }
function is_email(string $value): bool { return (bool) filter_var($value, FILTER_VALIDATE_EMAIL); }
function email_exists(string $value): bool { return AuthFixture::$emailExists; }
function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
function sanitize_user(string $value, bool $strict): string { return preg_replace('/[^a-z0-9]/i', '', $value); }
function username_exists(string $value): bool { return false; }
function wc_create_new_customer(string $email, string $username, string $password, array $extra): int|WP_Error {
    AuthFixture::$registration = ['email' => $email, 'username' => $username, 'extra' => $extra];
    return AuthFixture::$denyRegistration ? new WP_Error('private_reason', 'private registration data') : 2;
}
function check(bool $value, string $reason): void { if (!$value) { throw new RuntimeException($reason); } AuthFixture::$checks++; }
function errorIs(mixed $value, string $code): bool { return $value instanceof WP_Error && $value->code === $code; }
function group(string $prefix): array {
    return array_values(array_filter(WP_Application_Passwords::$items[1] ?? [], static fn (array $x): bool => str_starts_with($x['name'], $prefix . ' ')));
}
$db = new wpdb();
$wpdb = $db;
require __DIR__ . '/../wp-content/mu-plugins/maruderm-headless-auth.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-user-lock.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-auth-controller.php';

$auth = new Maruderm\Wholesale\AuthController(Maruderm\Auth\ApplicationPasswordGuard::current());
$auth->routes();
check(count(AuthFixture::$routes) === 3, 'Exactly three isolated routes');
foreach (AuthFixture::$routes as $path => $route) {
    check(str_starts_with($path, 'maruderm-wholesale/v1/') && $route['methods'] === 'POST', 'Wholesale namespace and POST only');
}
check(is_callable(AuthFixture::$routes['maruderm-wholesale/v1/logout']['permission_callback']), 'Logout authenticates');
for ($i = 1; $i <= 5; $i++) {
    foreach (['retail' => MARUDERM_HEADLESS_APP_PASSWORD_NAME, 'wholesale' => Maruderm\Wholesale\AuthController::SESSION_PREFIX] as $kind => $prefix) {
        $uuid = $kind . '-' . $i;
        WP_Application_Passwords::$items[1][$uuid] = ['uuid' => $uuid, 'name' => $prefix . ' fixture', 'created' => $i];
    }
}
$retailBefore = group(MARUDERM_HEADLESS_APP_PASSWORD_NAME);
$login = new WP_REST_Request(['identifier' => 'customer', 'password' => 'fixture-password']);
$result = $auth->login($login);
check(is_array($result) && $result['success'], 'Wholesale login succeeds');
check(group(MARUDERM_HEADLESS_APP_PASSWORD_NAME) === $retailBefore, 'Wholesale login preserves all five retail sessions byte-for-byte');
check(count(group(Maruderm\Wholesale\AuthController::SESSION_PREFIX)) === 5, 'Only wholesale group capped at five');
check(WP_Application_Passwords::$deleted === ['wholesale-1'], 'Only oldest wholesale entry pruned');
check($result['user']['id'] === 1 && $result['credentials']['username'] === 'customer', 'Existing WordPress identity reused');
$wholesaleBefore = group(Maruderm\Wholesale\AuthController::SESSION_PREFIX);
$retailResponse = maruderm_issue_session_response(1);
check($retailResponse->status === 200, 'Actual unchanged retail issuer still succeeds');
check(group(Maruderm\Wholesale\AuthController::SESSION_PREFIX) === $wholesaleBefore, 'Actual retail pruning leaves wholesale group untouched');
check(count(group(MARUDERM_HEADLESS_APP_PASSWORD_NAME)) === 5, 'Retail cap remains unchanged');
$retailBefore = group(MARUDERM_HEADLESS_APP_PASSWORD_NAME);
for ($i = 0; $i < 7; $i++) { $result = $auth->login($login); }
check(group(MARUDERM_HEADLESS_APP_PASSWORD_NAME) === $retailBefore, 'Repeated wholesale logins cannot evict retail sessions');
check(count(group(Maruderm\Wholesale\AuthController::SESSION_PREFIX)) === 5, 'Repeated wholesale sessions remain bounded');
$own = $result['credentials']['uuid'];
AuthFixture::$authenticatedUuid = $own;
$before = WP_Application_Passwords::$items;
check(errorIs($auth->logout(new WP_REST_Request(['uuid' => $retailBefore[0]['uuid']])), 'wholesale_session_mismatch'), 'Cannot request retail UUID logout');
check(WP_Application_Passwords::$items === $before, 'Mismatched logout changes nothing');
AuthFixture::$authenticatedUuid = $retailBefore[0]['uuid'];
check(errorIs($auth->logout(new WP_REST_Request(['uuid' => $retailBefore[0]['uuid']])), 'wholesale_session_mismatch'), 'Authenticated retail password cannot use wholesale logout');
AuthFixture::$authenticatedUuid = null;
check(errorIs($auth->logout(new WP_REST_Request(['uuid' => $own])), 'wholesale_session_mismatch'), 'Cookie-only auth cannot revoke arbitrary passwords');
AuthFixture::$authenticatedUuid = $own;
check($auth->logout(new WP_REST_Request(['uuid' => $own])) === ['success' => true], 'Current wholesale password revoked');
check(group(MARUDERM_HEADLESS_APP_PASSWORD_NAME) === $retailBefore, 'Wholesale logout preserves every retail session');
AuthFixture::$current = 0;
check(errorIs($auth->authenticated(), 'wholesale_login_required'), 'Guest logout permission denied');
check(errorIs($auth->logout(new WP_REST_Request(['uuid' => $own])), 'wholesale_login_required'), 'Direct guest logout denied');
AuthFixture::$current = 1;
check(errorIs($auth->login(new WP_REST_Request(['identifier' => 'customer', 'password' => 'x', 'role' => 'administrator'])), 'wholesale_invalid_auth_input'), 'Reject client role assignment');
check(errorIs($auth->register(new WP_REST_Request(['email' => 'new@example.invalid', 'password' => 'long-pass', 'status' => 'approved'])), 'wholesale_invalid_auth_input'), 'Reject client approval assignment');
check(errorIs($auth->login(new WP_REST_Request(['identifier' => [], 'password' => 'x'])), 'wholesale_invalid_auth_input'), 'Reject non-string auth input');
check(errorIs($auth->login(new WP_REST_Request(['identifier' => 'x', 'password' => str_repeat('x', 4097)])), 'wholesale_invalid_auth_input'), 'Bound credential input');
AuthFixture::$denyLogin = true;
check(errorIs($auth->login($login), 'wholesale_invalid_credentials'), 'Wrong credentials generic failure');
check($auth->login($login)->message === 'wholesale_invalid_credentials', 'Private authentication details omitted');
AuthFixture::$denyLogin = false;
AuthFixture::$available = false;
check(errorIs($auth->login($login), 'wholesale_auth_unavailable'), 'HTTPS/application-password support required');
AuthFixture::$available = true;
$before = WP_Application_Passwords::$items;
WP_Application_Passwords::$failCreate = true;
check(errorIs($auth->login($login), 'wholesale_auth_unavailable'), 'Issue failure safely reported');
check(WP_Application_Passwords::$items === $before, 'Failed issuance prunes no existing sessions');
WP_Application_Passwords::$failCreate = false;
$busyDb = new wpdb();
$busyDb->busy = true;
$busyAuth = new Maruderm\Wholesale\AuthController(new Maruderm\Auth\ApplicationPasswordGuard($busyDb, 'fixture'));
check(errorIs($busyAuth->login($login), 'maruderm_session_busy'), 'Concurrent session mutation fails safely');
check(WP_Application_Passwords::$items === $before, 'Lock conflict creates/deletes nothing');
check(errorIs($auth->register(new WP_REST_Request(['email' => 'bad', 'password' => 'short'])), 'wholesale_invalid_registration'), 'Invalid registration rejected');
AuthFixture::$emailExists = true;
check(errorIs($auth->register(new WP_REST_Request(['email' => 'exists@example.invalid', 'password' => 'long-password'])), 'wholesale_email_exists'), 'Existing account is not recreated');
AuthFixture::$emailExists = false;
$registered = $auth->register(new WP_REST_Request(['email' => 'new@example.invalid', 'password' => 'long-password', 'firstName' => '<b>Ірина</b>']));
check(is_array($registered) && $registered['user']['id'] === 2, 'Registration reuses WooCommerce identity');
check(AuthFixture::$registration['extra'] === ['first_name' => 'Ірина', 'last_name' => ''], 'Only safe customer name data passed, no roles or approval');
check((new WP_User(2))->roles === ['customer'], 'Wholesale login does not assign a wholesale role');
check(group(MARUDERM_HEADLESS_APP_PASSWORD_NAME) === $retailBefore, 'Registration leaves existing retail user sessions intact');
echo 'Wholesale auth: ' . AuthFixture::$checks . " offline isolation/security checks passed.\n";
