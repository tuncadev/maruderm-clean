<?php
/**
 * Plugin Name: Maruderm NovaPay Gateway Config
 * Description: Supplies NovaPay card-gateway credentials from the project environment and headless return URLs.
 *
 * @package Maruderm
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/maruderm-novapay-gateway/class-env-config.php';

(new Maruderm_NovaPay_Env_Config())->register();
