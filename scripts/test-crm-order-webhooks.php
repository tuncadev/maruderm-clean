<?php
/** Offline safety regressions: no WordPress bootstrap, network, store database or real credential. */
define('ABSPATH', dirname(__DIR__).'/tmp/crm-webhook-fixture/');
define('WP_CLI', true);

$site = 'https://wp.maruderm.com.ua';
$safe = false;
$responseCode = 404;
$responseBody = ['code' => 'rest_no_route'];
$requests = [];
$saves = 0;
$checks = 0;
$filters = [];

function add_filter(string $name, callable $callback, int $priority, int $arguments): void {
    global $filters; $filters[$name] = [$callback, $priority, $arguments];
}

function home_url(string $path): string { global $site; return $site.'/'; }
function user_can(int $id, string $capability): bool { return $id === 1 && $capability === 'read_private_shop_orders'; }
function wp_http_validate_url(string $url): string|false { global $safe; return $safe ? $url : false; }
function wc_get_webhook(int $id): WC_Webhook { return WC_Webhook::$records[$id]; }
function is_wp_error(mixed $response): bool { return false; }
function wp_remote_retrieve_response_code(array $response): int { return $response['status']; }
function wp_remote_retrieve_body(array $response): string { return json_encode($response['body']); }
function wp_safe_remote_post(string $url, array $args): array {
    global $requests, $responseCode, $responseBody;
    $requests[] = ['url' => $url, 'args' => $args];
    return ['status' => $responseCode, 'body' => $responseBody];
}
function update_option(): never { throw new RuntimeException('Forbidden option write.'); }
function wc_create_order(): never { throw new RuntimeException('Forbidden order write.'); }
function check(bool $condition, string $name): void {
    global $checks; ++$checks;
    if (!$condition) { throw new RuntimeException($name); }
}
function blocked(callable $operation, string $name): void {
    try { $operation(); } catch (RuntimeException) { check(true, $name); return; }
    throw new RuntimeException('Not blocked: '.$name);
}
final class WP_CLI {
    public static array $commands = [];
    public static array $output = [];
    public static function add_command(string $name, object $command): void { self::$commands[$name] = $command; }
    public static function line(string $line): void { self::$output[] = $line; }
    public static function error(string $message): never { throw new RuntimeException($message); }
}
final class WC_Data_Store {
    public static function load(string $name): self { return new self(); }
    public function search_webhooks(array $args): array { return array_keys(WC_Webhook::$records); }
}
final class WC_Webhook {
    public static array $records = [];
    private array $data = ['id' => 0, 'status' => 'paused'];
    public function __call(string $name, array $args): mixed {
        if (str_starts_with($name, 'set_')) { $this->data[substr($name, 4)] = $args[0]; return null; }
        return $this->data[substr($name, 4)] ?? null;
    }
    public function save(): void {
        global $saves; ++$saves;
        if (!$this->data['id']) { $this->data['id'] = count(self::$records) + 1; }
        self::$records[$this->data['id']] = $this;
    }
    public function deliver_ping(): bool { return true; }
}

