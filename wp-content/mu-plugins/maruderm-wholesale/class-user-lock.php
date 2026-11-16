<?php

namespace Maruderm\Wholesale;

defined('ABSPATH') || exit;

final class UserLock
{
    private array $held = [];

    public function __construct(private \wpdb $database, private string $databaseName) {}

    public function run(int $userId, callable $write): array|\WP_Error
    {
        $name = 'maruderm-wholesale:' . hash('sha256', $this->databaseName . ':' . $this->database->usermeta . ':' . $userId);
        $name = substr($name, 0, 64);
        // WordPress has no atomic per-user metadata lock. MySQL/MariaDB named locks
        // coordinate PHP workers and release automatically if a connection dies.
        if (isset($this->held[$name]) || (string) $this->database->get_var(
            $this->database->prepare('SELECT GET_LOCK(%s, 0)', $name)
        ) !== '1') {
            return new \WP_Error('wholesale_save_conflict', 'wholesale_save_conflict', ['status' => 409]);
        }
        $this->held[$name] = true;
        try {
            return $write();
        } finally {
            $this->database->get_var($this->database->prepare('SELECT RELEASE_LOCK(%s)', $name));
            unset($this->held[$name]);
        }
    }
}
