<?php

namespace Maruderm\Auth;

defined('ABSPATH') || exit;

/** Coordinates the native shared _application_passwords array for every issuer. */
final class ApplicationPasswordGuard
{
    private const META_KEY = '_application_passwords';
    private static ?self $instance = null;
    private array $held = [];
    private array $denied = [];

    public function __construct(private \wpdb $database, private string $databaseName) {}

    public static function install(self $guard): void
    {
        self::$instance = $guard;
        add_filter('get_user_metadata', [$guard, 'beforeRead'], PHP_INT_MIN, 3);
        add_filter('update_user_metadata', [$guard, 'beforeWrite'], PHP_INT_MIN, 3);
        add_filter('add_user_metadata', [$guard, 'beforeWrite'], PHP_INT_MIN, 3);
        add_filter('delete_user_metadata', [$guard, 'beforeDelete'], PHP_INT_MIN, 5);
        add_action('application_password_failed_authentication', [$guard, 'authenticationFailed'], PHP_INT_MIN, 1);
        register_shutdown_function([$guard, 'releaseAll']);
    }

    public static function current(): self
    {
        if (! self::$instance) { throw new \LogicException('Application Password guard is not installed.'); }
        return self::$instance;
    }

    public function run(int $userId, callable $operation): mixed
    {
        if (! $this->acquire($userId)) {
            return new \WP_Error('maruderm_session_busy', 'maruderm_session_busy', ['status' => 503]);
        }
        try { return $operation(); }
        catch (\Throwable) {
            return new \WP_Error('maruderm_session_failed', 'maruderm_session_failed', ['status' => 503]);
        }
        // Keep the lock through this PHP request: native usage/update/delete
        // operations after authentication use the same whole-array store too.
    }

    public function beforeRead(mixed $value, int $userId, string $key): mixed
    {
        return $key !== self::META_KEY || $this->acquire($userId) ? $value : false;
    }

    public function beforeWrite(mixed $value, int $userId, string $key): mixed
    {
        return $key !== self::META_KEY || $this->acquire($userId) ? $value : false;
    }

    public function beforeDelete(mixed $value, int $userId, string $key, mixed $metaValue, bool $deleteAll): mixed
    {
        if ($key !== self::META_KEY) { return $value; }
        // Native per-user delete-all uses set_user_application_passwords([]).
        // A cross-user raw metadata delete cannot be protected by one user lock.
        return ! $deleteAll && $this->acquire($userId) ? $value : false;
    }

    public function authenticationFailed(\WP_Error $error): void
    {
        if ($this->denied) {
            // Existing retail clients clear their cookie on401. Busy storage
            // is retryable, not proof that a valid credential was revoked.
            $error->add_data(['status' => 503]);
        }
    }

    private function acquire(int $userId): bool
    {
        if ($userId < 1 || isset($this->denied[$userId])) { return false; }
        if (isset($this->held[$userId])) { return true; }
        $name = substr('maruderm-app-passwords:' . hash('sha256', $this->databaseName . ':' . $this->database->usermeta . ':' . $userId), 0, 64);
        if ((string) $this->database->get_var($this->database->prepare('SELECT GET_LOCK(%s, 5)', $name)) !== '1') {
            // Never let a failed read become an empty array that is later saved.
            $this->denied[$userId] = true;
            return false;
        }
        $this->held[$userId] = $name;
        // WP authentication may have warmed this request's meta cache before
        // it waited for the lock. Only the newly locked database state is safe.
        wp_cache_delete($userId, 'user_meta');
        return true;
    }

    public function releaseAll(): void
    {
        foreach ($this->held as $name) {
            $this->database->get_var($this->database->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
        $this->held = [];
    }
}
