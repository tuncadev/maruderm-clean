<?php
/** Offline W09 security/integrity checks. W05's accepted catalog is a mocked boundary. */
namespace Maruderm\Wholesale {
    final class CatalogRepository {
        public bool $ready = true;
        public array $products = [];
        public ?\Closure $onProduct = null;
        public function available(): bool { return $this->ready; }
        public function product(int $id, string $language): ?array {
            if ($this->onProduct) { ($this->onProduct)(); }
            return $this->products[$id] ?? null;
        }
    }
}
namespace {
define('ABSPATH', __DIR__ . '/nonexistent-wordpress/');
final class WP_Error {
    public function __construct(public string $code, public string $message, public array $data = []) {}
}
final class WP_User {
    public function __construct(public int $ID, public string $user_email) {}
}
final class WP_Post {
    public function __construct(public int $ID, public string $post_type, public string $post_status,
        public int $post_author, public string $post_name, public string $post_content) {}
}
final class WP_REST_Server {}
final class WP_REST_Request {
    public function __construct(private mixed $body = null, private array $params = [], private string $key = 'fixture-key-00001') {}
    public function get_json_params(): mixed { return $this->body; }
    public function get_param(string $name): mixed { return $this->params[$name] ?? null; }
    public function get_header(string $name): string { return $this->key; }
}
final class Fixture {
    public static int $user = 1;
    public static array $meta = [];
    public static array $posts = [];
    public static array $routes = [];
    public static array $type = [];
    public static array $queries = [];
    public static int $id = 1000;
    public static int $count = 0;
    public static bool $failWrite = false;
    public static bool $failRead = false;
    public static ?wpdb $database = null;
    public static bool $throwAfterWrite = false;
    public static ?Closure $beforeInsert = null;
    public static int $retailCalls = 0;
}
final class wpdb {
    public string $usermeta = 'fixture_usermeta';
    public string $last_error = '';
    public array $locks = [];
    public bool $available = true;
    public function prepare(string $query, string $name): string { return str_replace('%s', "'" . $name . "'", $query); }
    public function get_var(string $query): string {
        preg_match("/'([^']+)'/", $query, $matches); $name = $matches[1];
        if (str_contains($query, 'RELEASE_LOCK')) { unset($this->locks[$name]); return '1'; }
        if (! $this->available || isset($this->locks[$name])) { return '0'; }
        $this->locks[$name] = true; return '1';
    }
}
function get_current_user_id(): int { return Fixture::$user; }
function get_userdata(int $id): WP_User|false { return $id >= 1 && $id <= 10 ? new WP_User($id, 'customer' . $id . '@example.invalid') : false; }
function get_user_meta(int $id, string $key, bool $single): array { return Fixture::$meta[$id] ?? []; }
function wp_cache_delete(int $id, string $group): void {}
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function current_user_can(string $cap): bool { return false; }
function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
function wp_slash(mixed $value): mixed { return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value); }
function wp_unslash(mixed $value): mixed { return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
function sanitize_textarea_field(string $value): string { return trim(strip_tags($value)); }
function add_action(string $hook, mixed $callback): void {}
function register_rest_route(string $namespace, string $path, array $args): void { Fixture::$routes[$namespace . $path] = $args; }
function register_post_type(string $type, array $args): void { Fixture::$type = ['type' => $type] + $args; }
function get_post(int $id): WP_Post|false {
    if (Fixture::$failRead) { Fixture::$database->last_error = 'PRIVATE SQL DETAILS'; return false; }
    return Fixture::$posts[$id] ?? false;
}
function get_posts(array $args): array {
    Fixture::$queries[] = $args;
    if (Fixture::$failRead) { Fixture::$database->last_error = 'PRIVATE SQL DETAILS'; return []; }
    $posts = array_filter(Fixture::$posts, static fn (WP_Post $p): bool => $p->post_type === $args['post_type']
        && $p->post_status === $args['post_status'] && $p->post_author === $args['author']
        && (! isset($args['name']) || $p->post_name === $args['name']));
    usort($posts, static fn (WP_Post $a, WP_Post $b): int => $b->ID <=> $a->ID);
    return array_slice($posts, $args['offset'] ?? 0, $args['posts_per_page']);
}
function wp_insert_post(array $input, bool $error, bool $afterHooks): int|WP_Error {
    if (Fixture::$beforeInsert) {
        $callback = Fixture::$beforeInsert; Fixture::$beforeInsert = null; $callback();
    }
    if (Fixture::$failWrite) { return new WP_Error('db_error', 'PRIVATE DATABASE DETAILS'); }
    $id = ++Fixture::$id;
    Fixture::$posts[$id] = new WP_Post($id, $input['post_type'], $input['post_status'], $input['post_author'],
        $input['post_name'], wp_unslash($input['post_content']));
    if (Fixture::$throwAfterWrite) { Fixture::$throwAfterWrite = false; throw new RuntimeException('PRIVATE POST HOOK DETAILS'); }
    return $id;
}
function wc_create_order(): never { Fixture::$retailCalls++; throw new RuntimeException('Retail creation forbidden'); }
function wc_reduce_stock_levels(): never { Fixture::$retailCalls++; throw new RuntimeException('Stock mutation forbidden'); }
function check(bool $value, string $why): void { if (! $value) { throw new RuntimeException($why); } Fixture::$count++; }
function errorIs(mixed $value, string $code): bool { return $value instanceof WP_Error && $value->code === $code; }
function business(int $id): array { return ['company' => 'Company ' . $id, 'contactName' => 'Ірина', 'phone' => '+380501234567', 'website' => '', 'taxId' => '']; }
function approved(int $id, string $status = 'approved'): void { Fixture::$meta[$id] = [['status' => $status, 'revision' => 'revision-' . $id, 'business' => business($id)]]; }

require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-user-lock.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-application-store.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-access-policy.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-enquiry-repository.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-enquiry-service.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-enquiry-controller.php';

$db = new wpdb();
Fixture::$database = $db;
$lock = new Maruderm\Wholesale\UserLock($db, 'fixture_db');
$applications = new Maruderm\Wholesale\ApplicationStore($lock);
$access = new Maruderm\Wholesale\AccessPolicy($applications);
$catalog = new Maruderm\Wholesale\CatalogRepository();
$records = new Maruderm\Wholesale\EnquiryRepository($db);
$service = new Maruderm\Wholesale\EnquiryService($records, $catalog, $applications, $lock);
$controller = new Maruderm\Wholesale\EnquiryController($service, $access);
foreach ([1, 2, 3] as $id) { approved($id); }
foreach ([10, 20] as $id) {
    $catalog->products[$id] = ['databaseId' => $id, 'sku' => 'SKU-' . $id, 'name' => 'Товар ' . $id,
        'type' => 'simple', 'presentationDatabaseId' => $id, 'resolvedLanguage' => 'uk', 'fallbackUsed' => false,
        'availability' => ['enquiryEligible' => true, 'stockStatus' => 'instock']];
}
$body = ['lines' => [['productId' => 10, 'sku' => 'SKU-10', 'quantity' => 10]], 'supportRequest' => "Потрібна \\ консультація O'Name"];

$records->registerType();
check(Fixture::$type['public'] === false && Fixture::$type['publicly_queryable'] === false, 'No public enquiry routes');
check(Fixture::$type['show_in_rest'] === false && Fixture::$type['show_in_graphql'] === false, 'No generic REST/GraphQL exposure');
check(Fixture::$type['exclude_from_search'] === true && Fixture::$type['show_ui'] === false, 'No public search or generic editor');
check(count(array_unique(Fixture::$type['capabilities'])) === 1 && Fixture::$type['capabilities']['read_post'] === 'do_not_allow', 'Native post actions are denied');
$controller->routes();
check(count(Fixture::$routes) === 2 && count(Fixture::$routes['maruderm-wholesale/v1/enquiries']) === 2, 'Only submit/list/detail routes');
check(Fixture::$routes['maruderm-wholesale/v1/enquiries'][0]['permission_callback'] === [$access, 'approved'], 'Submission requires fresh approval');

Fixture::$user = 0;
check(errorIs($controller->submit(new WP_REST_Request($body)), 'wholesale_login_required'), 'Guest submission denied');
check(errorIs($controller->page(new WP_REST_Request()), 'wholesale_login_required'), 'Guest enumeration denied');
Fixture::$user = 1;
foreach (['pending', 'rejected', 'revoked'] as $state) {
    approved(1, $state);
    check(errorIs($controller->submit(new WP_REST_Request($body)), 'wholesale_approval_required'), $state . ' submission denied');
}
check(Fixture::$posts === [], 'Unapproved submissions create nothing');
approved(1);
foreach (['', 'short', str_repeat('x', 129), 'bad key with spaces'] as $key) {
    check(errorIs($controller->submit(new WP_REST_Request($body, key: $key)), 'wholesale_invalid_idempotency_key'), 'Bad idempotency key rejected');
}
foreach ([null, [], ['lines' => []], ['lines' => 'bad'], $body + ['customerId' => 2], $body + ['company' => []], $body + ['price' => 1], $body + ['language' => 'en'], $body + ['supportRequest2' => 'x']] as $invalid) {
    check(errorIs($controller->submit(new WP_REST_Request($invalid)), 'wholesale_invalid_enquiry'), 'Invalid/tampered body rejected');
}
foreach ([9, 10.0, '10', true, -1, 2147483648] as $quantity) {
    $invalid = $body; $invalid['lines'][0]['quantity'] = $quantity;
    check(errorIs($controller->submit(new WP_REST_Request($invalid)), 'wholesale_invalid_enquiry_line'), 'Every quantity must be integer >=10');
}
foreach ([['price' => 1], ['userId' => 2], ['approved' => true]] as $tampering) {
    $invalid = $body; $invalid['lines'][0] += $tampering;
    check(errorIs($controller->submit(new WP_REST_Request($invalid)), 'wholesale_invalid_enquiry_line'), 'Client authority/financial fields rejected');
}
$invalid = $body; $invalid['lines'][] = $invalid['lines'][0];
check(errorIs($controller->submit(new WP_REST_Request($invalid)), 'wholesale_invalid_enquiry_line'), 'Duplicate product lines rejected');
$invalid = $body; $invalid['lines'][0]['sku'] = 'CHANGED';
check(errorIs($controller->submit(new WP_REST_Request($invalid)), 'wholesale_product_changed'), 'Stale/tampered SKU rejected');
$invalid = $body; $invalid['lines'][0]['productId'] = 99;
check(errorIs($controller->submit(new WP_REST_Request($invalid)), 'wholesale_product_changed'), 'Missing product rejected');
$catalog->products[99] = $catalog->products[10];
check(errorIs($controller->submit(new WP_REST_Request($invalid)), 'wholesale_product_changed'), 'Presentation ID cannot replace canonical commerce ID');
unset($catalog->products[99]);
$catalog->products[20]['availability']['enquiryEligible'] = false;
$invalid = $body; $invalid['lines'][] = ['productId' => 20, 'sku' => 'SKU-20', 'quantity' => 10];
check(errorIs($controller->submit(new WP_REST_Request($invalid)), 'wholesale_product_changed'), 'Unavailable second product rejects whole request');
check(Fixture::$posts === [], 'All invalid requests leave zero partial records');
$catalog->products[20]['availability']['enquiryEligible'] = true;
$catalog->ready = false;
check(errorIs($controller->submit(new WP_REST_Request($body)), 'wholesale_catalog_unavailable'), 'Missing backend fails closed');
$catalog->ready = true;
$catalog->onProduct = static function (): void { approved(1, 'revoked'); };
check(errorIs($controller->submit(new WP_REST_Request($body)), 'wholesale_approval_required'), 'Revocation during validation prevents write');
check(Fixture::$posts === [], 'Mid-request revocation leaves no record');
$catalog->onProduct = null; approved(1);

$first = $controller->submit(new WP_REST_Request($body));
check(is_array($first) && $first['status'] === 'submitted', 'Valid enquiry persisted');
$id = $first['id'];
check(count(Fixture::$posts) === 1 && Fixture::$posts[$id]->post_type === Maruderm\Wholesale\EnquiryRepository::TYPE, 'One dedicated record, no retail order');
check($first['company'] === business(1) + ['email' => 'customer1@example.invalid'], 'Company/contact snapshot comes from approved identity');
check($first['lines'][0]['quantity'] === 10 && $first['lines'][0]['sku'] === 'SKU-10', 'Canonical line snapshot persisted');
check($first['supportRequest'] === $body['supportRequest'], 'JSON survives quotes, Unicode and backslashes');
check(! isset($first['keyHash'], $first['requestHash'], $first['customerId']), 'Internal ownership/idempotency data omitted');
check($controller->submit(new WP_REST_Request($body)) === $first && count(Fixture::$posts) === 1, 'Identical retry returns existing enquiry');
$catalog->products[10]['availability']['enquiryEligible'] = false;
check($controller->submit(new WP_REST_Request($body)) === $first, 'Retry retains committed snapshot after stock changes');
$changed = $body; $changed['lines'][0]['quantity'] = 11;
check(errorIs($controller->submit(new WP_REST_Request($changed)), 'wholesale_idempotency_conflict'), 'Same key cannot represent a changed request');
$catalog->products[10]['availability']['enquiryEligible'] = true;
check($controller->read(new WP_REST_Request(params: ['id' => $id])) === $first, 'Owner can read own enquiry');
Fixture::$user = 2;
check(errorIs($controller->read(new WP_REST_Request(params: ['id' => $id])), 'wholesale_enquiry_not_found'), 'Another customer cannot enumerate known ID');
check(errorIs($controller->read(new WP_REST_Request(params: ['id' => 999999])), 'wholesale_enquiry_not_found'), 'Unknown and foreign IDs have same response');
check($controller->page(new WP_REST_Request())['enquiries'] === [], 'List always scopes to current customer');
$second = $controller->submit(new WP_REST_Request($body));
check(is_array($second) && $second['id'] !== $id && count(Fixture::$posts) === 2, 'Same key is independent per customer');
Fixture::$user = 1;
approved(1, 'revoked');
check(errorIs($controller->read(new WP_REST_Request(params: ['id' => $id])), 'wholesale_approval_required'), 'Revoked session cannot read history');
check(errorIs($controller->submit(new WP_REST_Request($body)), 'wholesale_approval_required'), 'Revoked retry cannot bypass approval');
approved(1);
check(errorIs($controller->page(new WP_REST_Request(params: ['page' => 0])), 'wholesale_invalid_page'), 'Invalid pagination denied');
check(errorIs($controller->read(new WP_REST_Request(params: ['id' => 'not-id'])), 'wholesale_enquiry_not_found'), 'Invalid detail ID denied');
foreach (Fixture::$queries as $query) { check($query['author'] > 0 && $query['suppress_filters'] === true, 'All queries author-scoped and language-filter independent'); }

$before = count(Fixture::$posts); Fixture::$failWrite = true;
check(errorIs($controller->submit(new WP_REST_Request($body, key: 'fixture-key-failure')), 'wholesale_enquiry_unavailable'), 'Storage failure returns safe code');
check(count(Fixture::$posts) === $before, 'Failed insert leaves no partial record');
Fixture::$failWrite = false;
Fixture::$throwAfterWrite = true;
check(errorIs($controller->submit(new WP_REST_Request($body, key: 'fixture-key-afterhook')), 'wholesale_enquiry_unavailable'), 'Uncertain hook failure returns no private exception');
$retry = $controller->submit(new WP_REST_Request($body, key: 'fixture-key-afterhook'));
check(is_array($retry) && count(Fixture::$posts) === $before + 1, 'Uncertain complete insert reconciles idempotently');
$race = null;
Fixture::$beforeInsert = function () use ($controller, $body, &$race): void { $race = $controller->submit(new WP_REST_Request($body, key: 'fixture-key-racing')); };
$raced = $controller->submit(new WP_REST_Request($body, key: 'fixture-key-racing'));
check(is_array($raced) && errorIs($race, 'wholesale_save_conflict'), 'Competing same-customer submission cannot enter creation');
check($controller->submit(new WP_REST_Request($body, key: 'fixture-key-racing')) === $raced, 'Competing request can safely retry');
check($db->locks === [], 'All locks released after validation/storage/race paths');
$priorCount = count(Fixture::$posts); Fixture::$failRead = true;
check(errorIs($controller->submit(new WP_REST_Request($body)), 'wholesale_enquiry_unavailable'), 'Failed key lookup is not treated as an unused key');
check(count(Fixture::$posts) === $priorCount, 'Lookup failure cannot duplicate a committed enquiry');
check(errorIs($controller->page(new WP_REST_Request()), 'wholesale_enquiry_unavailable'), 'Failed list query returns safe unavailable code');
check(errorIs($controller->read(new WP_REST_Request(params: ['id' => $id])), 'wholesale_enquiry_unavailable'), 'Failed detail read returns safe unavailable code');
Fixture::$failRead = false;
check($controller->submit(new WP_REST_Request($body)) === $first, 'Retry after lookup recovery returns original record');
$db->available = false;
check(errorIs($controller->submit(new WP_REST_Request($body, key: 'fixture-key-nolock')), 'wholesale_save_conflict'), 'Unavailable atomic guard prevents writes');
$db->available = true;
$stored = Fixture::$posts[$id]->post_content; Fixture::$posts[$id]->post_content = '{bad json';
check(errorIs($controller->read(new WP_REST_Request(params: ['id' => $id])), 'wholesale_enquiry_unavailable'), 'Corrupt private record fails closed');
Fixture::$posts[$id]->post_content = $stored;
check(Fixture::$retailCalls === 0, 'No retail order or stock operations invoked');
foreach (Fixture::$posts as $post) { check($post->post_type === Maruderm\Wholesale\EnquiryRepository::TYPE && $post->post_status === 'private', 'Every stored record remains isolated/private'); }
$eleven = $body; $eleven['lines'][0]['quantity'] = 11;
$catalog->products[10]['price'] = 'PRIVATE_FINANCIAL_VALUE';
$extra = $controller->submit(new WP_REST_Request($eleven, key: 'fixture-key-eleven-units'));
check(is_array($extra) && $extra['lines'][0]['quantity'] === 11, 'No unapproved pack multiplier or larger minimum');
check(! str_contains(wp_json_encode($extra), 'PRIVATE_FINANCIAL_VALUE'), 'Only explicit nonfinancial catalog fields are persisted/returned');
echo 'Wholesale enquiries: ' . Fixture::$count . " offline security/integrity checks passed.\n";
}
