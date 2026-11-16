<?php
/** Offline price-editor regression: no WordPress database or product writes. */
define('ABSPATH', __DIR__);
$allowed = true;
function current_user_can($capability, $id) { return $GLOBALS['allowed']; }
function wp_unslash($value) { return stripslashes($value); }
function wc_format_decimal($value, $decimals = false) {
    $value = str_replace(',', '.', trim((string) $value));
    return $decimals === false ? $value : number_format((float) $value, $decimals, '.', '');
}
function wc_get_price_decimals() { return 2; }
function is_wp_error($value) { return $value instanceof WP_Error; }
class WP_Error { public function __construct(...$args) {} }
class WC_Admin_Meta_Boxes { public static array $errors = []; public static function add_error($message) { self::$errors[] = $message; } }
class WC_Product {
    public array $meta = ['wholesale_price' => '75.00', '_regular_price' => '150.00'];
    public function get_id() { return 123; }
    public function delete_meta_data($key) { unset($this->meta[$key]); }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
}
class WC_Product_Variation extends WC_Product {}
require __DIR__ . '/../wp-content/mu-plugins/maruderm-product-pricing-controls/class-price-policy.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-product-pricing-controls/class-wholesale-price-editor.php';
$editor = new Maruderm_Wholesale_Price_Editor(new Maruderm_Product_Pricing_Policy());
$checks = 0;
function check($value) { if (! $value) { throw new RuntimeException('Wholesale price editor regression failed.'); } $GLOBALS['checks']++; }
foreach (['-1', 'abc12', '1e4', '<script>', [], '1.2.3', 'INF'] as $bad) {
    $product = new WC_Product();
    $_POST = ['wholesale_price' => $bad];
    $before = count(WC_Admin_Meta_Boxes::$errors);
    $editor->save_product($product);
    check($product->meta['wholesale_price'] === '75.00' && count(WC_Admin_Meta_Boxes::$errors) === $before + 1);
}
foreach (['12.50' => '12.50', '12,50' => '12.50', '0' => '0.00'] as $input => $expected) {
    $product = new WC_Product(); $_POST = ['wholesale_price' => (string) $input];
    $editor->save_product($product);
    check($product->meta === ['wholesale_price' => $expected, '_regular_price' => '150.00']);
}
$product = new WC_Product(); $_POST = []; $editor->save_product($product);
check($product->meta['wholesale_price'] === '75.00');
$_POST = ['wholesale_price' => '']; $editor->save_product($product);
check(! isset($product->meta['wholesale_price']) && $product->meta['_regular_price'] === '150.00');
$allowed = false; $product = new WC_Product(); $_POST = ['wholesale_price' => '25']; $editor->save_product($product);
check($product->meta['wholesale_price'] === '75.00');
$allowed = true; $variation = new WC_Product_Variation(); $_POST = ['variable_wholesale_price' => [2 => '40,25']];
$editor->save_variation($variation, 1); check($variation->meta['wholesale_price'] === '75.00');
$editor->save_variation($variation, 2); check($variation->meta['wholesale_price'] === '40.25' && $variation->meta['_regular_price'] === '150.00');
echo "Wholesale price editor: $checks assertions passed (offline; no production writes).\n";
