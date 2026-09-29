<?php
/** Run with: wp eval-file scripts/eva/audit-catalog.php -- <output.json> */
if (! defined('ABSPATH')) { exit(1); }

$token = (new KeyCRM_Sync_Config())->get_token();
if ($token === '') { throw new RuntimeException('KeyCRM token is unavailable.'); }
$fetch = static function (string $route) use ($token): array {
    $rows = [];
    $expected = null;
    for ($page = 1; $page <= 100; $page++) {
        if ($page > 1) { usleep(1100000); }
        $response = wp_remote_get("https://openapi.keycrm.app/v1/{$route}?limit=50&page={$page}", [
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'],
            'redirection' => 0, 'timeout' => 30,
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            throw new RuntimeException("KeyCRM {$route} read failed on page {$page}.");
        }
        $body = json_decode(wp_remote_retrieve_body($response), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($body['data'] ?? null) || (int) ($body['current_page'] ?? 0) !== $page || ! isset($body['total'], $body['last_page'])) {
            throw new RuntimeException("Invalid KeyCRM {$route} pagination.");
        }
        $expected ??= (int) $body['total'];
        if ($expected !== (int) $body['total']) { throw new RuntimeException("KeyCRM {$route} changed during audit."); }
        array_push($rows, ...$body['data']);
        if ($page >= (int) $body['last_page']) {
            if (count($rows) !== $expected) { throw new RuntimeException("Incomplete KeyCRM {$route} read."); }
            return $rows;
        }
    }
    throw new RuntimeException("KeyCRM {$route} page limit exceeded.");
};
$stocks = $fetch('offers/stocks');
$offers = $fetch('offers');
$products = $fetch('products');
$bySku = static function (array $rows, string $source): array {
    $indexed = [];
    foreach ($rows as $row) {
        $sku = trim((string) ($row['sku'] ?? ''));
        if ($sku === '' || isset($indexed[$sku])) { throw new RuntimeException("Duplicate or missing {$source} SKU: {$sku}."); }
        $indexed[$sku] = $row;
    }
    return $indexed;
};
$stockBySku = $bySku($stocks, 'stock');
$offerBySku = $bySku($offers, 'offer');
$productBySku = $bySku($products, 'product');
$wooBySku = [];
foreach (get_posts(['post_type' => 'product', 'post_status' => 'publish', 'fields' => 'ids', 'numberposts' => -1, 'suppress_filters' => true]) as $id) {
    if (pll_get_post_language($id, 'slug') !== 'uk') { continue; }
    $product = wc_get_product($id);
    $sku = trim($product->get_sku('edit'));
    if ($sku === '' || isset($wooBySku[$sku])) { throw new RuntimeException("Duplicate or missing WooCommerce SKU: {$sku}."); }
    $wooBySku[$sku] = $product;
}
$issues = ['missing_keycrm_stock' => [], 'missing_keycrm_offer' => [], 'missing_keycrm_product' => [],
    'keycrm_only_stock' => [], 'keycrm_only_offer' => [], 'keycrm_only_product' => [],
    'offer_barcode_mismatch' => [], 'product_barcode_mismatch' => [], 'offer_product_link_mismatch' => [],
    'price_mismatch' => [], 'missing_woo_price_with_available_stock' => [],
    'woo_stock_status_mismatch' => [], 'keycrm_missing_images' => [], 'keycrm_missing_description' => []];
$availableUnits = 0;
$priced = 0;
foreach ($wooBySku as $sku => $woo) {
    $sku = (string) $sku;
    $stock = $stockBySku[$sku] ?? null;
    $offer = $offerBySku[$sku] ?? null;
    $product = $productBySku[$sku] ?? null;
    if (! $stock) { $issues['missing_keycrm_stock'][] = $sku; }
    if (! $offer) { $issues['missing_keycrm_offer'][] = $sku; }
    if (! $product) { $issues['missing_keycrm_product'][] = $sku; }
    if (! $stock || ! $offer || ! $product) { continue; }
    $available = max(0, (int) $stock['quantity'] - (int) $stock['reserve']);
    $availableUnits += $available;
    if ((string) ($offer['barcode'] ?? '') !== $sku) { $issues['offer_barcode_mismatch'][] = $sku; }
    if ((string) ($product['barcode'] ?? '') !== $sku) { $issues['product_barcode_mismatch'][] = $sku; }
    if ((int) ($offer['product_id'] ?? 0) !== (int) ($product['id'] ?? -1) || (int) $stock['id'] !== (int) $offer['id']) {
        $issues['offer_product_link_mismatch'][] = $sku;
    }
    $wooPrice = $woo->get_regular_price('edit');
    if ($wooPrice !== '') { $priced++; }
    if ($wooPrice === '' && $available > 0) { $issues['missing_woo_price_with_available_stock'][] = $sku; }
    if ($wooPrice !== '' && abs((float) $wooPrice - (float) $offer['price']) > 0.009) { $issues['price_mismatch'][] = $sku; }
    if (($available > 0) !== $woo->is_in_stock()) { $issues['woo_stock_status_mismatch'][] = $sku; }
    if (empty($product['thumbnail_url']) && empty($product['attachments_data'])) { $issues['keycrm_missing_images'][] = $sku; }
    if (trim(strip_tags((string) ($product['description'] ?? ''))) === '') { $issues['keycrm_missing_description'][] = $sku; }
}
foreach (['stock' => $stockBySku, 'offer' => $offerBySku, 'product' => $productBySku] as $source => $rows) {
    $issues['keycrm_only_' . $source] = array_values(array_diff(array_keys($rows), array_keys($wooBySku)));
}
$counts = array_map('count', $issues);
$report = ['source' => 'production WordPress database snapshot and live KeyCRM reads', 'generated_at_utc' => gmdate('c'),
    'woo_products' => count($wooBySku), 'woo_priced_products' => $priced, 'keycrm_stocks' => count($stocks),
    'keycrm_offers' => count($offers), 'keycrm_products' => count($products), 'available_units' => $availableUnits,
    'issue_counts' => $counts, 'issue_skus' => $issues,
    'notes' => ['WooCommerce names are Ukrainian while KeyCRM names are English by project rule; text equality is not expected.',
        'KeyCRM images and descriptions are informational; EVA feed will use WordPress content.']];
$output = $args[0] ?? '';
if ($output === '') { throw new RuntimeException('Output path required.'); }
if (file_put_contents($output, wp_json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n") === false) {
    throw new RuntimeException('Cannot write audit report.');
}
echo wp_json_encode(['generated_at_utc' => $report['generated_at_utc'], 'woo_products' => $report['woo_products'],
    'keycrm_stocks' => $report['keycrm_stocks'], 'available_units' => $availableUnits, 'issue_counts' => $counts], JSON_PRETTY_PRINT) . "\n";
