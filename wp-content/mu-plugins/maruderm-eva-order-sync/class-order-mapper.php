<?php
/** Builds KeyCRM orders from EVA orders and recognises orders a manager already entered by hand. */
final class Maruderm_Eva_Order_Mapper
{
    private const NOVA_POSHTA = 1;
    public const PAYMENT_COD = 6;
    private const POINT_LABELS = ['novaposhta_warehouse' => 'Відділення №', 'novaposhta_packstation' => 'Поштомат №'];

    /**
     * @param array $offers KeyCRM offers keyed by SKU, enriched with verified WooCommerce order_name_uk.
     * @throws RuntimeException when the order cannot be represented without guessing.
     */
    public static function payload(array $eva, array $offers): array
    {
        $id = (string) ($eva['id'] ?? '');
        $shipping = is_array($eva['shipping'] ?? null) ? $eva['shipping'] : [];
        $address = is_array($shipping['address'] ?? null) ? $shipping['address'] : [];
        $method = (string) ($shipping['method'] ?? '');
        if ($id === '' || empty($eva['items']) || ! is_array($eva['items'])) {
            throw new RuntimeException('Замовлення EVA без ідентифікатора або товарів');
        }
        if (! isset(self::POINT_LABELS[$method]) || empty($address['warehouse_id']) || empty($address['city_id'])) {
            throw new RuntimeException('Спосіб доставки EVA потребує ручного оформлення: ' . $method);
        }

        $products = [];
        $total = 0.0;
        foreach ($eva['items'] as $item) {
            $sku = trim((string) ($item['article'] ?? ''));
            $quantity = (int) ($item['quantity'] ?? 0);
            $price = (float) ($item['price'] ?? 0);
            $offer = $offers[$sku] ?? null;
            if ($sku === '' || $quantity < 1 || $price <= 0 || ! is_array($offer)) {
                throw new RuntimeException('Товар EVA не знайдено в KeyCRM за артикулом ' . $sku);
            }
            // Owner 2026-11-12: order lines use Ukrainian; the linked CRM catalog remains English.
            $name = trim((string) ($offer['order_name_uk'] ?? ''));
            if ($name === '' || ! preg_match('/[А-Яа-яІіЇїЄєҐґ]/u', $name)) {
                throw new RuntimeException('Немає перевіреної української назви товару ' . $sku);
            }
            $products[] = ['sku' => $sku, 'name' => $name, 'price' => $price, 'quantity' => $quantity];
            $total += $price * $quantity;
        }
        $total = round($total, 2);
        if (isset($eva['price']) && abs($total - (float) $eva['price']) > 0.009) {
            throw new RuntimeException('Сума товарів не збігається із сумою замовлення EVA');
        }

        $payment = is_array($eva['payment'] ?? null) ? $eva['payment'] : [];
        // Owner 2026-10-20: the EVA store accepts cash on delivery only; anything else is handled manually.
        if (strtolower((string) ($payment['method'] ?? '')) !== 'cash_on_delivery') {
            throw new RuntimeException('Оплата EVA не накладеним платежем: оформіть вручну');
        }

        $customer = is_array($eva['customer'] ?? null) ? $eva['customer'] : [];
        $recipient = is_array($eva['recipient'] ?? null) ? $eva['recipient'] : $customer;
        $payload = [
            'source_id' => Maruderm_Eva_Order_Policy::SOURCE_ID,
            'source_uuid' => $id,
            'ordered_at' => gmdate('Y-m-d\TH:i:s\Z', strtotime((string) ($eva['created'] ?? 'now')) ?: time()),
            'buyer' => array_filter([
                'full_name' => self::fullName($customer),
                'phone' => (string) ($customer['phone'] ?? ''),
                'email' => (string) ($customer['email'] ?? ''),
            ], 'strlen'),
            'shipping' => [
                'delivery_service_id' => self::NOVA_POSHTA,
                'shipping_address_country' => 'UA',
                'shipping_address_region' => (string) ($address['region'] ?? ''),
                'shipping_address_city' => (string) ($address['city'] ?? ''),
                'shipping_receive_point' => self::POINT_LABELS[$method] . (string) ($address['warehouse_number'] ?? ''),
                'warehouse_ref' => (string) $address['warehouse_id'],
                'recipient_full_name' => self::fullName($recipient),
                'recipient_phone' => (string) ($recipient['phone'] ?? ''),
            ],
            'products' => $products,
            'payments' => [[
                'payment_method_id' => self::PAYMENT_COD,
                'amount' => $total,
                'status' => 'not_paid',
                'description' => 'EVA ' . $id,
            ]],
        ];
        $comment = trim((string) ($eva['comment'] ?? ''));
        if ($comment !== '') { $payload['buyer_comment'] = $comment; }
        return $payload;
    }

    /**
     * A hand-entered KeyCRM order matches an EVA order by its TTN, or else by recipient phone,
     * identical SKU quantities and total. Returns candidate KeyCRM IDs; callers adopt only one.
     */
    public static function candidates(array $eva, array $crmOrders, bool $requireTracking = false): array
    {
        $evaTtn = Maruderm_Eva_Order_Policy::sourceTracking($eva);
        if ($requireTracking && $evaTtn === '') { return []; }
        $phones = array_filter([self::digits($eva['customer']['phone'] ?? ''), self::digits($eva['recipient']['phone'] ?? '')]);
        $lines = [];
        foreach ($eva['items'] ?? [] as $item) {
            $lines[(string) ($item['article'] ?? '')] = ($lines[(string) ($item['article'] ?? '')] ?? 0) + (int) ($item['quantity'] ?? 0);
        }
        ksort($lines);
        $byTtn = $byContent = [];
        foreach ($crmOrders as $crm) {
            if ((int) ($crm['source_id'] ?? 0) !== Maruderm_Eva_Order_Policy::SOURCE_ID || (string) ($crm['source_uuid'] ?? '') !== '') {
                continue;
            }
            $ttn = trim((string) ($crm['shipping']['tracking_code'] ?? ''));
            if ($evaTtn !== '' && $ttn !== '' && hash_equals($evaTtn, $ttn)) { $byTtn[] = (int) $crm['id']; continue; }
            if ($requireTracking) { continue; }
            $crmLines = [];
            foreach ($crm['products'] ?? [] as $p) {
                $sku = (string) ($p['offer']['sku'] ?? $p['sku'] ?? '');
                $crmLines[$sku] = ($crmLines[$sku] ?? 0) + (int) ($p['quantity'] ?? 0);
            }
            ksort($crmLines);
            $crmPhones = array_filter([self::digits($crm['buyer']['phone'] ?? ''), self::digits($crm['shipping']['recipient_phone'] ?? '')]);
            if ($crmLines === $lines && array_intersect($phones, $crmPhones)
                && abs((float) ($crm['grand_total'] ?? 0) - (float) ($eva['price'] ?? -1)) < 0.01) {
                $byContent[] = (int) $crm['id'];
            }
        }
        return $byTtn ?: $byContent;
    }

    private static function fullName(array $person): string
    {
        return trim(preg_replace('/\s+/', ' ', implode(' ', [
            (string) ($person['last_name'] ?? ''), (string) ($person['first_name'] ?? ''), (string) ($person['middle_name'] ?? ''),
        ])));
    }

    /** Last nine digits identify a Ukrainian mobile number regardless of +380/0 prefix. */
    private static function digits($phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        return strlen($digits) >= 9 ? substr($digits, -9) : '';
    }
}
