<?php
/**
 * Restricted, read-only Orders and Analytics access for the yonetici role.
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/maruderm-yonetici/class-request-policy.php';
require_once __DIR__ . '/maruderm-yonetici/class-read-only-orders.php';
require_once __DIR__ . '/maruderm-yonetici/class-access-plugin.php';

(new \Maruderm\ReadOnlyAdmin\AccessPlugin())->boot();
