<?php
/** Shared public display amounts for headless product and catalog consumers. */

if (! defined('ABSPATH')) {
    exit;
}

final class Maruderm_Headless_Pricing
{
    public static function amount(WC_Product $product, bool $regular = false): ?float
    {
        // Match the existing policy that hides all out-of-stock public prices.
        $value = $regular ? $product->get_regular_price() : $product->get_price();
        if (! $product->is_in_stock() || $value === '' || ! is_numeric($value)) {
            return null;
        }

        // Use the same tax display mode and precision as WooCommerce price HTML.
        $amount = wc_get_price_to_display($product, ['price' => (float) $value]);
        return is_finite($amount) && $amount >= 0
            ? (float) wc_format_decimal($amount, wc_get_price_decimals())
            : null;
    }
}
