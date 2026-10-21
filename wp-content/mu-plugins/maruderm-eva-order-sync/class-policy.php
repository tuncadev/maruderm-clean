<?php
/**
 * EVA ↔ KeyCRM ownership. KeyCRM owns preparation and pushes it to EVA (11, then 12 with the TTN);
 * EVA owns buyer/marketplace cancellation; the carrier synchronizer owns KeyCRM delivery stages.
 * Unknown EVA codes and conflicts fail closed to manual review.
 */
final class Maruderm_Eva_Order_Policy
{
    public const SOURCE_ID = 9;

    public const EVA_NEW = 1;
    public const EVA_SHIPPED = 5;
    public const EVA_CANCELED_BUYER = 9;
    public const EVA_CANCELED_SELLER = 10;
    public const EVA_CONFIRMED_SELLER = 11;
    public const EVA_CONFIRMED_BUYER = 12;
    public const EVA_KNOWN = [1, 5, 9, 10, 11, 12];

    /** KeyCRM stages: 1 New, 2 Confirmed, 4 Awaiting payment, 8 TTN created, 9 Ready, 10 Departing, 12 Completed, 19 Canceled, 20 Paid. */
    public const CRM_BEFORE_TTN = [1, 2, 4, 20];
    /** Owner rule 2026-10-20: only a manager confirmation (or a later TTN stage) confirms on EVA; Paid (20) alone never does. */
    public const CRM_CONFIRMED = [2, 8, 9, 10, 12];
    public const CRM_WITH_TTN = [8, 9, 10, 12];
    /** TTN created or ready to send; the carrier has not accepted the parcel yet when shipping_status is invoice. */
    public const CRM_UNSHIPPED_TTN = [8, 9];
    public const CRM_CANCELED = 19;

    /** EVA requires seller confirmation within 24 hours of creation. */
    public const CONFIRM_WARNING_HOURS = 20;

    public static function decide(array $crm, array $eva, int $now = 0): array
    {
        $current = (int) ($crm['status_id'] ?? $crm['status']['id'] ?? 0);
        $status = (int) ($eva['status'] ?? 0);
        $crmTtn = trim((string) ($crm['shipping']['tracking_code'] ?? ''));
        $evaTtn = trim((string) ($eva['tracking_number'] ?? ''));
        if ((int) ($crm['source_id'] ?? 0) !== self::SOURCE_ID || (string) ($eva['id'] ?? '') === '') {
            return self::review('Невідповідність джерела або ідентифікатора EVA') + ['identity_error' => true];
        }
        if (! in_array($status, self::EVA_KNOWN, true)) {
            return self::review('Невідомий статус EVA ' . $status);
        }

        if (in_array($status, [self::EVA_CANCELED_BUYER, self::EVA_CANCELED_SELLER], true)) {
            if ($current === self::CRM_CANCELED) { return self::matched(); }
            if (in_array($current, self::CRM_BEFORE_TTN, true)) {
                return ['target' => self::CRM_CANCELED, 'action' => 'cancel_crm', 'reason' => 'Замовлення скасовано на EVA'];
            }
            // TTNs are created automatically at New; a TTN not yet handed to the carrier does not block cancellation.
            // KeyCRM automation on stage 19 then prompts the manager to delete the TTN inside KeyCRM.
            $shipment = strtolower(trim((string) ($crm['shipping']['shipping_status'] ?? '')));
            if (in_array($current, self::CRM_UNSHIPPED_TTN, true) && in_array($shipment, ['', 'invoice'], true)) {
                return ['target' => self::CRM_CANCELED, 'action' => 'cancel_crm', 'reason' => 'Замовлення скасовано на EVA; видаліть ТТН у KeyCRM'];
            }
            return self::review('EVA скасувала замовлення, а посилку вже передано перевізнику або замовлення завершено');
        }
        if ($current === self::CRM_CANCELED) {
            // EVA demands a cancellation reason that KeyCRM stage 19 does not carry; never invent one.
            return self::review('Скасовано в KeyCRM: скасуйте на EVA з причиною вручну');
        }

        if ($status === self::EVA_NEW) {
            if (in_array($current, self::CRM_CONFIRMED, true)) {
                return ['target' => self::EVA_CONFIRMED_SELLER, 'action' => 'push_eva', 'reason' => 'Підтверджено продавцем у KeyCRM'];
            }
            $created = strtotime((string) ($eva['created'] ?? '')) ?: 0;
            if ($created && ($now ?: time()) - $created >= self::CONFIRM_WARNING_HOURS * HOUR_IN_SECONDS) {
                return self::review('Наближається 24-годинний строк підтвердження EVA');
            }
            return ['target' => null, 'action' => 'waiting', 'reason' => 'Очікує підтвердження менеджером у KeyCRM'];
        }
        if ($status === self::EVA_CONFIRMED_SELLER) {
            if ($crmTtn !== '' && in_array($current, self::CRM_WITH_TTN, true)) {
                return ['target' => self::EVA_CONFIRMED_BUYER, 'action' => 'push_eva', 'tracking_number' => $crmTtn,
                    'reason' => 'ТТН створено в KeyCRM'];
            }
            return ['target' => null, 'action' => 'waiting', 'reason' => 'Очікує ТТН у KeyCRM'];
        }
        // 12 and 5: EVA already holds a TTN and tracks the carrier itself.
        if ($crmTtn !== '' && $evaTtn !== '' && ! hash_equals($crmTtn, $evaTtn)) {
            return self::review('ТТН у KeyCRM і EVA відрізняються');
        }
        if ($crmTtn === '' && in_array($current, self::CRM_BEFORE_TTN, true)) {
            return self::review('ТТН є лише на EVA: додайте її в KeyCRM');
        }
        return self::matched();
    }

