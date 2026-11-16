<?php
namespace Maruderm\Wholesale;
defined('ABSPATH') || exit;

/** Wholesale opt-in only. Never falls back to the retail admin/customer mailbox. */
final class NotificationConfig
{
    public function value(string $key): string
    {
        return defined($key) ? trim((string) constant($key)) : '';
    }

    public function ready(): bool
    {
        if (! defined('MARUDERM_WHOLESALE_MAIL_ENABLED') || MARUDERM_WHOLESALE_MAIL_ENABLED !== true
            || ! defined('MARUDERM_WHOLESALE_MAIL_VERIFIED') || MARUDERM_WHOLESALE_MAIL_VERIFIED !== true
            || $this->cutoff() === null || ! class_exists('Maruderm_SMTP_Configurator')
        ) {
            return false;
        }
        foreach (['MARUDERM_SMTP_HOST', 'MARUDERM_SMTP_PORT', 'MARUDERM_SMTP_USERNAME',
            'MARUDERM_SMTP_PASSWORD', 'MARUDERM_SMTP_FROM_NAME'] as $key) {
            if ($this->value($key) === '') {
                return false;
            }
        }
        $port = filter_var($this->value('MARUDERM_SMTP_PORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        return $port !== false && (bool) is_email($this->value('MARUDERM_SMTP_FROM_EMAIL'))
            && (bool) is_email($this->value('MARUDERM_WHOLESALE_STAFF_EMAIL'));
    }

    public function cutoff(): ?int
    {
        $raw = $this->value('MARUDERM_WHOLESALE_MAIL_AFTER');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $raw, new \DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d\TH:i:s\Z') === $raw ? $date->getTimestamp() : null;
    }
}
