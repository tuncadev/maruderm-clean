<?php
/** Offline W11 permissions, revision integrity and privacy checks; no WordPress data writes. */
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
        public int $post_author, public string $post_name, public string $post_content, public int $post_parent = 0) {}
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
    public static bool $staff = true;
    public static bool $nonce = true;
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
function user_can(int $id, string $cap): bool { return $id === 1 && Fixture::$staff; }
function wp_generate_uuid4(): string { static $version = 0; return 'fixture-review-' . ++$version; }
function update_user_meta(int $id, string $key, mixed $value, mixed $before): bool {
    if ((Fixture::$meta[$id][0] ?? null) !== $before) { return false; }
    Fixture::$meta[$id] = [wp_unslash($value)]; return true;
}
function get_current_user_id(): int { return Fixture::$user; }
function get_userdata(int $id): WP_User|false { return $id >= 1 && $id <= 10 ? new WP_User($id, 'customer' . $id . '@example.invalid') : false; }
function get_user_meta(int $id, string $key, bool $single): array { return Fixture::$meta[$id] ?? []; }
function wp_cache_delete(int $id, string $group): void {}
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function current_user_can(string $cap): bool { return Fixture::$staff; }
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
        && $p->post_status === $args['post_status'] && (!isset($args['author']) || $p->post_author === $args['author'])
        && (!isset($args['post_parent']) || $p->post_parent === $args['post_parent'])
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
        $input['post_name'], wp_unslash($input['post_content']), $input['post_parent'] ?? 0);
    if (Fixture::$throwAfterWrite) { Fixture::$throwAfterWrite = false; throw new RuntimeException('PRIVATE POST HOOK DETAILS'); }
    return $id;
}
function wp_update_post(array $input, bool $error, bool $afterHooks): int|WP_Error {
    if (Fixture::$beforeInsert) {
        $callback = Fixture::$beforeInsert; Fixture::$beforeInsert = null; $callback();
    }
    if (Fixture::$failWrite) { return new WP_Error('db_error', 'PRIVATE DATABASE DETAILS'); }
    $id = $input['ID'];
    Fixture::$posts[$id] = new WP_Post($id, $input['post_type'], $input['post_status'], $input['post_author'],
        $input['post_name'], wp_unslash($input['post_content']), $input['post_parent']);
    if (Fixture::$throwAfterWrite) { Fixture::$throwAfterWrite = false; throw new RuntimeException('PRIVATE POST HOOK DETAILS'); }
    return $id;
}
function absint(mixed $value): int { return abs((int)$value); }
function esc_html(string $value): string { return htmlspecialchars($value); }
function get_user_locale(): string { return 'uk'; }
function wp_die(string $message, string $title, array $options): never { throw new RuntimeException('admin_denied'); }
function check_admin_referer(string $action): void {
    check($action === 'maruderm_wholesale_quote_' . $_GET['enquiry'], 'Enquiry-bound nonce');
    if (!Fixture::$nonce) { throw new RuntimeException('nonce_denied'); }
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

require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-quote-repository.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-quote-service.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-quote-controller.php';

require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-quote-admin.php';

$db = new wpdb(); Fixture::$database = $db;
$lock = new Maruderm\Wholesale\UserLock($db, 'fixture_db');
$applications = new Maruderm\Wholesale\ApplicationStore($lock);
$access = new Maruderm\Wholesale\AccessPolicy($applications);
$enquiries = new Maruderm\Wholesale\EnquiryRepository($db);
$quotes = new Maruderm\Wholesale\QuoteRepository($db);
$service = new Maruderm\Wholesale\QuoteService($enquiries, $quotes, $applications, $access, $lock);
$controller = new Maruderm\Wholesale\QuoteController($service, $access);
approved(1); approved(2);
$enquiry = $enquiries->create(1, [
    'schemaVersion'=>1, 'customerId'=>1, 'status'=>'submitted', 'company'=>business(1),
    'lines'=>[['productId'=>10,'sku'=>'SKU-10','quantity'=>11,'name'=>'Товар 10']],
    'language'=>'uk','supportRequest'=>'Потрібні матеріали','submittedAt'=>gmdate('c'),
    'keyHash'=>hash('sha256','fixture-key'),'requestHash'=>hash('sha256','fixture-request'),
]);
$id = $enquiry['id'];
$input = ['lines'=>[['productId'=>10,'unitPrice'=>'12.5']], 'currency'=>'UAH', 'terms'=>'Delivery agreed',
    'customerNote'=>'Для клієнта', 'internalNote'=>'PRIVATE STAFF FLOOR', 'validUntil'=>'2026-12-01'];
$quotes->registerType();
check(Fixture::$type['public']===false && Fixture::$type['show_ui']===false, 'Private quote type');
check(Fixture::$type['show_in_rest']===false && Fixture::$type['show_in_graphql']===false, 'No generic serializers');
check(count(array_unique(Fixture::$type['capabilities']))===1 && Fixture::$type['capabilities']['edit_post']==='do_not_allow', 'No native editing');
check(count($service->staffPage(1)['enquiries'])===1, 'Staff sees enquiry list');
check($service->staffRead($id)['enquiry']['supportRequest']==='Потрібні матеріали', 'Materials context retained');
check(errorIs($service->staffRead($id+999),'wholesale_enquiry_not_found'), 'Missing staff enquiry');
Fixture::$staff=false;
check(errorIs($service->staffPage(1),'wholesale_staff_required'), 'Customer cannot list staff data');
check(errorIs($service->staffRead($id),'wholesale_staff_required'), 'Customer cannot read staff notes');
check(errorIs($service->change($id,0,'save',$input),'wholesale_staff_required'), 'Customer cannot author quote');
check($service->customer($id)['quotes']===[], 'No quote before save');
Fixture::$staff=true;
check(errorIs($service->change($id,0,'send',null),'wholesale_invalid_quote_action'), 'No send without draft');
foreach ([
    ['currency'=>'uah'], ['currency'=>''], ['internalNote'=>[]], ['validUntil'=>'2026-02-31'],
    ['lines'=>[]], ['lines'=>[['productId'=>20,'unitPrice'=>'2']]],
    ['lines'=>[['productId'=>10,'unitPrice'=>12.5]]], ['lines'=>[['productId'=>10,'unitPrice'=>'-1']]],
    ['lines'=>[['productId'=>10,'unitPrice'=>'1e3']]], ['lines'=>[['productId'=>10,'unitPrice'=>'1.001']]],
    ['lines'=>[['productId'=>10,'unitPrice'=>'1','quantity'=>10]]], ['customerId'=>2], ['wholesale_price'=>'10'],
] as $patch) {
    check(errorIs($service->change($id,0,'save',array_replace($input,$patch)), 'wholesale_invalid_quote'), 'Invalid or client-injected quote rejected');
}
check(count(Fixture::$posts)===1, 'Invalid quote writes nothing');
$draft=$service->change($id,0,'save',$input);
check($draft['versions'][0]['lines'][0]['unitPrice']==='12.50', 'Exact decimal string normalized');
check($draft['versions'][0]['status']==='draft', 'Saving never publishes');
check($draft['versions'][0]['lines'][0]['quantity']===11, 'Original enquiry quantity retained');
check($service->customer($id)['quotes']===[], 'Draft prices and notes invisible');
check(errorIs($service->change($id,0,'save',$input),'wholesale_quote_conflict'), 'Stale save rejected');
check(errorIs($service->change($id,0,'send',null),'wholesale_quote_conflict'), 'Stale send rejected');
$sent=$service->change($id,1,'send',['lines'=>'tampering']);
check($sent['versions'][1]['status']==='sent', 'Explicit send');
check($sent['versions'][1]['lines']===$draft['versions'][0]['lines'], 'Send only saved draft, ignores form edits');
$visible=$service->customer($id);
check(count($visible['quotes'])===1 && $visible['quotes'][0]['version']===2, 'Customer sees only sent version');
check(!str_contains(json_encode($visible),'PRIVATE STAFF FLOOR') && !str_contains(json_encode($visible),'staffId'), 'Private notes/actor excluded');
check(!isset($visible['customerId']) && !isset($visible['id']), 'Internal quote container identity excluded');
check(errorIs($service->change($id,2,'send',null),'wholesale_invalid_quote_action'), 'Sent cannot be sent again');
$input['lines'][0]['unitPrice']='14';$input['internalNote']='SECOND PRIVATE NOTE';
$newDraft=$service->change($id,2,'save',$input);
check(count($newDraft['versions'])===3 && $newDraft['versions'][2]['status']==='draft', 'Revision creates new draft');
check($newDraft['versions'][1]===$sent['versions'][1], 'Earlier sent version immutable');
check(count($service->customer($id)['quotes'])===1 && $service->customer($id)['quotes'][0]['lines'][0]['unitPrice']==='12.50', 'New draft does not replace sent offer');
approved(1,'revoked');
check(errorIs($service->change($id,3,'send',null),'wholesale_approval_required'), 'Cannot send to revoked customer');
Fixture::$staff=false;
check(errorIs($service->customer($id),'wholesale_approval_required'), 'Revoked customer cannot read quotes');
approved(1);Fixture::$user=2;
check(errorIs($service->customer($id),'wholesale_enquiry_not_found'), 'Cross-customer access denied');
check(errorIs($service->customer($id+999),'wholesale_enquiry_not_found'), 'Missing indistinguishable from foreign');
Fixture::$user=0;
check(errorIs($service->customer($id),'wholesale_login_required'), 'Anonymous quote denial');
Fixture::$user=1;Fixture::$staff=true;
$sent2=$service->change($id,3,'send',null);
check(count($service->customer($id)['quotes'])===2, 'Sent revisions retained in history');
Fixture::$failWrite=true;
check(errorIs($service->change($id,4,'save',$input),'wholesale_quote_unavailable'), 'Failed write no acknowledgement');
Fixture::$failWrite=false;
check(count($service->staffRead($id)['quote']['versions'])===4, 'Failed save preserves state');
Fixture::$failRead=true;
check(errorIs($service->customer($id),'wholesale_enquiry_unavailable'), 'Enquiry read outage fails closed');
Fixture::$failRead=false;
$db->available=false;
check(errorIs($service->change($id,4,'save',$input),'wholesale_save_conflict'), 'Lock failure writes nothing');
$db->available=true;
check($db->locks===[], 'Locks released on every previous result');
Fixture::$throwAfterWrite=true;
try { $service->change($id,4,'save',$input); check(false,'Expected uncertain post-hook'); } catch (RuntimeException $e) { check(true,'Uncertain write observed'); }
check(count($service->staffRead($id)['quote']['versions'])===5, 'Uncertain write persisted complete document');
check(errorIs($service->change($id,4,'save',$input),'wholesale_quote_conflict'), 'Uncertain retry cannot duplicate revision');
check(count($service->staffRead($id)['quote']['versions'])===5, 'Reconciled version count stable');
$quoteId=$draft['id'];$stored=clone Fixture::$posts[$quoteId];
$corrupt=json_decode($stored->post_content,true);$corrupt['versions'][1]['lines'][0]['floorPrice']='PRIVATE';
Fixture::$posts[$quoteId]->post_content=json_encode($corrupt);
check(errorIs($service->customer($id),'wholesale_quote_unavailable'), 'Damaged nested record never leaks extra fields');
Fixture::$posts[$quoteId]=$stored;
$duplicate=clone $stored;$duplicate->ID=9000;Fixture::$posts[9000]=$duplicate;
check(errorIs($service->customer($id),'wholesale_quote_unavailable'), 'Ambiguous quote container fails closed');
unset(Fixture::$posts[9000]);
$controller->routes();
check(count(Fixture::$routes)===1 && array_values(Fixture::$routes)[0]['methods']==='GET', 'Only customer read route exposed');
check(errorIs($controller->read(new WP_REST_Request(null,['id'=>'0'])),'wholesale_enquiry_not_found'), 'Invalid request ID');
check(!is_wp_error($controller->read(new WP_REST_Request(null,['id'=>(string)$id]))), 'Controller returns sent customer projection');
$admin=new Maruderm\Wholesale\QuoteAdmin($service,$access);
$_GET=['page'=>Maruderm\Wholesale\QuoteAdmin::SLUG,'enquiry'=>(string)$id];
$_POST=['version'=>'0','quote_action'=>'send'];
$_SERVER['REQUEST_METHOD']='GET';
$admin->handle();
check(count($service->staffRead($id)['quote']['versions'])===5, 'Admin GET never mutates');
$_SERVER['REQUEST_METHOD']='POST';Fixture::$staff=false;
try { $admin->handle(); check(false,'Expected staff denial'); } catch(RuntimeException $e) { check($e->getMessage()==='admin_denied','Admin POST staff gate'); }
Fixture::$staff=true;Fixture::$nonce=false;
try { $admin->handle(); check(false,'Expected nonce denial'); } catch(RuntimeException $e) { check($e->getMessage()==='nonce_denied','Admin POST nonce gate'); }
Fixture::$nonce=true;$admin->handle();
check(count($service->staffRead($id)['quote']['versions'])===5, 'Stale admin submit does not mutate');
check(Fixture::$retailCalls===0, 'No retail/order/stock calls');
check(count(array_filter(Fixture::$posts,fn($p)=>$p->post_type==='shop_order'))===0, 'No Woo orders persisted');
// Use the real approval-review path and an independent lock owner to model another PHP worker.
$competingApplications = new Maruderm\Wholesale\ApplicationStore(new Maruderm\Wholesale\UserLock($db, 'fixture_db'));
approved(1);
Fixture::$beforeInsert = static function () use ($competingApplications): void {
    check(errorIs($competingApplications->review(1, 'revoked', 'revision-1', 1), 'wholesale_save_conflict'), 'Concurrent real revocation waits/fails while Send holds customer lock');
};
$race = $service->change($id, 5, 'send', null);
check(!is_wp_error($race) && $race['versions'][5]['status'] === 'sent' && Fixture::$meta[1][0]['status'] === 'approved', 'Send cannot persist after successful interleaved revocation');
$revoked = $competingApplications->review(1, 'revoked', 'revision-1', 1);
check(!is_wp_error($revoked) && $revoked['status'] === 'revoked', 'Real revocation works after quote lock release');
$service->change($id, 6, 'save', $input);
check(errorIs($service->change($id, 7, 'send', null), 'wholesale_approval_required'), 'Successful prior revocation blocks next Send');
check(count($service->staffRead($id)['quote']['versions']) === 7, 'Denied Send appends no revision');
check(errorIs($competingApplications->review(1, 'approved', 'revision-1', 1), 'wholesale_stale_review'), 'Review still enforces revision/state');
check($db->locks === [], 'Approval and quote locks released after results');
echo 'W11 quote checks passed: '.Fixture::$count."\n";
}
