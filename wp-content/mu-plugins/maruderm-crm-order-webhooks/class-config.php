<?php

namespace Maruderm\CrmWebhooks;

/** Private environment configuration only; no WordPress option or credential is created on load. */
final class Config
{
    public const PREFIX = 'Maruderm CRM orders / ';
    public const TOPICS = ['order.created', 'order.updated', 'order.deleted', 'order.restored'];

    private string $root;

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/').'/';
    }

    public function settings(array $options = []): array
    {
        $source = rtrim(home_url('/'), '/');
        $host = (string) parse_url($source, PHP_URL_HOST);
        $default = $host === 'maruderm.dev' ? 'https://crm.maruderm.local' : 'https://crm.maruderm.com.ua';
        $user = (string) ($options['user-id'] ?? $this->value('MARUDERM_CRM_WEBHOOK_USER_ID', '0'));

        return [
            'source' => $source,
            'delivery_url' => (string) ($options['delivery-url'] ?? $this->value('MARUDERM_CRM_WEBHOOK_URL', $default.'/api/v1/webhooks/woocommerce/orders')),
            'user_id' => ctype_digit($user) ? (int) $user : 0,
            'topics' => self::TOPICS,
        ];
    }

    public function secret(): string
    {
        return $this->value('MARUDERM_CRM_WEBHOOK_SECRET');
    }

    private function value(string $key, string $default = ''): string
    {
        if (defined($key)) {
            return (string) constant($key);
        }
        $value = getenv($key);
        if (is_string($value) && $value !== '') {
            return $value;
        }
        foreach (@file($this->root.'.env', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\s*'.preg_quote($key, '/').'\s*=\s*(.*)$/', $line, $match)) {
                $value = trim(trim($match[1]), "\"'");
                return $value !== '' ? $value : $default;
            }
        }

        return $default;
    }
}
