<?php
/**
 * Environment switch read from the project's ignored .env file: `ENV=local` or
 * `ENV=prod` (owner request 2026-10-21). With ENV=local no external sync may run,
 * so test orders never reach KeyCRM or the marketplaces:
 *
 * - the woo-keycrm plugin is not loaded (it calls KeyCRM through raw cURL, so it
 *   cannot be stopped at the HTTP layer); the active_plugins option is untouched;
 * - WordPress HTTP requests to KeyCRM, EVA and Rozetka are refused with a
 *   WP_Error, which every sync client already handles, and logged.
 *
 * A missing or unknown value means prod, so production keeps syncing even before
 * its .env carries the line.
 *
 * @package Maruderm
 */

if (! defined('ABSPATH')) {
    exit;
}

final class Maruderm_Environment
{
    public const LOCAL = 'local';
    public const PROD = 'prod';

    private const KEYCRM_PLUGIN = 'woo-keycrm/keycrm.php';

    /** Hosts (and their subdomains) whose APIs the sync code writes to. */
    private const SYNC_HOSTS = [
        'keycrm.app',
        'merchant-api.eva.ua',
        'api.seller.rozetka.com.ua',
        'api-seller.rozetka.com.ua',
    ];

    private static ?string $current = null;

    public static function current(): string
    {
        if (self::$current === null) {
            self::$current = strtolower(trim(self::read())) === self::LOCAL ? self::LOCAL : self::PROD;
        }

        return self::$current;
    }

    public static function isLocal(): bool
    {
        return self::current() === self::LOCAL;
    }

    public static function register(): void
    {
        if (! self::isLocal()) {
            return;
        }

        add_filter('option_active_plugins', [self::class, 'withoutKeycrmPlugin']);
        add_filter('pre_http_request', [self::class, 'blockSyncRequest'], 1, 3);
        add_action('admin_bar_menu', [self::class, 'adminBarNotice'], 999);
    }

    /** @param mixed $plugins */
    public static function withoutKeycrmPlugin($plugins)
    {
        return is_array($plugins) ? array_values(array_diff($plugins, [self::KEYCRM_PLUGIN])) : $plugins;
    }

    /**
     * @param false|array|WP_Error $preempt
     * @return false|array|WP_Error
     */
    public static function blockSyncRequest($preempt, array $args, string $url)
    {
        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));

        if ($preempt !== false || ! self::isSyncHost($host)) {
            return $preempt;
        }

        $method = strtoupper((string) ($args['method'] ?? 'GET'));
        error_log(sprintf('[maruderm] ENV=local: blocked %s %s%s', $method, $host, (string) wp_parse_url($url, PHP_URL_PATH)));

        return new WP_Error('maruderm_local_environment', 'External sync is disabled because ENV=local.');
    }

    public static function adminBarNotice(WP_Admin_Bar $admin_bar): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        $admin_bar->add_node([
            'id' => 'maruderm-environment',
            'title' => 'ENV=local · синхронізації вимкнено',
            'meta' => ['title' => 'KeyCRM, EVA та Rozetka не отримують даних із цього середовища.'],
        ]);
    }

    private static function isSyncHost(string $host): bool
    {
        foreach (self::SYNC_HOSTS as $sync_host) {
            if ($host === $sync_host || str_ends_with($host, '.' . $sync_host)) {
                return true;
            }
        }

        return false;
    }

    private static function read(): string
    {
        $value = getenv('ENV');

        if (is_string($value) && trim($value) !== '') {
            return $value;
        }

        $env_path = dirname(__DIR__, 2) . '/.env';
        $lines = is_readable($env_path) ? file($env_path, FILE_IGNORE_NEW_LINES) : false;

        foreach (is_array($lines) ? $lines : [] as $line) {
            if (preg_match('/^\s*ENV\s*=\s*["\']?([A-Za-z]+)["\']?\s*$/', $line, $matches)) {
                return $matches[1];
            }
        }

        return '';
    }
}

Maruderm_Environment::register();