require __DIR__.'/../wp-content/mu-plugins/maruderm-crm-order-webhooks.php';
check(count(WP_CLI::$commands) === 1 && $saves === 0 && $requests === [], 'Bootstrap is dormant and only registers CLI commands.');
check($filters['woocommerce_webhook_payload'][1] === 10 && $filters['woocommerce_webhook_payload'][2] === 4, 'Owned payload filter receives all native arguments.');
$config = new Maruderm\CrmWebhooks\Config(ABSPATH);
$registrar = new Maruderm\CrmWebhooks\Registrar($config);
$options = ['user-id' => '1'];
$secret = str_repeat('a', 64);
$plan = $registrar->plan($options);
check(in_array('callback_rejected_by_wordpress_url_safety', $plan['blockers'], true), 'URL safety blocker is visible.');
check($requests === [] && $saves === 0, 'Plan performs no delivery or database mutation.');
check(!str_contains(json_encode($plan), $secret), 'Plan never returns a secret.');
blocked(fn () => $registrar->register($options, $secret, $plan['confirmation']), 'Private URL cannot be bypassed.');
check($requests === [] && $saves === 0, 'Private callback creates nothing.');
$safe = true;
$plan = $registrar->plan($options);
blocked(fn () => $registrar->register($options, $secret, 'incorrect'), 'Exact confirmation is required.');
blocked(fn () => $registrar->register($options, 'short', $plan['confirmation']), 'Malformed secret rejected.');
blocked(fn () => $registrar->register($options, $secret, $plan['confirmation']), 'Missing receiver prevents registration.');
check($saves === 0, 'A 404 receiver creates no webhook.');
$responseCode = 401;
blocked(fn () => $registrar->register($options, $secret, $plan['confirmation']), 'Rejected signing key creates nothing.');
check($saves === 0, 'Credential probe fails before persistence.');
$responseCode = 422;
$responseBody = ['code' => 'invalid_order'];
$registered = $registrar->register($options, $secret, $plan['confirmation']);
check(count(WC_Webhook::$records) === 4, 'Exactly four native order hooks created.');
check(array_unique(array_column($registered['webhooks'], 'status')) === ['active'], 'Verified hooks activate.');
check($registered['order_writes'] === false, 'Only webhook records are written.');
$probe = $requests[0]['args'];
check($probe['sslverify'] === true && $probe['redirection'] === 0 && $probe['body'] === '{"id":0}', 'Probe keeps TLS and redirect safeguards without an order mutation.');
$before = $saves;
$registrar->register($options, $secret, $registrar->plan($options)['confirmation']);
check(count(WC_Webhook::$records) === 4 && $saves === $before, 'Retry reuses unchanged active hooks.');
blocked(fn () => $registrar->register($options, str_repeat('b', 64), $registrar->plan($options)['confirmation']), 'Credential replacement cannot happen silently.');
blocked(fn () => $registrar->plan(['user-id' => '1', 'delivery-url' => 'https://attacker.example/api/v1/webhooks/woocommerce/orders']), 'Foreign destination rejected.');
blocked(fn () => $registrar->plan(['user-id' => '1', 'delivery-url' => 'https://name:password@crm.maruderm.com.ua/api/v1/webhooks/woocommerce/orders']), 'URL credentials rejected without printing them.');
$missing = $registrar->plan(['user-id' => '999']);
check(in_array('existing_order_reader_required', $missing['blockers'], true), 'No account or permission is created.');
$site = 'https://maruderm.dev'; $safe = false; WC_Webhook::$records = [];
$local = $registrar->plan($options);
check($local['delivery_url'] === 'https://crm.maruderm.local/api/v1/webhooks/woocommerce/orders', 'Local and production callback origins stay separate.');
$site = 'https://unrelated.example';
blocked(fn () => $registrar->plan($options), 'Other sites cannot use this plugin to send order data.');
$site = 'https://wp.maruderm.com.ua';
blocked(fn () => WP_CLI::$commands['maruderm-crm-webhooks']->register([], ['secret' => $secret]), 'CLI arguments cannot carry secrets.');
check(!str_contains(implode('', WP_CLI::$output), $secret), 'CLI failure output does not expose credentials.');
$hook = new WC_Webhook();
$hook->set_topic('order.updated');
$hook->set_name(Maruderm\CrmWebhooks\Config::PREFIX.'order.updated');
$hook->save();
$original = ['id' => 42, 'billing' => ['email' => 'private@example.test'], 'meta_data' => ['private']];
$minimal = Maruderm\CrmWebhooks\Payload::minimize($original, 'order', 42, $hook->get_id());
check(array_keys($minimal) === ['id', 'event_id'] && $minimal['id'] === 42, 'Owned deliveries exclude customer and order metadata.');
$next = Maruderm\CrmWebhooks\Payload::minimize($original, 'order', 42, $hook->get_id());
check(strlen($minimal['event_id']) === 32 && $minimal['event_id'] !== $next['event_id'], 'Later order updates have distinct event bodies.');
check(Maruderm\CrmWebhooks\Payload::minimize($original, 'product', 42, $hook->get_id()) === $original, 'Other resources are unchanged.');
$hook->set_name('Unrelated integration');
check(Maruderm\CrmWebhooks\Payload::minimize($original, 'order', 42, $hook->get_id()) === $original, 'Other integrations are unchanged.');
echo 'CRM order webhook checks: '.$checks." passed.\n";
