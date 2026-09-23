<?php
/** Numeric, source-specific ownership. No status-group guesses. */
final class Maruderm_Rozetka_Status_Policy
{
    public const SOURCE_ID = 7;
    public const ACTIVE_CRM = [1, 2, 4, 8, 9, 10, 20];

    public static function dictionary(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/statuses.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function decide(array $crm, array $rozetka): array
    {
        $current = (int) ($crm['status_id'] ?? $crm['status']['id'] ?? 0);
        $status = (int) ($rozetka['status'] ?? 0);
        $result = ['target' => null, 'action' => 'review', 'reason' => 'Невідомий статус Rozetka'];
        if ((int) ($crm['source_id'] ?? 0) !== self::SOURCE_ID
            || ! ctype_digit((string) ($crm['source_uuid'] ?? ''))
            || (string) ($crm['source_uuid'] ?? '') !== (string) ($rozetka['id'] ?? '')) {
            return $result + ['identity_error' => true];
        }
        $entry = self::dictionary()[$status] ?? null;
        if (! $entry || (int) ($rozetka['status_group'] ?? 0) !== $entry['group']) { return $result; }
        if (! $entry['active']) {
            return ['target' => null, 'action' => 'review', 'reason' => 'Застарілий статус Rozetka'];
        }
        if ($entry['action'] !== 'sync') {
            return ['target' => null, 'action' => $entry['action'], 'reason' => $entry['reason']];
        }
        $target = $entry['target'];
        if ($current === $target) {
            return ['target' => null, 'action' => 'matched', 'reason' => 'Статуси узгоджені'];
        }
        if (! in_array($current, self::ACTIVE_CRM, true)) {
            return ['target' => null, 'action' => 'review', 'reason' => 'Конфлікт із кінцевим або невідомим статусом KeyCRM'];
        }
        return ['target' => $target, 'action' => 'sync', 'reason' => $entry['reason']];
    }
}
