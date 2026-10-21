<?php
/** Plugin Name: Maruderm KeyCRM box tagger (Nova Poshta box per order for KeyCRM TTN automation) */
if (! defined('ABSPATH')) { exit; }
require_once __DIR__ . '/maruderm-keycrm-box-tagger/class-box-policy.php';
require_once __DIR__ . '/maruderm-keycrm-box-tagger/class-box-tagger.php';
(new Maruderm_KeyCRM_Box_Tagger())->register();
