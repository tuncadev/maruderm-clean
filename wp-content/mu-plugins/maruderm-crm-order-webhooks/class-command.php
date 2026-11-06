<?php

namespace Maruderm\CrmWebhooks;

use RuntimeException;
use Throwable;

/** Explicit operator commands; never registers a webhook during WordPress bootstrap. */
final class Command
{
    private Config $config;
    private Registrar $registrar;

    public function __construct(Config $config, Registrar $registrar)
    {
        $this->config = $config;
        $this->registrar = $registrar;
    }

    /** Read-only: wp maruderm-crm-webhooks plan --user-id=<existing-reader-id> */
    public function plan(array $args, array $options): void
    {
        try {
            \WP_CLI::line(json_encode($this->registrar->plan($options), JSON_UNESCAPED_SLASHES));
        } catch (Throwable) {
            \WP_CLI::error('Webhook plan unavailable. Check the WooCommerce module and approved source/destination configuration.');
        }
    }

    /** Register only after explicit per-action credential approval and the displayed plan confirmation. */
    public function register(array $args, array $options): void
    {
        try {
            if (isset($options['secret']) || isset($options['key'])) {
                throw new RuntimeException('secret_arguments_forbidden');
            }
            $secret = $this->config->secret();
            if ($secret === '') {
                if (function_exists('stream_isatty') && stream_isatty(STDIN)) {
                    throw new RuntimeException('private_secret_input_required');
                }
                $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
                $secret = is_array($input) ? (string) ($input['secret'] ?? '') : '';
            }
            $result = $this->registrar->register($options, $secret, (string) ($options['confirm'] ?? ''));
            \WP_CLI::line(json_encode($result));
        } catch (Throwable) {
            \WP_CLI::line(json_encode(['status' => 'incomplete', 'webhooks' => $this->registrar->receipt()]));
            \WP_CLI::error('Webhook registration did not complete. Read the plan before retrying; no orders or API grants were changed.');
        }
    }
}
