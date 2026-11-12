<?php
if (! defined('ABSPATH')) { exit; }

class Maruderm_Checkbox_Shift_Client
{
    private string $token = '';
    public function __construct(private Maruderm_Checkbox_Shift_Config $config) {}

    public function register(): array { return $this->request('GET', '/cash-registers/info'); }

    public function latestShift(): ?array
    {
        $response = $this->request('GET', '/cash-registers/shifts?desc=true&limit=1&offset=0');
        if (! isset($response['results']) || ! is_array($response['results'])) { throw new RuntimeException('invalid_shift_history'); }
        $shift = $response['results'][0] ?? null;
        if ($shift !== null && (! is_array($shift) || ! is_string($shift['id'] ?? null) || $shift['id'] === '')) {
            throw new RuntimeException('invalid_shift_history');
        }
        return $shift;
    }

    public function history(DateTimeImmutable $now): array
    {
        $query = ['from_date' => $now->setTime(0, 0)->format(DATE_ATOM),
            'to_date' => $now->setTime(23, 59, 59)->format(DATE_ATOM), 'limit' => 50, 'offset' => 0];
        $response = $this->request('GET', '/cash-registers/shifts?' . http_build_query($query));
        if (! isset($response['results']) || ! is_array($response['results'])) { throw new RuntimeException('invalid_shift_history'); }
        return $response['results'];
    }

    public function signIn(): void
    {
        $result = $this->request('POST', '/cashier/signinPinCode', ['pin_code' => $this->config->value('CHECKBOX_SHIFT_PIN_CODE')]);
        if (! is_string($result['access_token'] ?? null) || $result['access_token'] === '') { throw new RuntimeException('invalid_cashier_token'); }
        $this->token = $result['access_token'];
    }

    public function shift(string $id): array { return $this->request('GET', '/shifts/' . rawurlencode($id)); }
    public function open(string $id): array { return $this->request('POST', '/shifts', ['id' => $id]); }

    private function request(string $method, string $path, ?array $body = null): array
    {
        // Defense in depth: no code path, including direct client calls, can use live APIs from local.
        if (! $this->config->production() || ! $this->config->enabled() || $this->config->missing() !== []) {
            throw new RuntimeException('live_api_disabled');
        }
        $headers = ['Accept' => 'application/json', 'X-License-Key' => $this->config->value('CHECKBOX_SHIFT_LICENSE_KEY'),
            'X-Client-Name' => 'Maruderm WordPress shift opener', 'X-Client-Version' => '1.0'];
        if ($this->token !== '') { $headers['Authorization'] = 'Bearer ' . $this->token; }
        $args = ['method' => $method, 'timeout' => 20, 'redirection' => 0, 'sslverify' => true, 'headers' => $headers];
        if ($body !== null) { $args['headers']['Content-Type'] = 'application/json'; $args['body'] = wp_json_encode($body); }
        // No X-Device-ID: preserve Checkbox's existing automatic closing. No close/receipt endpoints exist here.
        $response = wp_remote_request('https://api.checkbox.in.ua/api/v1' . $path, $args);
        if (is_wp_error($response)) { throw new RuntimeException('checkbox_transport_error'); }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) { throw new RuntimeException('checkbox_http_' . $code); }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (! is_array($data)) { throw new RuntimeException('invalid_checkbox_response'); }
        return $data;
    }
}
