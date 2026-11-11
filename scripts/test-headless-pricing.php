<?php
/** Run with wp eval-file scripts/test-headless-pricing.php; no product saves. */

if (! defined('ABSPATH') || ! class_exists('WC_Product_Simple')) {
    throw new RuntimeException('Run inside the local WooCommerce installation.');
}

$cases = [
    'regular' => ['685.00', '', '685.00', 'instock', 685.0, 685.0],
    'sale' => ['685.00', '630.00', '630.00', 'instock', 630.0, 685.0],
    'four-digit sale' => ['1685.00', '1630.00', '1630.00', 'instock', 1630.0, 1685.0],
    'unavailable with retained prices' => ['685.00', '630.00', '630.00', 'outofstock', null, null],
    'absent' => ['', '', '', 'instock', null, null],
    'zero' => ['0', '', '0', 'instock', 0.0, 0.0],
];

foreach ($cases as $label => [$regular, $sale, $active, $stock, $expected, $expectedRegular]) {
    $product = new WC_Product_Simple();
    $product->set_tax_status('none');
    $product->set_regular_price($regular);
    $product->set_sale_price($sale);
    $product->set_price($active);
    $product->set_stock_status($stock);
    $actual = Maruderm_Headless_Pricing::amount($product);
    if ($actual !== $expected || Maruderm_Headless_Pricing::amount($product, true) !== $expectedRegular) {
        throw new RuntimeException('Typed price mismatch: ' . $label);
    }
    if ($expected !== null) {
        $html = $product->get_price_html();
        preg_match('/<ins>(.*?)<\/ins>/s', $html, $saleMatch);
        $visible = html_entity_decode(wp_strip_all_tags($saleMatch[1] ?? $html), ENT_QUOTES, 'UTF-8');
        $display = number_format($expected, wc_get_price_decimals(), wc_get_price_decimal_separator(), wc_get_price_thousand_separator());
        if (! str_contains($visible, $display)) {
            throw new RuntimeException('Visible amount mismatch: ' . $label);
        }
    } elseif ($stock === 'outofstock' && str_contains($product->get_price_html(), 'woocommerce-Price-amount')) {
        throw new RuntimeException('Unavailable price was exposed.');
    } elseif ($active === '' && $product->get_price_html() !== '') {
        throw new RuntimeException('Absent price was exposed.');
    }
    echo 'PASS: ' . $label . "\n";
}

// The sampled product is read only; exercise the registered GraphQL contract.
$slug = 'delikatnyi-enzymnyi-fruktovyi-pilinh-pudra-60-h';
foreach (['uk', 'ru'] as $language) {
    $result = graphql(['query' => '{ marudermProduct(slug: "' . $slug . '", language: "' . $language . '") { databaseId price regularPrice currency } }']);
    $detail = $result['data']['marudermProduct'] ?? null;
    if (! empty($result['errors']) || ! is_array($detail)) {
        throw new RuntimeException('Product pricing GraphQL contract failed: ' . $language);
    }
    $source = wc_get_product($detail['databaseId']);
    $catalog = maruderm_map_catalog_product(new \Maruderm\Catalog\CatalogRepository(), $source, $language);
    foreach (['price', 'regularPrice', 'currency'] as $key) {
        if ($catalog[$key] !== $detail[$key]) {
            throw new RuntimeException('Product/catalog mismatch: ' . $key);
        }
    }
    if ($detail['currency'] !== 'UAH' || $detail['price'] !== 630.0 || $detail['regularPrice'] !== 685.0) {
        throw new RuntimeException('Sample price changed; review fixture expectations.');
    }
    echo 'PASS: sampled product and catalog GraphQL amounts (' . $language . ")\n";
}
