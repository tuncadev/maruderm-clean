<?php
/** Plugin Name: Maruderm Rozetka Marketplace shipment automation */
if (! defined('ABSPATH')) { exit; }
require_once __DIR__ . '/maruderm-rozetka-status-sync/class-client.php';
require_once __DIR__ . '/maruderm-keycrm-box-tagger/class-box-policy.php';
require_once __DIR__ . '/maruderm-keycrm-box-tagger/class-box-tagger.php';
require_once __DIR__ . '/maruderm-rozetka-shipments/class-policy.php';
require_once __DIR__ . '/maruderm-rozetka-shipments/class-synchronizer.php';
(new Maruderm_Rozetka_Shipments())->register();