    /**
     * Cash on delivery reaches the seller through NovaPay, not EVA. Mirrors the website COD rule: only carrier
     * history "cash_recived" for the current TTN confirms receipt; delivery alone never does. Returns the single
     * full COD payment still to be marked paid, or null.
     */
    public static function codReceipt(array $crm): ?array
    {
        $payments = is_array($crm['payments'] ?? null)
            ? array_values(array_filter($crm['payments'], static fn($p) => is_array($p) && ($p['status'] ?? '') !== 'canceled'))
            : [];
        if ((int) ($crm['source_id'] ?? 0) !== self::SOURCE_ID || (int) ($crm['status_id'] ?? 0) === self::CRM_CANCELED
            || ! is_array($payments) || count($payments) !== 1) { return null; }
        $payment = reset($payments);
        $total = (int) round((float) ($crm['grand_total'] ?? 0) * 100);
        if (! is_array($payment) || (int) ($payment['id'] ?? 0) <= 0 || ! empty($payment['is_expense'])
            || (int) ($payment['payment_method_id'] ?? 0) !== Maruderm_Eva_Order_Mapper::PAYMENT_COD
            || ($payment['source_currency'] ?? 'UAH') !== 'UAH' || ($payment['status'] ?? '') !== 'not_paid'
            || $total <= 0 || (int) round((float) ($payment['amount'] ?? 0) * 100) !== $total) { return null; }
        $shipping = $crm['shipping'] ?? [];
        $history = $shipping['last_history'] ?? $shipping['lastHistory'] ?? [];
        $ttn = trim((string) ($shipping['tracking_code'] ?? ''));
        $received = ($history['shipping_status'] ?? '') === 'cash_recived' && $ttn !== ''
            && trim((string) ($history['tracking_code'] ?? '')) === $ttn;
        return $received ? $payment : null;
    }

    private static function matched(): array
    {
        return ['target' => null, 'action' => 'matched', 'reason' => 'Статуси узгоджені'];
    }

    private static function review(string $reason): array
    {
        return ['target' => null, 'action' => 'review', 'reason' => $reason];
    }
}
