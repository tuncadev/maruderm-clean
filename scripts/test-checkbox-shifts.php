<?php
/** Focused offline fiscal-safety checks. No WordPress boot, credentials or network. */
define('ABSPATH', dirname(__DIR__) . '/');
define('WP_CONTENT_DIR', dirname(__DIR__) . '/tmp/checkbox-test-content');
require_once ABSPATH . 'wp-content/mu-plugins/maruderm-checkbox-shifts/class-config.php';
require_once ABSPATH . 'wp-content/mu-plugins/maruderm-checkbox-shifts/class-client.php';
require_once ABSPATH . 'wp-content/mu-plugins/maruderm-checkbox-shifts/class-opener.php';
require_once ABSPATH . 'wp-content/mu-plugins/maruderm-checkbox-shifts/class-monitor.php';
require_once ABSPATH . 'wp-content/mu-plugins/maruderm-checkbox-shifts/class-admin.php';

$checks = 0; $options = []; $logs = []; $httpCalls = []; $home = 'https://wp.maruderm.com.ua';
$httpStatus = 200; $httpBody = '{}';
$transients = []; $canManage = false; $validNonce = false;
function check(bool $ok, string $message): void { ++$GLOBALS['checks']; if (! $ok) { throw new RuntimeException($message); } }
function home_url(): string { return $GLOBALS['home']; }
function untrailingslashit(string $value): string { return rtrim($value, '/'); }
function get_option(string $key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
function update_option(string $key, $value, bool $autoload = false): bool { $GLOBALS['options'][$key] = $value; return true; }
function wp_mkdir_p(string $path): bool { return is_dir($path) || mkdir($path, 0770, true); }
function wp_json_encode($value, int $flags = 0): string { return json_encode($value, $flags); }
function wc_get_logger(): object { return new class { public function log($level, $code, $context): void { $GLOBALS['logs'][] = [$level, $code]; } }; }
function is_wp_error($value): bool { return false; }
function wp_remote_request($url, $args): array { $GLOBALS['httpCalls'][] = [$url, $args]; return []; }
function wp_remote_retrieve_response_code($response): int { return $GLOBALS['httpStatus']; }
function wp_remote_retrieve_body($response): string { return $GLOBALS['httpBody']; }
function get_transient(string $key) { return $GLOBALS['transients'][$key] ?? false; }
function set_transient(string $key, $value, int $ttl): bool { $GLOBALS['transients'][$key] = $value; return true; }
function current_user_can(string $capability): bool { return $GLOBALS['canManage'] && $capability === 'manage_options'; }
function get_user_locale(): string { return 'uk'; }
function wp_die(...$args): void { throw new RuntimeException('forbidden'); }
function check_admin_referer(string $action): void { if (! $GLOBALS['validNonce']) { throw new RuntimeException('invalid_nonce'); } }

class FakeCheckbox extends Maruderm_Checkbox_Shift_Client
{
    public array $calls = [];
    public array $info = ['id' => 'register-1', 'fiscal_number' => '4000000001', 'has_shift' => false, 'offline_mode' => false, 'stay_offline' => false, 'is_test' => false];
    public array $rows = [];
    public ?array $latest = null;
    public string $status = 'OPENED';
    public bool $timeout = false;
    public string $returnedRegister = 'register-1';
    public ?string $openedAt = '2026-11-02T00:30:01+02:00';
    public function register(): array { $this->calls[] = 'register'; return $this->info; }
    public function history(DateTimeImmutable $now): array { $this->calls[] = 'history'; return $this->rows; }
    public function latestShift(): ?array { $this->calls[] = 'latest'; return $this->latest; }
    public function signIn(): void { $this->calls[] = 'signin'; }
    public function open(string $id): array { $this->calls[] = 'open'; if ($this->timeout) { throw new RuntimeException('checkbox_transport_error'); } return ['id' => $id]; }
    public function shift(string $id): array { $this->calls[] = 'shift'; return ['id' => $id, 'status' => $this->status, 'opened_at' => $this->openedAt, 'cash_register' => ['id' => $this->returnedRegister]]; }
}

$values = ['ENV' => 'prod', 'CHECKBOX_SHIFT_ENABLED' => 'true', 'CHECKBOX_SHIFT_LICENSE_KEY' => 'license-fixture',
    'CHECKBOX_SHIFT_PIN_CODE' => 'pin-fixture', 'CHECKBOX_SHIFT_FISCAL_NUMBER' => '4000000001'];
$config = new Maruderm_Checkbox_Shift_Config($values);
$now = new DateTimeImmutable('2026-11-02 00:30:00', new DateTimeZone('Europe/Kyiv'));
function fixture(?Maruderm_Checkbox_Shift_Config $config = null): array {
    $GLOBALS['options'] = []; $GLOBALS['logs'] = []; $GLOBALS['transients'] = [];
    $config ??= $GLOBALS['config']; $client = new FakeCheckbox($config);
    return [new Maruderm_Checkbox_Shift_Opener($config, $client), $client];
}
[$runner, $client] = fixture();
check($runner->run(true, $now)['status'] === 'dry_run' && $client->calls === [] && $options === [], 'Dry-run has no API/state effects');
check($runner->run(false, $now->setTime(0, 29))['status'] === 'not_due' && $client->calls === [], 'No early opening');
check($runner->run(false, $now)['status'] === 'opened', '00:30 opening confirmed');
check(count(array_filter($client->calls, fn ($call) => $call === 'open')) === 1, 'Exactly one opening POST');
$state = get_option($config->stateKey());
check(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-8[0-9a-f]{3}-[0-9a-f]{12}$/', $state['id']) === 1, 'Stable valid UUID');
check($runner->run(false, $now)['status'] === 'already_handled', 'Repeated cron tick skips');

[$runner, $client] = fixture(); $client->timeout = true;
check($runner->run(false, $now)['code'] === 'checkbox_transport_error', 'Lost response reported');
check(get_option($config->stateKey())['complete'] === false, 'Intent persisted before ambiguous POST');
$client->timeout = false;
check($runner->run(false, $now)['status'] === 'opened', 'Lost response reconciled by exact ID');
check(count(array_filter($client->calls, fn ($call) => $call === 'open')) === 1, 'Opening never retried after timeout');

[$runner, $client] = fixture(); $client->status = 'CREATED';
check($runner->run(false, $now)['status'] === 'pending', '202 asynchronous state is not success');
check($runner->run(false, $now->setTime(1, 0))['code'] === 'opening_confirmation_overdue', 'Unconfirmed signing past the opening window requires operator attention');
$client->status = 'OPENED'; check($runner->run(false, $now->setTime(1, 5))['status'] === 'opened', 'Pending reads may finish after opening window');
check(count(array_filter($client->calls, fn ($call) => $call === 'open')) === 1, 'Pending read does not repeat POST');

[$runner, $client] = fixture(); $client->status = 'CLOSED'; $client->openedAt = null;
check($runner->run(false, $now)['code'] === 'opening_rejected', 'Failed fiscal opening is an error, not a successful closed shift');
check($runner->run(false, $now)['code'] === 'opening_rejected', 'Rejected opening remains visible on subsequent ticks');
check(count(array_filter($client->calls, fn ($call) => $call === 'open')) === 1, 'Rejected opening is never retried');
[$runner, $client] = fixture(); $client->status = 'CLOSED';
check($runner->run(false, $now)['status'] === 'closed', 'Previously opened and subsequently closed shift is reconciled');

foreach (['OPENED', 'CLOSED'] as $status) {
    [$runner, $client] = fixture(); $client->rows = [['status' => $status, 'created_at' => '2026-11-02T00:10:00+02:00']];
    check($runner->run(false, $now)['status'] === 'existing_shift' && ! in_array('open', $client->calls, true), 'Existing or closed shift not reopened');
}
[$runner, $client] = fixture(); $client->info['has_shift'] = true;
check($runner->run(false, $now)['code'] === 'previous_shift_still_open', 'Previous day active shift blocks opening');
[$runner, $client] = fixture();
check($runner->run(false, $now->setTime(1, 0))['code'] === 'opening_window_missed' && ! in_array('open', $client->calls, true), 'Missed window cannot create late shift');
foreach (['fiscal_number' => 'wrong', 'offline_mode' => true, 'is_test' => true] as $key => $value) {
    [$runner, $client] = fixture(); $client->info[$key] = $value;
    check($runner->run(false, $now)['code'] === 'register_verification_failed' && ! in_array('signin', $client->calls, true), 'Wrong/offline/test register blocked before sign-in');
}
[$runner, $client] = fixture(); $client->returnedRegister = 'wrong';
check($runner->run(false, $now)['code'] === 'shift_identity_mismatch', 'Wrong-register response is not success');
[$runner, $client] = fixture(new Maruderm_Checkbox_Shift_Config(array_replace($values, ['CHECKBOX_SHIFT_ENABLED' => 'false'])));
check($runner->run(false, $now)['status'] === 'disabled' && $client->calls === [], 'Disabled by configuration');
[$runner, $client] = fixture(new Maruderm_Checkbox_Shift_Config(array_replace($values, ['ENV' => 'local'])));
check($runner->run(false, $now)['code'] === 'local_execution_blocked' && $client->calls === [], 'ENV=local blocks all calls');
$home = 'https://maruderm.dev'; [$runner, $client] = fixture();
check($runner->run(false, $now)['code'] === 'local_execution_blocked' && $client->calls === [], 'Cloned production config cannot run on local URL');
$real = new Maruderm_Checkbox_Shift_Client($config);
try { $real->open('fixture'); check(false, 'Direct client should reject local'); }
catch (RuntimeException $error) { check($error->getMessage() === 'live_api_disabled' && $httpCalls === [], 'Direct API client also fails closed'); }
$home = 'https://wp.maruderm.com.ua';
[$runner, $client] = fixture();
$lock = fopen(WP_CONTENT_DIR . '/cache/maruderm-checkbox-shifts.lock', 'c'); flock($lock, LOCK_EX);
check($runner->run(false, $now)['status'] === 'locked' && $client->calls === [], 'Concurrent worker blocked');
flock($lock, LOCK_UN); fclose($lock);
check(! str_contains(json_encode($logs), 'pin-fixture') && ! str_contains(json_encode($logs), 'license-fixture'), 'Logs contain no credentials');

// Exercise the real transport against the in-process HTTP stub: no network is possible.
$httpBody = '{"access_token":"token-fixture"}'; $real = new Maruderm_Checkbox_Shift_Client($config);
$real->signIn(); $httpBody = '{}'; $real->open('id-fixture');
[$url, $args] = $httpCalls[count($httpCalls) - 1];
check($url === 'https://api.checkbox.in.ua/api/v1/shifts' && $args['method'] === 'POST', 'Only intended opening endpoint');
check(json_decode($args['body'], true) === ['id' => 'id-fixture'], 'Opening does not change closing time');
check(! isset($args['headers']['X-Device-ID']), 'No device marker interfering with native closing');
check($args['sslverify'] === true && $args['redirection'] === 0, 'TLS and redirect safeguards');
check($args['headers']['Authorization'] === 'Bearer token-fixture', 'Cashier authentication applied');
$httpStatus = 429;
try { $real->open('id-fixture'); check(false, 'Rate-limit must not look successful'); }
catch (RuntimeException $error) { check($error->getMessage() === 'checkbox_http_429', 'Rate-limit reports sanitized error without response payload'); }
$httpStatus = 200; $httpBody = '{"results":[]}'; $real->history($now);
[$url] = $httpCalls[count($httpCalls) - 1]; parse_str(parse_url($url, PHP_URL_QUERY), $query);
check($query['from_date'] === '2026-11-02T00:00:00+02:00' && $query['to_date'] === '2026-11-02T23:59:59+02:00', 'History uses the Kyiv calendar day');
$real->history(new DateTimeImmutable('2026-07-02T00:30:00+03:00'));
[$url] = $httpCalls[count($httpCalls) - 1]; parse_str(parse_url($url, PHP_URL_QUERY), $query);
check(str_ends_with($query['from_date'], '+03:00'), 'Summer DST offset follows Kyiv');
$disabled = new Maruderm_Checkbox_Shift_Config([]); [$runner, $client] = fixture($disabled);
check($runner->run(false, $now)['status'] === 'disabled' && count($disabled->missing()) === 3, 'Fresh install is disabled and identifies missing fields');

// Configurable schedules must not cause an immediate or repeated opening on the edit day.
[$runner, $client] = fixture();
check($config->saveOpeningTime('13:35', $now), 'Administrator schedule can be persisted');
check($config->openingTime($now) === '00:30', 'Schedule edit leaves today unchanged');
$nextDay = $now->modify('+1 day')->setTime(13, 35);
check($config->openingTime($nextDay) === '13:35', 'Schedule edit starts on next Kyiv day');
check($runner->run(false, $nextDay->setTime(13, 34))['status'] === 'not_due' && $client->calls === [], 'Custom schedule cannot open early');
check($runner->run(false, $nextDay)['status'] === 'opened', 'Custom minute opens during its window');
check($runner->run(false, $nextDay->setTime(13, 36))['status'] === 'already_handled', 'Custom schedule retains duplicate protection');
foreach (['24:00', '9:00', '00:60', '12:30:00', "00:30\n", '<script>'] as $invalid) {
    $saved = $options;
    check(! $config->saveOpeningTime($invalid, $now) && $options === $saved, 'Invalid time is rejected without mutation');
}
check($config->saveOpeningTime('23:50', $now), 'Late schedule accepted');
check($config->windowEnd($nextDay)->format('Y-m-d H:i') === '2026-11-04 00:00', 'Late window ends at fiscal midnight');
check($config->saveOpeningTime('00:45', $now) && $config->openingTime($now) === '00:30', 'Repeated same-day edits preserve today');
check($config->openingAt(new DateTimeImmutable('2026-07-02 00:00:00', new DateTimeZone('Europe/Kyiv')))->format('P') === '+03:00', 'Editable schedules preserve Kyiv DST');

[$runner, $client] = fixture(); $client->latest = ['id' => 'old-open', 'status' => 'OPENED'];
check($runner->run(false, $now)['code'] === 'previous_shift_still_open' && ! in_array('open', $client->calls, true), 'False register summary cannot hide a previous open shift');
[$runner, $client] = fixture(); $client->latest = ['id' => 'old-pending', 'status' => 'CREATED'];
check($runner->run(false, $now)['code'] === 'shift_transition_in_progress', 'Unfinished prior shift prevents a new opening');
[$runner, $client] = fixture(); $client->latest = ['id' => 'closed', 'status' => 'CLOSED', 'created_at' => '2026-11-02T00:10:00+02:00'];
check($runner->run(false, $now)['code'] === 'shift_history_inconsistent' && ! in_array('open', $client->calls, true), 'Inconsistent provider history fails closed');

[$runner, $client] = fixture(); $client->latest = ['id' => 'exact-live-shift'];
$monitor = new Maruderm_Checkbox_Shift_Monitor($config, $client);
$snapshot = $monitor->snapshot();
check($snapshot['available'] && $snapshot['status'] === 'OPENED', 'Admin status uses exact shift despite false register summary');
check(! in_array('open', $client->calls, true) && $options === [], 'Reading admin status cannot open shift or alter opening state');
$calls = $client->calls; $monitor->snapshot();
check($calls === $client->calls, 'Status refresh uses bounded cache');
check(! str_contains(json_encode($snapshot), 'pin-fixture') && ! str_contains(json_encode($snapshot), 'license-fixture'), 'Admin snapshot contains no credentials');
[$runner, $client] = fixture(); $client->latest = ['id' => 'other-register']; $client->returnedRegister = 'wrong';
check(! (new Maruderm_Checkbox_Shift_Monitor($config, $client))->snapshot()['available'], 'Admin refuses wrong-register status');
$home = 'https://maruderm.dev'; [$runner, $client] = fixture();
check(! (new Maruderm_Checkbox_Shift_Monitor($config, $client))->snapshot()['available'] && $client->calls === [], 'Local admin cannot call fiscal API');
$home = 'https://wp.maruderm.com.ua';
check(Maruderm_Checkbox_Shift_Monitor::scheduler()['health'] === 'unknown', 'No heartbeat is not an active cron claim');
Maruderm_Checkbox_Shift_Monitor::record(['status' => 'already_handled', 'untrusted' => 'pin-fixture']);
$heartbeat = get_option(Maruderm_Checkbox_Shift_Monitor::HEARTBEAT_OPTION);
check(Maruderm_Checkbox_Shift_Monitor::scheduler($heartbeat['at'] + 60)['health'] === 'active', 'Recent CLI run confirms activity');
check(Maruderm_Checkbox_Shift_Monitor::scheduler($heartbeat['at'] + 181)['health'] === 'stale', 'Missing subsequent ticks show stale cron');
check(! isset($heartbeat['untrusted']), 'Heartbeat retains only safe status fields');
$admin = new Maruderm_Checkbox_Shift_Admin(); $saved = $options;
$admin->render();
check($saved === $options, 'Unauthorized page render has no effects');
foreach (['save', 'refresh'] as $method) {
    try { $admin->$method(); check(false, 'Unauthorized handler should stop'); }
    catch (RuntimeException $error) { check($error->getMessage() === 'forbidden' && $options === $saved, 'Unauthorized action denied before mutation'); }
    $canManage = true;
    try { $admin->$method(); check(false, 'Missing nonce should stop'); }
    catch (RuntimeException $error) { check($error->getMessage() === 'invalid_nonce' && $options === $saved, 'Administrator action still requires nonce'); }
    $canManage = false;
}

echo "PASS: $checks offline Checkbox shift checks\n";
