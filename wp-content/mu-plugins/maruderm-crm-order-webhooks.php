<?php
/**
 * Plugin Name: Maruderm CRM Order Webhooks
 * Description: Explicit, guarded WooCommerce order webhook setup for the independent CRM. No automatic registration.
 */

defined('ABSPATH') || exit;

require_once __DIR__.'/maruderm-crm-order-webhooks/class-config.php';
require_once __DIR__.'/maruderm-crm-order-webhooks/class-registrar.php';
require_once __DIR__.'/maruderm-crm-order-webhooks/class-command.php';
require_once __DIR__.'/maruderm-crm-order-webhooks/class-payload.php';

add_filter('woocommerce_webhook_payload', [\Maruderm\CrmWebhooks\Payload::class, 'minimize'], 10, 4);

if (defined('WP_CLI') && WP_CLI) {
    $marudermCrmWebhookConfig = new \Maruderm\CrmWebhooks\Config(ABSPATH);
    \WP_CLI::add_command('maruderm-crm-webhooks', new \Maruderm\CrmWebhooks\Command(
        $marudermCrmWebhookConfig,
        new \Maruderm\CrmWebhooks\Registrar($marudermCrmWebhookConfig)
    ));
    unset($marudermCrmWebhookConfig);
}
