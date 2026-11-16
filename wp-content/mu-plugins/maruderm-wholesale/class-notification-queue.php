<?php
namespace Maruderm\Wholesale;
defined('ABSPATH') || exit;

/** Unique option_name is the durable event identity; never stores addresses or mail bodies. */
final class NotificationQueue
{
    public const PREFIX = 'maruderm_wholesale_mail_';
    public const HEALTH = 'maruderm_wholesale_notification_health';

    public function __construct(private \wpdb $database) {}

    public function key(array $event): string
    {
        return hash('sha256', wp_json_encode([$event['kind'], $event['customerId'], $event['sourceId'], $event['revision']]));
    }

    public function read(string $key): ?array
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $key)) {
            return null;
        }
        wp_cache_delete(self::PREFIX . $key, 'options');
        $row = get_option(self::PREFIX . $key, null);
        if (! is_array($row) || ($row['key'] ?? null) !== $key || ! is_array($row['event'] ?? null)
            || ! is_int($row['attempts'] ?? null) || $row['attempts'] < 0
            || ! in_array($row['state'] ?? null, ['queued', 'disabled', 'schedule_failed', 'failed', 'submitting', 'submitted', 'uncertain', 'suppressed'], true)
        ) {
            if ($row !== null) {
                $this->unhealthy();
            }
            return null;
        }
        $event = $row['event'];
        if (! in_array($event['kind'] ?? null, ['application_staff', 'application_customer', 'decision_customer', 'enquiry_staff', 'enquiry_customer', 'quote_customer'], true)
            || ! is_int($event['customerId'] ?? null) || $event['customerId'] < 1
            || ! is_int($event['sourceId'] ?? null) || $event['sourceId'] < 1
            || ! is_string($event['revision'] ?? null) || $event['revision'] === ''
            || ! in_array($event['language'] ?? null, ['uk', 'ru'], true)
            || ! is_string($event['status'] ?? null) || ! is_string($event['recordedAt'] ?? null)
            || $this->key($event) !== $key
        ) {
            $this->unhealthy();
            return null;
        }
        return $row;
    }

    public function capture(array $event, bool $enabled): void
    {
        $key = $this->key($event);
        $existing = $this->read($key);
        if ($existing !== null) {
            return;
        }
        $row = ['key' => $key, 'event' => $event, 'state' => $enabled ? 'queued' : 'disabled',
            'attempts' => 0, 'updatedAt' => gmdate('c')];
        if (! add_option(self::PREFIX . $key, $row, '', false)) {
            if ($this->read($key) === null) {
                $this->unhealthy();
            }
            return; // Only the unique creator schedules. Concurrent readers never overwrite state.
        }
        if ($enabled && ! wp_next_scheduled(Notifications::HOOK, [$key])) {
            $scheduled = wp_schedule_single_event(time() + 1, Notifications::HOOK, [$key], true);
            if (is_wp_error($scheduled) || ! $scheduled) {
                // Leave the durable queued row intact: a concurrent authorized dispatch may
                // already have advanced it. The staff journal exposes this scheduling fault.
                $this->unhealthy();
            }
        }
    }

    public function write(string $key, array $row): bool
    {
        $row['updatedAt'] = gmdate('c');
        update_option(self::PREFIX . $key, $row, false);
        if ($this->read($key) !== $row) {
            $this->unhealthy();
            return false;
        }
        return true;
    }

    public function unhealthy(): void
    {
        try {
            update_option(self::HEALTH, 'storage_failure', false);
        } catch (\Throwable) {
            // Even broken storage hooks must not turn a committed business event into an error.
        }
    }

    public function page(int $page): array
    {
        $this->database->last_error = '';
        $names = $this->database->get_col($this->database->prepare(
            "SELECT option_name FROM {$this->database->options} WHERE option_name LIKE %s ORDER BY option_id DESC LIMIT 21 OFFSET %d",
            $this->database->esc_like(self::PREFIX) . '%', (max(1, $page) - 1) * 20
        ));
        if ($this->database->last_error !== '') {
            $this->unhealthy();
            return ['rows' => [], 'more' => false];
        }
        $rows = [];
        foreach (array_slice($names, 0, 20) as $name) {
            $row = $this->read(substr($name, strlen(self::PREFIX)));
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        return ['rows' => $rows, 'more' => count($names) > 20];
    }
}
