<?php
/** Marketplace delivery only. Weight is kilograms; dimensions are centimetres (Rozetka API). */
if (! defined('ABSPATH')) { exit; }
final class Maruderm_Rozetka_Shipment_Policy
{
    public static function eligible(array $o, int $now): bool
    {
        return (int) ($o['source_id'] ?? 0) === 7
            && ctype_digit((string) ($o['source_uuid'] ?? ''))
            && (int) ($o['shipping']['delivery_service_id'] ?? 0) === 4
            && in_array((int) ($o['status_id'] ?? 0), [1, 2, 4, 20, 8, 9], true)
            && ! array_intersect(array_column($o['tags'] ?? [], 'id'), [3, 7])
            && ($created = strtotime($o['created_at'] ?? '')) !== false && $created <= $now - 600;
    }

    public static function confirmationCandidate(array $o, array $rz, int $cutoff, int $now): bool
    {
        return $cutoff > 0 && $cutoff <= $now
            && self::eligible($o, $now) && strtotime($o['created_at']) >= $cutoff
            && (int) ($o['status_id'] ?? 0) === 1 && (int) ($rz['status'] ?? 0) === 26
            && trim((string) ($o['shipping']['tracking_code'] ?? '')) === ''
            && trim((string) ($rz['ttn'] ?? '')) === '';
    }

    public static function confirmationPayload(array $o, array $rz, array $settings, array $recipient): array
    {
        if (! is_string($rz['changed'] ?? null) || trim($rz['changed']) === ''
            || ! self::confirmationTransitionAvailable($rz['status_available'] ?? null)) {
            throw new RuntimeException('Rozetka не підтверджує доступність переходу 26 → 2');
        }
        $payload = self::buildPayload($o, $rz, $settings, $recipient, 26);
        $payments = array_values(array_filter($o['payments'] ?? [], fn($p) => ($p['status'] ?? '') !== 'canceled'));
        if (! empty($payments[0]['is_expense'])
            || self::amountInCents($payments[0]['amount'] ?? null) !== self::amountInCents($o['grand_total'] ?? null)
            || ($o['payment_status'] ?? null) !== ($payload['has_paid'] ? 'paid' : 'not_paid')) {
            throw new RuntimeException('Статус або сума оплати потребує перевірки');
        }
        if ($payload['has_paid']) {
            // Unknown integrations and direct bank transfers are never auto-confirmed.
            $methods = ['card' => [2, 10, 12], 'apple_pay' => [11], 'google_pay' => [14]];
            if (! in_array((int) ($payments[0]['payment_method_id'] ?? 0),
                $methods[$rz['payment_type'] ?? ''] ?? [], true)) {
                throw new RuntimeException('Спосіб онлайн-оплати потребує перевірки');
            }
        }
        return $payload;
    }

    private static function confirmationTransitionAvailable(mixed $edges): bool
    {
        if (! is_array($edges)) { return false; }
        foreach ($edges as $edge) {
            if (is_array($edge) && in_array($edge['parent_id'] ?? null, [26, '26'], true)
                && in_array($edge['child_id'] ?? null, [2, '2'], true)) {
                return true;
            }
        }
        return false;
    }

    public static function payload(array $o, array $rz, array $settings, array $recipient): array
    {
        // Only a real live marketplace status 2 may produce a shipment payload for POST.
        return self::buildPayload($o, $rz, $settings, $recipient, 2);
    }

