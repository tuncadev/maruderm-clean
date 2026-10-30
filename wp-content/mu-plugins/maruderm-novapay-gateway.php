<?php
/**
 * Plugin Name: Maruderm NovaPay Gateway Config
 * Description: Supplies NovaPay card-gateway credentials from the project environment, headless return URLs and payment completion.
 *
 * @package Maruderm
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/maruderm-novapay-gateway/class-env-config.php';
require_once __DIR__ . '/maruderm-novapay-gateway/class-payment-completion.php';

(new Maruderm_NovaPay_Env_Config())->register();
(new Maruderm_NovaPay_Payment_Completion())->register();
