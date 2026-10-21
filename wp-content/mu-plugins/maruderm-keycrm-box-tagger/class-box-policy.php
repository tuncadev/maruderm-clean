<?php
/**
 * Chooses the Nova Poshta box for a KeyCRM order from its product sizes (owner rule 2026-10-21):
 * small box for at most two units that each fit it, big box otherwise, manual when even the big box is too full.
 * KeyCRM automation then creates the TTN with the matching shipment template.
 */
final class Maruderm_KeyCRM_Box_Policy
{
    public const SMALL = 'small';
    public const BIG = 'big';
    public const MANUAL = 'manual';

    /** Inner box sizes in cm (owner 2026-10-21). */
    public const BOXES = [self::SMALL => [12, 15, 9], self::BIG => [25, 17, 9]];
    public const SMALL_MAX_UNITS = 2;

    /** KeyCRM order tags created 2026-10-21; TTN triggers match on these. */
    public const TAGS = [self::SMALL => 5, self::BIG => 6, self::MANUAL => 7];

    /**
     * @param array $lines each ['sku' => string, 'quantity' => int, 'dims' => [l, w, h] in cm or null]
     * @return array{box: string, reason: string, missing: string[]}
     */
    public static function choose(array $lines): array
    {
        $units = 0;
        $missing = [];
        foreach ($lines as $line) {
            $units += max(0, (int) ($line['quantity'] ?? 0));
            if (! self::validDims($line['dims'] ?? null)) { $missing[] = (string) ($line['sku'] ?? ''); }
        }
        if ($units < 1) {
            return ['box' => self::MANUAL, 'reason' => 'Замовлення без товарів', 'missing' => []];
        }
        if ($missing) {
            // Owner rule: unknown sizes are treated as the big box and flagged so the sizes get filled in.
            return ['box' => self::BIG, 'reason' => 'Немає габаритів товару; обрано велику коробку', 'missing' => $missing];
        }
        if ($units <= self::SMALL_MAX_UNITS && self::fill($lines, self::BOXES[self::SMALL]) <= 1.0) {
            return ['box' => self::SMALL, 'reason' => 'До 2 одиниць, усі поміщаються', 'missing' => []];
        }
        if (self::fill($lines, self::BOXES[self::BIG]) <= 1.0) {
            return ['box' => self::BIG, 'reason' => $units > self::SMALL_MAX_UNITS ? '3 і більше одиниць' : 'Товар не поміщається в малу коробку', 'missing' => []];
        }
        return ['box' => self::MANUAL, 'reason' => 'Не поміщається у велику коробку: ТТН вручну або дві посилки', 'missing' => []];
    }

    /**
     * Share of the box each line uses: quantity / units of that product that fit the box alone (axis-aligned grid,
     * any orientation). A sum above 1 means the order does not fit; an item that cannot fit at all returns INF.
     */
    public static function fill(array $lines, array $box): float
    {
        $sum = 0.0;
        foreach ($lines as $line) {
            $capacity = self::capacity($line['dims'], $box);
            if ($capacity < 1) { return INF; }
            $sum += max(0, (int) $line['quantity']) / $capacity;
        }
        return $sum;
    }

    public static function capacity(array $dims, array $box): int
    {
        $best = 0;
        foreach ([[0, 1, 2], [0, 2, 1], [1, 0, 2], [1, 2, 0], [2, 0, 1], [2, 1, 0]] as $p) {
            $count = (int) floor($box[0] / $dims[$p[0]]) * (int) floor($box[1] / $dims[$p[1]]) * (int) floor($box[2] / $dims[$p[2]]);
            $best = max($best, $count);
        }
        return $best;
    }

    private static function validDims($dims): bool
    {
        return is_array($dims) && count($dims) === 3 && min(array_map('floatval', $dims)) > 0;
    }
}
