<?php
/**
 * Keeps NovaPay WooCommerce gateway credentials in the project environment.
 *
 * Keys are PEM values: inline (quoted, possibly multi-line) or a path to a PEM
 * file. Payment type is fixed to DIRECT (owner decision 2026-10-30), and the
 * plugin's "session created" default of processing is replaced so an order is
 * only processing after NovaPay reports it paid.
 *
 * @package Maruderm
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

final class Maruderm_NovaPay_Env_Config
{
    public const GATEWAY_ID = 'novapay-gateway';

    private const SETTINGS_OPTION = 'woocommerce_novapay-gateway_settings';

    /** @var array<string, list<string>> */
    private const SETTING_ENV_KEYS = [
        'enabled' => ['NOVA_PAY_ENABLED'],
        'enabled_test_mode' => ['NOVA_PAY_TEST_MODE'],
        'novapay_gateway_merchant_id' => ['NOVA_PAY_MERCHANT_ID'],
        'novapay_gateway_public_key' => ['NOVA_PAY_PUBLIC_KEY'],
        'novapay_gateway_private_key' => ['NOVA_PAY_SECRET_KEY', 'NOVA_PAY_PRIVATE_KEY'],
        'novapay_gateway_method_title' => ['NOVA_PAY_TITLE'],
        'novapay_gateway_method_description' => ['NOVA_PAY_DESCRIPTION'],
    ];

    /** @var array<string, string> */
    private const FIXED_SETTINGS = [
        'novapay_gateway_payment_type' => 'DIRECT',
        'novapay_gateway_success_url' => '',
        'novapay_order_status_Payment-Action-created' => 'pending',
        'novapay_order_status_Payment-Action-processing' => 'pending',
        'novapay_order_status_Payment-Action-paid' => 'processing',
        'novapay_order_status_Payment-Action-expired' => 'failed',
        'novapay_order_status_Payment-Action-failed' => 'failed',
    ];

    /** @var array<string, string>|null */
    private ?array $file_values = null;

    public function register(): void
    {
        add_filter('option_' . self::SETTINGS_OPTION, [$this, 'overlaySettings']);
        add_filter('default_option_' . self::SETTINGS_OPTION, [$this, 'overlaySettings']);
        add_filter('pre_update_option_' . self::SETTINGS_OPTION, [$this, 'removeManagedSettingsBeforeSave'], 10, 2);
        add_filter('woocommerce_available_payment_gateways', [$this, 'guardAvailability'], 20);
    }

    /**
     * @param mixed $settings
     * @return array<string, mixed>
     */
    public function overlaySettings($settings): array
    {
        $settings = is_array($settings) ? $settings : [];

        foreach (self::SETTING_ENV_KEYS as $setting_key => $env_keys) {
            $found = false;
            $value = $this->settingEnvironmentValue($env_keys, $found);

            if ($found) {
                $settings[$setting_key] = $this->normalizeSetting($setting_key, $value);
            }
        }

        $settings = array_merge($settings, self::FIXED_SETTINGS);
        $settings['novapay_gateway_fail_url'] = $this->failUrl();

        return $settings;
    }

    /**
     * Environment-owned and fixed values must not be copied into the database.
     *
     * @param mixed $new_settings
     * @param mixed $old_settings
     * @return array<string, mixed>
     */
    public function removeManagedSettingsBeforeSave($new_settings, $old_settings): array
    {
        $new_settings = is_array($new_settings) ? $new_settings : [];

        foreach (self::SETTING_ENV_KEYS as $setting_key => $env_keys) {
            $found = false;
            $this->settingEnvironmentValue($env_keys, $found);

            if ($found) {
                unset($new_settings[$setting_key]);
            }
        }

        foreach (array_keys(self::FIXED_SETTINGS) as $setting_key) {
            unset($new_settings[$setting_key]);
        }

        unset($new_settings['novapay_gateway_fail_url']);

        return $new_settings;
    }

    /**
     * Hide the gateway until the merchant ID and both keys exist.
     *
     * @param array<string, WC_Payment_Gateway> $gateways
     * @return array<string, WC_Payment_Gateway>
     */
    public function guardAvailability(array $gateways): array
    {
        $gateway = $gateways[self::GATEWAY_ID] ?? null;

        if (! $gateway instanceof WC_Payment_Gateway) {
            return $gateways;
        }

        foreach (['novapay_gateway_merchant_id', 'novapay_gateway_public_key', 'novapay_gateway_private_key'] as $key) {
            if (trim((string) $gateway->get_option($key)) === '') {
                unset($gateways[self::GATEWAY_ID]);
                break;
            }
        }

        return $gateways;
    }

    /** NovaPay appends `?orderId=`, so this URL must not carry a query. */
    private function failUrl(): string
    {
        $frontend_url = function_exists('maruderm_headless_frontend_url') ? maruderm_headless_frontend_url() : '';

        return $frontend_url === '' ? '' : $frontend_url . '/checkout/payment/declined';
    }

    private function normalizeSetting(string $setting_key, string $value): string
    {
        if (in_array($setting_key, ['enabled', 'enabled_test_mode'], true)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'yes' : 'no';
        }

        if (in_array($setting_key, ['novapay_gateway_public_key', 'novapay_gateway_private_key'], true)) {
            return $this->pem($value);
        }

        return sanitize_text_field($value);
    }

    /** Accept an inline PEM or a path (absolute, or relative to the WordPress root) to a PEM file. */
    private function pem(string $value): string
    {
        $value = trim($value);

        if ($value !== '' && ! str_contains($value, '-----BEGIN')) {
            $path = str_starts_with($value, '/') ? $value : dirname(__DIR__, 3) . '/' . $value;
            $value = is_readable($path) ? trim((string) file_get_contents($path)) : '';
        }

        $lines = array_filter(array_map('trim', preg_split('/\R/', $value) ?: []), 'strlen');

        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }

    private function environmentValue(string $key, bool &$found): string
    {
        $runtime_value = getenv($key);

        if ($runtime_value !== false) {
            $found = true;
            return (string) $runtime_value;
        }

        foreach ([$_ENV, $_SERVER] as $source) {
            if (array_key_exists($key, $source) && is_scalar($source[$key])) {
                $found = true;
                return (string) $source[$key];
            }
        }

        $file_values = $this->projectEnvValues();
        $found = array_key_exists($key, $file_values);

        return $found ? $file_values[$key] : '';
    }

    /** @param list<string> $keys */
    private function settingEnvironmentValue(array $keys, bool &$found): string
    {
        foreach ($keys as $key) {
            $key_found = false;
            $value = $this->environmentValue($key, $key_found);

            if ($key_found && trim($value) !== '') {
                $found = true;
                return $value;
            }
        }

        $found = false;
        return '';
    }

    /**
     * Read NOVA_PAY_* entries from the project .env. A quoted value may span
     * several lines (a pasted PEM key) until its closing quote.
     *
     * @return array<string, string>
     */
    private function projectEnvValues(): array
    {
        if ($this->file_values !== null) {
            return $this->file_values;
        }

        $this->file_values = [];
        $env_path = dirname(__DIR__, 3) . '/.env';
        $lines = is_readable($env_path) ? file($env_path, FILE_IGNORE_NEW_LINES) : false;

        if (! is_array($lines)) {
            return $this->file_values;
        }

        $count = count($lines);

        for ($index = 0; $index < $count; $index++) {
            if (! preg_match('/^\s*(NOVA_PAY_[A-Z0-9_]+)\s*=\s*(.*)$/', $lines[$index], $matches)) {
                continue;
            }

            $value = trim($matches[2]);
            $quote = $value !== '' && in_array($value[0], ['"', "'"], true) ? $value[0] : '';

            while ($quote !== '' && (strlen($value) < 2 || substr($value, -1) !== $quote) && $index + 1 < $count) {
                $value .= "\n" . trim($lines[++$index]);
            }

            if ($quote !== '' && strlen($value) >= 2 && substr($value, -1) === $quote) {
                $value = substr($value, 1, -1);
            }

            $this->file_values[$matches[1]] = $value;
        }

        return $this->file_values;
    }
}
