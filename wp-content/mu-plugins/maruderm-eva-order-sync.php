<?php
/** Plugin Name: Maruderm EVA ↔ KeyCRM order synchronization */
if (! defined('ABSPATH')) { exit; }
require_once __DIR__ . '/maruderm-eva-order-sync/class-policy.php';
require_once __DIR__ . '/maruderm-eva-order-sync/class-order-mapper.php';
require_once __DIR__ . '/maruderm-eva-order-sync/class-client.php';
require_once __DIR__ . '/maruderm-eva-order-sync/class-synchronizer.php';
(new Maruderm_Eva_Order_Synchronizer())->register();
