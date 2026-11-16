<?php
/** Offline W13 actual mutation paths, event fencing and private mail checks. No live transport or WordPress. */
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
    public static array $options = [];
    public static array $scheduled = [];
    public static array $mail = [];
    public static string $locale = "uk";
    public static string $mailResult = "ok";
    public static ?string $failState = null;
    public static ?string $throwState = null;
    public static bool $throwAfterOption = false;
    public static bool $scheduleFails = false;
    public static bool $optionFails = false;
    public static ?Closure $duringMail = null;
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
    public string $options = "fixture_options";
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
function wp_cache_delete(int|string $id, string $group): void {}
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function current_user_can(string $cap): bool { return Fixture::$staff; }
function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
function wp_slash(mixed $value): mixed { return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value); }
function wp_unslash(mixed $value): mixed { return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
function sanitize_text_field(string $value): string {return trim(strip_tags($value));}
function add_user_meta(int $id, string $key, mixed $value, bool $unique): bool {
    if (isset(Fixture::$meta[$id])) {return false;}
    Fixture::$meta[$id]=[wp_unslash($value)];return true;
}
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
function get_user_locale(mixed $user = null): string { return Fixture::$locale; }
function wp_die(string $message, string $title, array $options): never { throw new RuntimeException('admin_denied'); }
function check_admin_referer(string $action): void {
    check($action === 'maruderm_wholesale_notification_' . $_POST['event'], 'Event-bound retry nonce');
    if (!Fixture::$nonce) { throw new RuntimeException('nonce_denied'); }
}
function wc_create_order(): never { Fixture::$retailCalls++; throw new RuntimeException('Retail creation forbidden'); }
function wc_reduce_stock_levels(): never { Fixture::$retailCalls++; throw new RuntimeException('Stock mutation forbidden'); }
function check(bool $value, string $why): void { if (! $value) { throw new RuntimeException($why); } Fixture::$count++; }
function errorIs(mixed $value, string $code): bool { return $value instanceof WP_Error && $value->code === $code; }
function business(int $id): array { return ['company' => 'Company ' . $id, 'contactName' => 'Ірина', 'phone' => '+380501234567', 'website' => '', 'taxId' => '']; }
function approved(int $id, string $status = 'approved'): void { Fixture::$meta[$id] = [['status' => $status, 'revision' => 'revision-' . $id, 'business' => business($id), 'submittedAt' => gmdate('c'), 'reviewedAt' => gmdate('c')]]; }

require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-user-lock.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-application-store.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-access-policy.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-enquiry-repository.php';

require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-quote-repository.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-quote-service.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-quote-controller.php';

require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-quote-admin.php';


require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-enquiry-service.php';

function get_option(string $key, mixed $default = false): mixed { return Fixture::$options[$key] ?? $default; }
function add_option(string $key, mixed $value, mixed $deprecated = '', bool $autoload = false): bool {
    check($autoload === false, 'Event must not autoload');
    if (Fixture::$optionFails || isset(Fixture::$options[$key])) {return false;}
    Fixture::$options[$key] = $value; return true;
}
function update_option(string $key, mixed $value, bool $autoload = false): bool {
    if (is_array($value) && ($value['state'] ?? null) === Fixture::$throwState) {
        Fixture::$throwState = null;
        if (Fixture::$throwAfterOption) {Fixture::$options[$key] = $value;}
        throw new RuntimeException('SECRET OPTION RECEIPT TRACE');
    }
    if (Fixture::$optionFails || (is_array($value) && ($value['state'] ?? null) === Fixture::$failState)) {return false;}
    Fixture::$options[$key] = $value; return true;
}
function wp_next_scheduled(string $hook, array $args): bool {return isset(Fixture::$scheduled[$args[0]]);}
function wp_schedule_single_event(int $time, string $hook, array $args, bool $error): bool {
    if (Fixture::$scheduleFails) {return false;}
    Fixture::$scheduled[$args[0]] = $hook; return true;
}
function is_email(string $email): string|false {return filter_var($email, FILTER_VALIDATE_EMAIL);}
function admin_url(string $path): string {return 'https://backend.example.invalid/wp-admin/' . $path;}
function wp_mail(string $to, string $subject, string $body, array $headers): bool {
    Fixture::$mail[] = compact('to','subject','body','headers');
    if (Fixture::$duringMail) { $callback = Fixture::$duringMail; Fixture::$duringMail = null; $callback(); }
    if (Fixture::$mailResult === 'throw') {throw new RuntimeException('SECRET SMTP TRACE');}
    return Fixture::$mailResult !== 'fail';
}
final class Maruderm_SMTP_Configurator {}
foreach (['config','queue','admin'] as $file) {require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-notification-' . $file . '.php';}
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-notifications.php';
if (isset($argv[1]) && str_starts_with($argv[1], 'gate:')) {
    $case = substr($argv[1], 5);
    $values = ['MARUDERM_WHOLESALE_MAIL_ENABLED'=>true,'MARUDERM_WHOLESALE_MAIL_VERIFIED'=>true,
        'MARUDERM_WHOLESALE_MAIL_AFTER'=>'2026-01-01T00:00:00Z','MARUDERM_SMTP_HOST'=>'smtp.example.invalid',
        'MARUDERM_SMTP_PORT'=>'465','MARUDERM_SMTP_USERNAME'=>'fixture','MARUDERM_SMTP_PASSWORD'=>'fixture',
        'MARUDERM_SMTP_FROM_EMAIL'=>'from@example.invalid','MARUDERM_SMTP_FROM_NAME'=>'Wholesale',
        'MARUDERM_WHOLESALE_STAFF_EMAIL'=>'staff@example.invalid'];
    if (str_starts_with($case,'missing:')) {unset($values[substr($case,8)]);}
    if ($case==='false-enabled') {$values['MARUDERM_WHOLESALE_MAIL_ENABLED']=false;}
    if ($case==='string-enabled') {$values['MARUDERM_WHOLESALE_MAIL_ENABLED']='true';}
    if ($case==='false-verified') {$values['MARUDERM_WHOLESALE_MAIL_VERIFIED']=false;}
    if ($case==='invalid-cutoff') {$values['MARUDERM_WHOLESALE_MAIL_AFTER']='2026-02-30T00:00:00Z';}
    if ($case==='invalid-port') {$values['MARUDERM_SMTP_PORT']='0';}
    if ($case==='recipient-list') {$values['MARUDERM_WHOLESALE_STAFF_EMAIL']='a@example.invalid,b@example.invalid';}
    foreach ($values as $name=>$value) {define($name,$value);}
    echo (new Maruderm\Wholesale\NotificationConfig())->ready() ? 'enabled' : 'disabled';
    exit;
}
$db = new wpdb(); Fixture::$database = $db;
$lock = new Maruderm\Wholesale\UserLock($db, 'fixture_db');
$config = new Maruderm\Wholesale\NotificationConfig();
$queue = new Maruderm\Wholesale\NotificationQueue($db);
$notifications = new Maruderm\Wholesale\Notifications($config, $queue, $lock);
$applications = new Maruderm\Wholesale\ApplicationStore($lock, $notifications);
$access = new Maruderm\Wholesale\AccessPolicy($applications);
$enquiries = new Maruderm\Wholesale\EnquiryRepository($db);
$quotes = new Maruderm\Wholesale\QuoteRepository($db);
$notifications->sources($applications, $enquiries, $quotes);
$service = new Maruderm\Wholesale\QuoteService($enquiries, $quotes, $applications, $access, $lock, $notifications);
check(!$config->ready(), 'Absent private configuration must disable transport');
$submitted=$applications->submit(3,business(3));
check(!is_wp_error($submitted) && $submitted['status']==='pending', 'Actual application submission commits with notifications disabled');
check(count(Fixture::$options)===2 && !Fixture::$mail, 'Actual submission captures separate disabled staff/customer receipts without mail');
Fixture::$options=[];
approved(1); approved(2);
$applications->get(1);
check(count(Fixture::$options) === 1, 'Approval decision event captured on canonical read');
$first = array_values(Fixture::$options)[0];
$notifications->dispatch($first['key'], true);
check(!Fixture::$mail && $queue->read($first['key'])['state'] === 'disabled', 'Manual dispatch cannot bypass disable gate');
Fixture::$locale = 'ru'; $applications->get(1);
check(count(Fixture::$options) === 1, 'Locale changes cannot duplicate same application event');
Fixture::$locale = 'uk';
foreach (['MARUDERM_WHOLESALE_MAIL_ENABLED'=>true,'MARUDERM_WHOLESALE_MAIL_VERIFIED'=>true,
    'MARUDERM_WHOLESALE_MAIL_AFTER'=>'2026-01-01T00:00:00Z','MARUDERM_SMTP_HOST'=>'smtp.example.invalid',
    'MARUDERM_SMTP_PORT'=>'465','MARUDERM_SMTP_USERNAME'=>'fixture','MARUDERM_SMTP_PASSWORD'=>'fixture',
    'MARUDERM_SMTP_FROM_EMAIL'=>'from@example.invalid','MARUDERM_SMTP_FROM_NAME'=>'Wholesale',
    'MARUDERM_WHOLESALE_STAFF_EMAIL'=>'staff@example.invalid'] as $key=>$value) {define($key,$value);}
check($config->ready(), 'Explicit verified fixture transport enables dispatch');
$notifications->dispatch($first['key']);
check(!Fixture::$mail, 'Enablement does not auto-drain disabled history');
$notifications->dispatch($first['key'], true);
check(count(Fixture::$mail) === 1 && $queue->read($first['key'])['state'] === 'submitted', 'Explicit staff retry submits once');
$notifications->dispatch($first['key'], true);
check(count(Fixture::$mail) === 1, 'Submitted event never retried');
$pending = ['status'=>'pending','revision'=>'application-2-pending','business'=>business(2),'submittedAt'=>gmdate('c'),'reviewedAt'=>null];
Fixture::$meta[2] = [$pending]; $applications->get(2);
$events = array_values(array_filter(Fixture::$options, 'is_array'));
check(count($events) === 3, 'Application receipt creates separate staff and customer events');
foreach ($events as $row) {$notifications->dispatch($row['key']);}
check(count(Fixture::$mail) === 3, 'Pending application routes exactly two recipients');
check(Fixture::$mail[1]['to'] === 'staff@example.invalid' && Fixture::$mail[2]['to'] === 'customer2@example.invalid', 'No guessed recipient fallback');
$decision = $applications->review(2, 'approved', 'application-2-pending', 1);
check(!is_wp_error($decision), 'Actual application review persists');
$decisionEvent = array_values(array_filter(Fixture::$options, fn($r)=>is_array($r)&&$r['event']['revision'] === $decision['revision']))[0];
$notifications->dispatch($decisionEvent['key']);
check(count(Fixture::$mail) === 4, 'Actual reviewed revision queues customer decision');
$catalog = new Maruderm\Wholesale\CatalogRepository();
$catalog->products[10] = ['databaseId'=>10,'sku'=>'SKU-10','name'=>'Товар 10','type'=>'simple','availability'=>['enquiryEligible'=>true,'stockStatus'=>'instock'],'presentationDatabaseId'=>10,'resolvedLanguage'=>'ru','fallbackUsed'=>false];
$enquiryService = new Maruderm\Wholesale\EnquiryService($enquiries, $catalog, $applications, $lock, $notifications);
$input = ['lines'=>[['productId'=>10,'sku'=>'SKU-10','quantity'=>10]], 'language'=>'ru', 'supportRequest'=>'PRIVATE SUPPORT'];
$enquiry = $enquiryService->submit(2,$input,'fixture-request-key-2');
check(!is_wp_error($enquiry), 'Actual enquiry mutation succeeds');
$id = $enquiry['id'];
$count = count(Fixture::$options); $enquiryService->submit(2,$input,'fixture-request-key-2');
check(count(Fixture::$options) === $count && count(Fixture::$posts) === 1, 'Idempotent enquiry retry never duplicates event or enquiry');
$enquiryEvents = array_values(array_filter(Fixture::$options, fn($r)=>is_array($r)&&str_starts_with($r['event']['kind'],'enquiry_')));
foreach ($enquiryEvents as $row) {$notifications->dispatch($row['key']);}
check(count(Fixture::$mail) === 6, 'Exactly staff plus customer enquiry acknowledgement');
check(str_contains(Fixture::$mail[5]['body'], 'https://maruderm.sale/ru/account/enquiries/' . $id), 'Russian customer authenticated wholesale detail link');
$price = ['lines'=>[['productId'=>10,'unitPrice'=>'12.50']],'currency'=>'UAH','terms'=>'PRIVATE TERMS','customerNote'=>'PRIVATE CUSTOMER NOTE','internalNote'=>'PRIVATE FLOOR','validUntil'=>''];
$draft = $service->change($id,0,'save',$price);$count=count(Fixture::$options);
check(!is_wp_error($draft), 'Actual saved draft succeeds');
$service->staffRead($id);
check(count(Fixture::$options)===$count, 'Saving/reading draft never queues quote notification');
$sent=$service->change($id,1,'send',null);
check(!is_wp_error($sent), 'Explicit saved-draft Send succeeds');
$quoteEvent=array_values(array_filter(Fixture::$options,fn($r)=>is_array($r)&&$r['event']['kind']==='quote_customer'))[0];
$notifications->dispatch($quoteEvent['key']);
check(count(Fixture::$mail)===7, 'Explicit Sent version submits one quote notification');
$service->change($id,1,'send',null);$service->staffRead($id);$notifications->dispatch($quoteEvent['key'],true);
check(count(Fixture::$mail)===7, 'Stale Send/read/retry never repeat published quote mail');
$serialized=json_encode(Fixture::$mail);
foreach (['PRIVATE FLOOR','PRIVATE TERMS','PRIVATE CUSTOMER NOTE','PRIVATE SUPPORT','12.50','token=','customer2%40'] as $secret) {check(!str_contains($serialized,$secret),'Link-only mail excludes private data ' . $secret);}
$serialized=json_encode(Fixture::$options);
check(!str_contains($serialized,'@')&&!str_contains($serialized,'PRIVATE'),'Outbox stores no mail addresses or private source copy');
// New events used to exercise transport fences independently of source mutations.
function eventFor(string $revision): array {return ['kind'=>'decision_customer','customerId'=>1,'sourceId'=>1,'revision'=>$revision,'status'=>'approved','language'=>'uk','recordedAt'=>gmdate('c')];}
function prepareEvent(string $revision): array {global $applications,$queue;Fixture::$meta[1][0]['revision']=$revision;$applications->get(1);$event=eventFor($revision);return [$queue->key($event),$event];}
[$key]=$fixture=prepareEvent('transport-failure');Fixture::$mailResult='fail';$notifications->dispatch($key);$count=count(Fixture::$mail);$notifications->dispatch($key);
check($queue->read($key)['state']==='failed'&&count(Fixture::$mail)===$count,'Failure visible and never auto-retried');
Fixture::$staff=false;$notifications->dispatch($key,true);check(count(Fixture::$mail)===$count,'Customer cannot manually retry');Fixture::$staff=true;
Fixture::$mailResult='ok';$notifications->dispatch($key,true);check($queue->read($key)['state']==='submitted','Authorized explicit retry can recover failure');
[$key]=prepareEvent('transport-exception');Fixture::$mailResult='throw';$notifications->dispatch($key);$count=count(Fixture::$mail);$notifications->dispatch($key,true);
check($queue->read($key)['state']==='uncertain'&&count(Fixture::$mail)===$count,'Thrown transport is quarantined without retry');
check(!str_contains(json_encode(Fixture::$options),'SECRET SMTP TRACE'),'No exception/provider text stored');Fixture::$mailResult='ok';
[$key]=prepareEvent('fence-failure');Fixture::$failState='submitting';$count=count(Fixture::$mail);$notifications->dispatch($key);
check(count(Fixture::$mail)===$count,'Failed durable pre-send fence cannot send');Fixture::$failState=null;
[$key]=prepareEvent('final-write-failure');Fixture::$failState='submitted';$notifications->dispatch($key);Fixture::$failState=null;$count=count(Fixture::$mail);$notifications->dispatch($key,true);
check($queue->read($key)['state']==='submitting'&&count(Fixture::$mail)===$count,'Lost final receipt remains fenced against duplicate send');
foreach ([false,true] as $afterPersistence) {
    [$key]=prepareEvent($afterPersistence ? 'thrown-final-receipt-after' : 'thrown-final-receipt-before');
    Fixture::$throwState='submitted';Fixture::$throwAfterOption=$afterPersistence;
    $before=count(Fixture::$mail);$notifications->dispatch($key);
    check(count(Fixture::$mail)===$before+1 && $queue->read($key)['state']==='uncertain','Accepted transport plus thrown final receipt remains nonretryable: '.($afterPersistence?'after':'before').' persistence');
    $notifications->dispatch($key);$notifications->dispatch($key,true);
    check(count(Fixture::$mail)===$before+1,'Automatic/manual retries cannot duplicate mail after thrown final receipt');
}
[$key]=prepareEvent('thrown-final-and-recovery-receipts');
Fixture::$throwState='submitted';Fixture::$throwAfterOption=false;Fixture::$failState='uncertain';
$before=count(Fixture::$mail);$notifications->dispatch($key);Fixture::$failState=null;
check(count(Fixture::$mail)===$before+1 && $queue->read($key)['state']==='submitting','Failed uncertainty receipt leaves durable submitting fence after accepted transport');
$notifications->dispatch($key,true);check(count(Fixture::$mail)===$before+1,'Lost final and uncertainty receipts cannot duplicate accepted mail');
check(!str_contains(json_encode(Fixture::$options),'SECRET OPTION RECEIPT TRACE'),'Thrown receipt details never enter journal');
[$key]=prepareEvent('concurrent-worker');$competing=new Maruderm\Wholesale\Notifications($config,$queue,new Maruderm\Wholesale\UserLock($db,'fixture_db'),$applications,$enquiries,$quotes);
Fixture::$duringMail=fn()=>$competing->dispatch($key,true);$count=count(Fixture::$mail);$notifications->dispatch($key);
check(count(Fixture::$mail)===$count+1,'Competing worker cannot send same event concurrently');
[$key]=prepareEvent('revoked-delay');Fixture::$meta[1][0]['status']='revoked';$count=count(Fixture::$mail);$notifications->dispatch($key);
check($queue->read($key)['state']==='suppressed'&&count(Fixture::$mail)===$count,'Superseded decision never sends delayed approval');
Fixture::$meta[2][0]['status']='revoked';$event=$quoteEvent['event'];$event['revision']='4';$queue->capture($event,true);$key=$queue->key($event);$notifications->dispatch($key);check($queue->read($key)['state']==='suppressed','Revoked account never receives queued private quote notification');
Fixture::$scheduleFails=true;[$key]=prepareEvent('schedule-failure');check($queue->read($key)['state']==='queued' && get_option(Maruderm\Wholesale\NotificationQueue::HEALTH)==='storage_failure','Scheduling failure visible without overwriting a transport receipt');Fixture::$scheduleFails=false;
$old=eventFor('old-event');$old['recordedAt']='2025-01-01T00:00:00Z';$count=count(Fixture::$options);$notifications->application(1,['status'=>'approved','revision'=>'old-event','reviewedAt'=>$old['recordedAt']]);check(count(Fixture::$options)===$count,'Enablement cutoff prevents historical backfill');
Fixture::$meta[2][0]['status']='pending';Fixture::$optionFails=true;$result=$applications->review(2,'approved',Fixture::$meta[2][0]['revision'],1);Fixture::$optionFails=false;
check(!is_wp_error($result),'Notification storage failure never duplicates or rolls back actual business decision');
check($db->locks===[]&&Fixture::$retailCalls===0,'Locks released and no retail/order/inventory side effects');
// A provider-uncertain business write is recovered from the actual persisted source,
// not replayed by issuing another Send or rebuilding an enquiry.
Fixture::$meta[2][0]['status']='approved';
$recoveryEnquiry=$enquiries->create(2,[
    'schemaVersion'=>1,'customerId'=>2,'status'=>'submitted','company'=>business(2),
    'lines'=>[['productId'=>10,'sku'=>'SKU-10','quantity'=>10,'name'=>'Товар 10']],
    'language'=>'uk','supportRequest'=>'','submittedAt'=>gmdate('c'),
    'keyHash'=>hash('sha256','recovery-key'),'requestHash'=>hash('sha256','recovery-request')]);
$recoveryId=$recoveryEnquiry['id'];$service->change($recoveryId,0,'save',$price);
Fixture::$throwAfterWrite=true;
try {$service->change($recoveryId,1,'send',null);check(false,'Uncertain post hook should throw');} catch (RuntimeException $e) {check($e->getMessage()==='PRIVATE POST HOOK DETAILS','Actual source persistence interrupted after complete write');}
$before=count(array_filter(Fixture::$options,fn($r)=>is_array($r)&&$r['event']['kind']==='quote_customer'&&$r['event']['sourceId']===$recoveryId));
check($before===0,'No event from unverified quote write');
$service->staffRead($recoveryId);
$recovered=array_values(array_filter(Fixture::$options,fn($r)=>is_array($r)&&$r['event']['kind']==='quote_customer'&&$r['event']['sourceId']===$recoveryId));
check(count($recovered)===1,'Canonical staff read reconciles the actual persisted Sent version');
$before=count(Fixture::$mail);$notifications->dispatch($recovered[0]['key']);$service->staffRead($recoveryId);$notifications->dispatch($recovered[0]['key'],true);
check(count(Fixture::$mail)===$before+1,'Recovered Sent version sends once without replaying source operation');
$keys=['MARUDERM_WHOLESALE_MAIL_ENABLED','MARUDERM_WHOLESALE_MAIL_VERIFIED','MARUDERM_WHOLESALE_MAIL_AFTER',
    'MARUDERM_SMTP_HOST','MARUDERM_SMTP_PORT','MARUDERM_SMTP_USERNAME','MARUDERM_SMTP_PASSWORD',
    'MARUDERM_SMTP_FROM_EMAIL','MARUDERM_SMTP_FROM_NAME','MARUDERM_WHOLESALE_STAFF_EMAIL'];
$cases=array_merge(array_map(fn($key)=>'missing:'.$key,$keys),['false-enabled','string-enabled','false-verified','invalid-cutoff','invalid-port','recipient-list']);
foreach ($cases as $case) {
    $output=[];$status=0;exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg('gate:'.$case),$output,$status);
    check($status===0&&implode('',$output)==='disabled','Strict enable gate '.$case);
}
$admin = new Maruderm\Wholesale\NotificationAdmin($notifications,$queue,$config,$access);
Fixture::$staff=false;
try {$admin->render();check(false,'Unauthorized journal should stop');} catch (RuntimeException $e) {check($e->getMessage()==='admin_denied','Unauthorized staff journal denied before output/data');}
$_SERVER['REQUEST_METHOD']='POST';$_POST=['event'=>$first['key']];
try {$admin->retry();check(false,'Unauthorized retry should stop');} catch (RuntimeException $e) {check($e->getMessage()==='admin_denied','Unauthorized admin retry denied');}
Fixture::$staff=true;Fixture::$nonce=false;
try {$admin->retry();check(false,'Bad nonce should stop');} catch (RuntimeException $e) {check($e->getMessage()==='nonce_denied','Retry requires exact event-bound nonce');}
check(!str_contains(file_get_contents(__DIR__.'/../wp-content/mu-plugins/maruderm-wholesale/class-notifications.php'),'wc_'),'Notification code never invokes retail commerce mail');
echo 'W13 notification assertions passed: '.Fixture::$count."\n";
}
