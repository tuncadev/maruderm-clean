<?php
/** Exact, sanitized create/readback evidence. No buyer, shipping address or payment credentials are retained. */
final class Maruderm_Eva_Create_Evidence
{
    /** KeyCRM numeric IDs are exact positive integers, not float/boolean coercions. */
    public static function positiveInt(mixed $value): ?int
    {
        if (! is_int($value) && ! (is_string($value) && preg_match('/^[1-9]\d*$/D', $value))) { return null; }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }

    /** EVA sellable quantities are whole units; no rounding or fractional coercion. */
    private static function quantity(mixed $value): ?int
    {
        if (is_float($value)) {
            if (! is_finite($value) || floor($value) !== $value || $value <= 0) { return null; }
            $value = sprintf('%.0F', $value);
        }
        if (is_string($value) && preg_match('/^([1-9]\d*)\.0+$/D', $value, $match)) { $value = $match[1]; }
        return self::positiveInt($value);
    }

    /** Compare submitted UAH monetary values in exact minor units; reject unknown/sub-cent values. */
    private static function cents(mixed $value): ?int
    {
        if (is_float($value)) {
            if (! is_finite($value) || $value < 0) { return null; }
            $decimal = sprintf('%.2F', $value);
            if ((float) $decimal !== $value) { return null; }
            $value = $decimal;
        }
        if (is_int($value)) { $value = (string) $value; }
        if (! is_string($value) || ! preg_match('/^(0|[1-9]\d*)(?:\.(\d{1,2})0*)?$/D', $value, $parts)) { return null; }
        $digits = ltrim($parts[1] . str_pad($parts[2] ?? '', 2, '0'), '0');
        $minor = filter_var($digits === '' ? '0' : $digits, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $minor === false ? null : $minor;
    }

    /** KeyCRM reference specifies UTC; only exact second precision and explicit UTC are supported. */
    private static function utcInstant(mixed $value): ?string
    {
        if (! is_string($value)) { return null; }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})(?:\.0{1,6})?(?:Z|\+00:00)$/D', $value, $parts)) {
            $value = $parts[1] . ' ' . $parts[2];
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value)) { return null; }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        if (! $date || $date->format('Y-m-d H:i:s') !== $value) { return null; }
        return $value;
    }

    /** Exact multiset, not a sum per SKU. Conflicting direct and linked SKU is ambiguous. */
    private static function lines(mixed $products): ?array
    {
        if (! is_array($products) || ! array_is_list($products) || $products === []) { return null; }
        $lines = [];
        foreach ($products as $line) {
            if (! is_array($line)) { return null; }
            $direct = $line['sku'] ?? null;
            $offer = $line['offer'] ?? null;
            if ($offer !== null && ! is_array($offer)) { return null; }
            $linked = is_array($offer) ? ($offer['sku'] ?? null) : null;
            if (($direct !== null && ! is_string($direct)) || ($linked !== null && ! is_string($linked))) { return null; }
            // An empty association is absent evidence; a nonempty exact SKU in the
            // other documented field suffices, but two conflicting SKUs never do.
            $direct = $direct === '' ? null : $direct;
            $linked = $linked === '' ? null : $linked;
            if ($direct !== null && $linked !== null && $direct !== $linked) { return null; }
            $sku = $linked ?? $direct;
            $name = $line['name'] ?? null;
            $quantity = self::quantity($line['quantity'] ?? null);
            $price = self::cents($line['price'] ?? null);
            if (! is_string($sku) || $sku === '' || ! is_string($name) || $name === '' || $quantity === null || $price === null || $price <= 0) { return null; }
            $lines[] = [$sku, $name, $quantity, $price];
        }
        usort($lines, static fn(array $a, array $b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
        return $lines;
    }

    public static function expected(array $payload): array
    {
        $source = self::positiveInt($payload['source_id'] ?? null);
        $uuid = $payload['source_uuid'] ?? null;
        $instant = self::utcInstant($payload['ordered_at'] ?? null);
        $lines = self::lines($payload['products'] ?? null);
        $total = self::cents($payload['payments'][0]['amount'] ?? null);
        if ($source !== Maruderm_Eva_Order_Policy::SOURCE_ID || ! is_string($uuid) || $uuid === '' ||
            $instant === null || $lines === null || $total === null || $total <= 0) {
            throw new RuntimeException('Не вдалося сформувати точні докази створення KeyCRM');
        }
        // Cross-check line arithmetic before admitting a POST. Refuse overflow.
        $sum = 0;
        foreach ($lines as $line) {
            if ($line[3] > intdiv(PHP_INT_MAX - $sum, $line[2])) {
                throw new RuntimeException('Не вдалося сформувати точні докази створення KeyCRM');
            }
            $sum += $line[2] * $line[3];
        }
        if ($sum !== $total) { throw new RuntimeException('Не вдалося сформувати точні докази створення KeyCRM'); }
        return ['source_id' => $source, 'source_uuid' => $uuid, 'ordered_at' => $instant, 'lines' => $lines, 'total_cents' => $total];
    }

    public static function matches(array $expected, array $verified, int $crmId): bool
    {
        return self::positiveInt($verified['id'] ?? null) === $crmId
            && ($expected['source_id'] ?? null) === Maruderm_Eva_Order_Policy::SOURCE_ID
            && self::positiveInt($verified['source_id'] ?? null) === $expected['source_id']
            && is_string($expected['source_uuid'] ?? null) && $expected['source_uuid'] !== ''
            && ($verified['source_uuid'] ?? null) === $expected['source_uuid']
            && self::utcInstant($expected['ordered_at'] ?? null) !== null
            && self::utcInstant($verified['ordered_at'] ?? null) === $expected['ordered_at']
            && is_array($expected['lines'] ?? null) && $expected['lines'] !== []
            && self::lines($verified['products'] ?? null) === $expected['lines']
            && is_int($expected['total_cents'] ?? null) && $expected['total_cents'] > 0
            && self::cents($verified['grand_total'] ?? null) === $expected['total_cents'];
    }
}
