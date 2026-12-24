<?php
/** Server-side EVA Merchant API and KeyCRM transport. Credentials never leave the server or reach logs. */
final class Maruderm_Eva_Order_Client
{
    private const EVA_BASE = 'https://merchant-api.eva.ua/api/v1';
    private const ACCESS = 'maruderm_eva_order_sync_access';
    private const REFRESH = 'maruderm_eva_order_sync_refresh';
    private const BACKOFF = 'maruderm_eva_order_sync_backoff';
    // EVA sits behind Cloudflare, which rejects requests without an identifiable client.
    private const USER_AGENT = 'Maruderm-KeyCRM-Sync/1.0 (+https://maruderm.com.ua)';

    private float $last_request = 0;
    private array $env = [];

    public function __construct()
    {
        foreach (['.env', 'env.local', '.env.local'] as $file) {
            $path = ABSPATH . $file;
            foreach (is_readable($path) ? file($path, FILE_IGNORE_NEW_LINES) : [] as $line) {
                if (preg_match('/^\s*(EVA_API_[A-Z_]+)\s*=\s*(.*?)\s*$/', $line, $m)) {
                    $this->env[$m[1]] = trim($m[2], "\"'");
                }
            }
        }
    }

    public function crm(string $method, string $path, ?array $body = null, ?callable $beforeDispatch = null): array
    {
        $settings = get_option('woocommerce_integration-keycrm_settings', []);
        $token = trim((string) ($settings['api_key'] ?? ''));
        if ($token === '') { throw new RuntimeException('Відсутній ключ KeyCRM'); }
        return $this->request($method, 'https://openapi.keycrm.app/v1' . $path, $token, $body, $beforeDispatch);
    }

    /** EVA wraps every payload in {success, message, data, pagination}; return the envelope. */
    public function eva(string $method, string $path, ?array $body = null, ?callable $beforeDispatch = null): array
    {
        $token = (string) get_transient(self::ACCESS);
        if ($token === '') { $token = $this->authenticate(); }
        try {
            $response = $this->request($method, self::EVA_BASE . $path, $token, $body, $beforeDispatch);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 401) { throw $e; }
            $response = $this->request($method, self::EVA_BASE . $path, $this->authenticate(), $body, $beforeDispatch);
        }
        if (($response['success'] ?? false) !== true || ! array_key_exists('data', $response)) {
            throw new RuntimeException('Некоректна відповідь EVA');
        }
        return $response;
    }

    private function authenticate(): string
    {
        delete_transient(self::ACCESS);
        $refresh = (string) get_option(self::REFRESH, '');
        $data = [];
        if ($refresh !== '') {
            try {
                $data = $this->request('POST', self::EVA_BASE . '/token/refresh', '', ['refresh' => $refresh])['data'] ?? [];
            } catch (RuntimeException $e) {
                if ($e->getCode() === 429) { throw $e; }
                $data = [];
            }
        }
        if (empty($data['access'])) {
            $username = $this->value('EVA_API_USERNAME');
            $password = $this->value('EVA_API_PASSWORD');
            if ($username === '' || $password === '') { throw new RuntimeException('Відсутні облікові дані EVA'); }
            $data = $this->request('POST', self::EVA_BASE . '/token', '', ['username' => $username, 'password' => $password])['data'] ?? [];
        }
        $access = (string) ($data['access'] ?? '');
        if ($access === '') { throw new RuntimeException('Не вдалося авторизуватися в EVA'); }
        // Access tokens live one day and refresh tokens seven; each refresh rotates the refresh token.
        set_transient(self::ACCESS, $access, 23 * HOUR_IN_SECONDS);
        if (! empty($data['refresh'])) { update_option(self::REFRESH, (string) $data['refresh'], false); }
        return $access;
    }

    private function value(string $key): string
    {
        $value = getenv($key);
        return trim((string) ($value === false ? ($this->env[$key] ?? '') : $value));
    }

    private function request(string $method, string $url, string $token, ?array $body = null, ?callable $beforeDispatch = null): array
    {
        if (get_transient(self::BACKOFF)) {
            throw new RuntimeException('API HTTP 429: очікування перед повторною перевіркою', 429);
        }
        $wait = 1.1 - (microtime(true) - $this->last_request);
        if ($wait > 0) { usleep((int) ($wait * 1000000)); }
        $this->last_request = microtime(true);
        $args = ['method' => $method, 'timeout' => 20, 'redirection' => 0,
            'headers' => ['Accept' => 'application/json', 'User-Agent' => self::USER_AGENT]];
        if ($token !== '') { $args['headers']['Authorization'] = 'Bearer ' . $token; }
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }
        if ($beforeDispatch !== null) { $beforeDispatch(); }
        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) { throw new RuntimeException('Помилка з’єднання з API'); }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code === 429) {
            $retry = (string) wp_remote_retrieve_header($response, 'retry-after');
            $seconds = ctype_digit($retry) ? (int) $retry : max(0, (int) strtotime($retry) - time());
            set_transient(self::BACKOFF, true, max(300, $seconds));
        }
        if ($code < 200 || $code >= 300) { throw new RuntimeException('API HTTP ' . $code, $code); }
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        if (! is_array($data)) { throw new RuntimeException('Некоректна відповідь API'); }
        return $data;
    }
}
