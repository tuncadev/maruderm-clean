<?php
/** Plugin Name: Maruderm Rozetka order status reconciliation */
if (! defined('ABSPATH')) { exit; }
require_once __DIR__ . '/maruderm-rozetka-status-sync/class-policy.php';
require_once __DIR__ . '/maruderm-rozetka-status-sync/class-client.php';
require_once __DIR__ . '/maruderm-rozetka-status-sync/class-synchronizer.php';
(new Maruderm_Rozetka_Status_Synchronizer())->register();