    private static function buildPayload(array $o, array $rz, array $settings, array $recipient, int $requiredStatus): array
    {
        if ((string) ($o['source_uuid'] ?? '') !== (string) ($rz['id'] ?? '')
            || (int) ($o['source_id'] ?? 0) !== 7 || (int) ($o['shipping']['delivery_service_id'] ?? 0) !== 4) {
            throw new RuntimeException('Невідповідність замовлення або служби доставки');
        }
        if ((int) ($rz['status'] ?? 0) !== $requiredStatus || ! empty($rz['is_fulfillment'])
            || ($recipient['deliveryType'] ?? '') !== 'W2W'
            || empty($recipient['departmentId']) || (int) ($rz['delivery']['delivery_service_id'] ?? 0) !== 1) {
            throw new RuntimeException('Потрібне підтверджене замовлення Rozetka з доставкою у відділення');
        }
        $total = self::amountInCents($o['grand_total'] ?? null);
        $marketTotal = self::amountInCents($rz['cost_with_discount'] ?? null);
        $deliveryCost = self::amountInCents($rz['delivery']['cost'] ?? null);
        // Rozetka's order total includes its delivery fee; the seller payment and recipient amount cover goods.
        if ($total <= 0 || $marketTotal !== $total + $deliveryCost
            || $total !== self::amountInCents($recipient['amount'] ?? null)) {
            throw new RuntimeException('Суми замовлення не збігаються');
        }
        $payments = array_values(array_filter($o['payments'] ?? [], fn($p) => ($p['status'] ?? '') !== 'canceled'));
        if (count($payments) !== 1 || (int) round((float) $payments[0]['amount'] * 100) !== $total
            || ($payments[0]['actual_currency'] ?? '') !== 'UAH') {
            throw new RuntimeException('Потрібна одна повна оплата UAH; часткові оплати перевіряються вручну');
        }
        $paid = ($payments[0]['status'] ?? '') === 'paid';
        if ($paid !== (($o['payment_status'] ?? '') === 'paid')
            || ($paid && ($rz['payment_status'] ?? '') !== 'Оплачено')
            || (! $paid && (! in_array((int) ($payments[0]['payment_method_id'] ?? 0), [6, 13], true)
                || ($rz['payment_type'] ?? '') !== 'cash'
                || ! in_array(($rz['payment_status'] ?? null), [null, 'Не оплачено', 'Неоплачено'], true)
                || ($payments[0]['status'] ?? '') !== 'not_paid' || empty($recipient['isReturnMoneyAllowed'])))) {
            throw new RuntimeException('Статус оплати або післяплата потребує перевірки');
        }
        $lines = Maruderm_KeyCRM_Box_Tagger::lines($o);
        $box = Maruderm_KeyCRM_Box_Policy::choose($lines);
        if ($box['box'] === 'manual' || $box['missing']) { throw new RuntimeException('Пакування потребує перевірки'); }
        $tagIds = array_column($o['tags'] ?? [], 'id');
        if (in_array(5, $tagIds) && in_array(6, $tagIds)) { throw new RuntimeException('Конфлікт тегів коробки'); }
        if (in_array(5, $tagIds)) { $box['box'] = 'small'; }
        if (in_array(6, $tagIds)) { $box['box'] = 'big'; }
        $dims = Maruderm_KeyCRM_Box_Policy::BOXES[$box['box']];
        if (Maruderm_KeyCRM_Box_Policy::fill($lines, $dims) > 1) { throw new RuntimeException('Товари не поміщаються у вибрану коробку'); }
        $weight = 0.0;
        $units = 0;
        $skus = [];
        foreach ($o['products'] ?? [] as $p) {
            $w = $p['offer']['weight'] ?? null;
            $qty = (int) ($p['quantity'] ?? 0);
            if (! is_numeric($w) || $w <= 0 || $qty < 1 || (float) $p['quantity'] !== (float) $qty) {
                throw new RuntimeException('Вага або кількість товару потребує перевірки');
            }
            $weight += (float) $w * $qty;
            $units += $qty;
            $sku = trim((string) ($p['offer']['sku'] ?? ''));
            if ($sku === '' || $sku !== trim((string) ($p['sku'] ?? ''))) { throw new RuntimeException('Артикул товару потребує перевірки'); }
            $skus[$sku] = ($skus[$sku] ?? 0) + $qty;
        }
        $marketSkus = [];
        foreach ($rz['purchases'] ?? [] as $p) {
            $sku = trim((string) ($p['item']['article'] ?? ''));
            $qty = (int) ($p['quantity'] ?? 0);
            if ($sku === '' || $qty < 1 || (float) ($p['quantity'] ?? 0) !== (float) $qty) { throw new RuntimeException('Артикул Rozetka потребує перевірки'); }
            $marketSkus[$sku] = ($marketSkus[$sku] ?? 0) + $qty;
        }
        ksort($skus); ksort($marketSkus);
        if ($skus !== $marketSkus) { throw new RuntimeException('Склад замовлення не збігається за артикулом'); }
        if ($units !== (int) ($rz['total_quantity'] ?? 0)) { throw new RuntimeException('Кількість товарів не збігається'); }
        $weight = round(max(0.1, $weight), 3);
        if ($weight > 30) { throw new RuntimeException('Перевищено вагу посилки'); }
        $limits = $recipient['departmentRestrictions'] ?? [];
        foreach (['max_weight', 'max_physical_weight'] as $key) {
            if (! empty($limits[$key]) && $weight > (float) $limits[$key]) { throw new RuntimeException('Перевищено обмеження ваги відділення'); }
        }
        $sorted = $dims; sort($sorted);
        foreach (['max_height', 'max_width', 'max_length'] as $i => $key) {
            if (! empty($limits[$key]) && $sorted[$i] > (float) $limits[$key]) { throw new RuntimeException('Перевищено габарити відділення'); }
        }
        if ((! empty($limits['max_volume_weight']) && array_product($dims) / 4000 > (float) $limits['max_volume_weight'])
            || (! empty($limits['max_cost']) && $total / 100 > (float) $limits['max_cost'])) {
            throw new RuntimeException('Перевищено обмеження відділення');
        }
        $sender = array_intersect_key($settings['sender'] ?? [], array_flip(['type', 'city', 'address', 'department', 'name', 'phones', 'info']));
        foreach (['type', 'city', 'address', 'department', 'name', 'phones'] as $key) {
            if (empty($sender[$key])) { throw new RuntimeException('Не заповнені дані відправника Rozetka'); }
        }
        if ((int) ($settings['sender']['carrier'] ?? 1) !== 1) { throw new RuntimeException('Відправник має використовувати ROZETKA, а не Meest'); }
        return ['order_id' => (int) $rz['id'], 'payer' => 'sender', 'places' => 1,
            'params' => ['weight' => $weight, 'length' => $dims[0], 'width' => $dims[1], 'height' => $dims[2]],
            'sender' => $sender, 'description' => 'Косметика MARUDERM', 'has_paid' => $paid,
            'cost' => $paid ? 0 : $total / 100, 'carrier' => 1,
            'is_insurance_enabled' => (bool) ($settings['is_active_insurance'] ?? false),
            'declared_insurance_cost' => $total / 100];
    }

    private static function amountInCents(mixed $amount): int
    {
        if (! is_numeric($amount) || ! is_finite((float) $amount)
            || (float) $amount < 0 || (float) $amount >= PHP_INT_MAX / 100) {
            throw new RuntimeException('Суми замовлення не збігаються');
        }
        return (int) round((float) $amount * 100);
    }
}
