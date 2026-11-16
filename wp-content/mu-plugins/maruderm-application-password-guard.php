<?php
/** Shared Application Password storage guard, independent of either storefront. */

defined('ABSPATH') || exit;

require_once __DIR__ . '/maruderm-session-guard/class-application-password-guard.php';

\Maruderm\Auth\ApplicationPasswordGuard::install(
    new \Maruderm\Auth\ApplicationPasswordGuard($wpdb, DB_NAME)
);
