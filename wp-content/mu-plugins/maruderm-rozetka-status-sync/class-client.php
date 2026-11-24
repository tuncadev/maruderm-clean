<?php
/** Server-side credentials and bounded transport. Shipment creation authorized 2026-10-27. */
final class Maruderm_Rozetka_Status_Client
{
    private float $last_request = 0;
    private array $env = [];

    public function __construct()
    {
        foreach (['.env', 'env.local', '.env.local'] as $file) {
            $path = ABSPATH . $file;
            foreach (is_readable($path) ? file($path, FILE_IGNORE_NEW_LINES) : [] as $line) {
                if (preg_match('/^\s*(ROZETKA_(?:API|SYNC)_[A-Z_]+)\s*=\s*(.*?)\s*$/', $line, $m)) {
                    $value = $m[2];
                    if (strlen($value) >= 2 && $value[0] === '"' && substr($value, -1) === '"') {
                        $decoded = json_decode($value, true);
                        $value = is_string($decoded) ? $decoded : substr($value, 1, -1);
                    } elseif (strlen($value) >= 2 && $value[0] === "'" && substr($value, -1) === "'") {
                        $value = substr($value, 1, -1);
                    }
                    $this->env[$m[1]] = $value;
                }
            }
        }
    }

    public function crm(string $method, string $path, ?array $body = null): array
    {
        $settings = get_option('woocommerce_integration-keycrm_settings', []);
        $token = trim((string) ($settings['api_key'] ?? ''));
        if ($token === '') { throw new RuntimeException('Відсутній ключ KeyCRM'); }
        return $this->request($method, 'https://openapi.keycrm.app/v1' . $path, $token, $body);
    }

    public function order(string $id, bool $shipment = false, bool $confirmation = false): array
    {
        if (! ctype_digit($id)) { throw new RuntimeException('Некоректний номер замовлення Rozetka'); }
        $expand = $shipment ? 'delivery,payment_type,payment_status,status_payment,purchases,item_details' : '';
        if ($confirmation) { $expand .= ($expand === '' ? '' : ',') . 'status_available'; }
        return $this->marketplace('GET', '/orders/' . $id . ($expand === '' ? '' : '?expand=' . $expand));
    }

    /** Only the documented Marketplace shipment routes; never arbitrary marketplace writes. */
    public function delivery(string $method, string $path, ?array $body = null): array
    {
        $read = $method === 'GET' && preg_match('~^/delivery-rozetka/(settings|get-user-info/\d+|ttn-list\?order_id=\d+)$~D', $path);
        if (! $read && ! ($method === 'POST' && $path === '/delivery-rozetka/create-order-ttn')) {
            throw new InvalidArgumentException('Недозволена операція доставки Rozetka');
        }
        return $this->marketplace($method, $path, $body);
    }

    private function marketplace(string $method, string $path, ?array $body = null): array
    {
        $token = (string) get_transient('maruderm_rozetka_status_token');
        if ($token === '') { $token = $this->value('ROZETKA_API_ACCESS_TOKEN'); }
        if ($token === '') { $token = $this->login(); }
        try {
            $response = $this->request($method, $this->base() . $path, $token, $body);
        } catch (RuntimeException $e) {
            if ($method !== 'GET' || $e->getCode() !== 401) { throw $e; }
            $response = ['success' => false];
        }
        // Rozetka may return an expired-session error in an HTTP 200 envelope.
        if ($method === 'GET' && ($response['success'] ?? false) !== true) {
            $response = $this->request('GET', $this->base() . $path, $this->login());
        }
        if (($response['success'] ?? false) !== true || ! is_array($response['content'] ?? null)) {
            throw new RuntimeException('Некоректна відповідь Rozetka');
        }
        return $response['content'];
    }

    private function login(): string
    {
        $username = $this->value('ROZETKA_SYNC_USERNAME');
        $password = $this->value('ROZETKA_SYNC_PASSWORD');
        if ($username === '' || $password === '') { throw new RuntimeException('Відсутні облікові дані Rozetka'); }
        $result = $this->request('POST', $this->base() . '/sites', '', [
            'username' => $username, 'password' => base64_encode($password),
        ]);
        $token = (string) ($result['content']['access_token'] ?? '');
        if ($token === '') { throw new RuntimeException('Не вдалося авторизуватися в Rozetka'); }
        set_transient('maruderm_rozetka_status_token', $token, 12 * HOUR_IN_SECONDS);
        return $token;
    }

    private function value(string $key): string
    {
        $value = getenv($key);
        return trim((string) ($value === false ? ($this->env[$key] ?? '') : $value));
    }

    private function base(): string
    {
        $base = rtrim($this->value('ROZETKA_API_BASE_URL'), '/');
        if (! in_array($base, ['https://api-seller.rozetka.com.ua', 'https://api.seller.rozetka.com.ua'], true)) {
            throw new RuntimeException('Не дозволена адреса API Rozetka');
        }
        return $base;
    }

    private function request(string $method, string $url, string $token, ?array $body = null): array
    {
        if (get_transient('maruderm_rozetka_status_backoff')) {
            throw new RuntimeException('API HTTP 429: очікування перед повторною перевіркою', 429);
        }
        $wait = 1.1 - (microtime(true) - $this->last_request);
        if ($wait > 0) { usleep((int) ($wait * 1000000)); }
        $this->last_request = microtime(true);
        $args = ['method' => $method, 'timeout' => 20, 'redirection' => 0,
            'headers' => ['Accept' => 'application/json', 'Content-Language' => 'uk']];
        if ($token !== '') { $args['headers']['Authorization'] = 'Bearer ' . $token; }
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }
        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) { throw new RuntimeException('Помилка з’єднання з API'); }
        $code = wp_remote_retrieve_response_code($response);
        if ($code === 429) {
            $retry = (string) wp_remote_retrieve_header($response, 'retry-after');
            $seconds = ctype_digit($retry) ? (int) $retry : max(0, (int) strtotime($retry) - time());
            set_transient('maruderm_rozetka_status_backoff', true, max(300, $seconds));
        }
        if ($code < 200 || $code >= 300) { throw new RuntimeException('API HTTP ' . $code, $code); }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (! is_array($data)) { throw new RuntimeException('Некоректна відповідь API'); }
        return $data;
    }
}
