<?php

namespace Maruderm\CrmWebhooks;

/** The CRM needs an authenticated wake-up only; customer data and order metadata stay out of delivery logs. */
final class Payload
{
    public static function minimize(mixed $payload, string $resource, mixed $resourceId, int $webhookId): mixed
    {
        $hook = wc_get_webhook($webhookId);
        if (!$hook || $resource !== 'order' || !in_array($hook->get_topic(), Config::TOPICS, true)
            || $hook->get_name() !== Config::PREFIX.$hook->get_topic()) {
            return $payload;
        }
        $id = is_scalar($resourceId) && ctype_digit((string) $resourceId) ? (int) $resourceId : 0;

        // Different updates must have different bodies; exact redeliveries remain deduplicable at the receiver.
        return ['id' => $id, 'event_id' => bin2hex(random_bytes(16))];
    }
}
