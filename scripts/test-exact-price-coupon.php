<?php
// Offline hook-contract tests. No WP bootstrap, DB or external services.
define( 'ABSPATH', __DIR__ );
define( 'WC_ROUNDING_PRECISION', 6 );
$hooks = [];
$currency = 'UAH';
$tax_included = true;
function add_filter( $name, $callback, $priority = 10, $arguments = 1 ) {
	$GLOBALS['hooks'][ $name ] = $callback;
}
function apply_filters( $name, $value, ...$arguments ) {
	return isset( $GLOBALS['hooks'][ $name ] ) ? ( $GLOBALS['hooks'][ $name ] )( $value, ...$arguments ) : $value;
}
function get_option( $key, $default ) { return 'woocommerce_calc_discounts_sequentially' === $key ? 'yes' : $default; }
function absint( $value ) { return abs( (int) $value ); }
function is_wp_error( $value ) { return false; }
function wc_add_number_precision( $value ) { return round( $value * 100, 4 ); }
function wc_add_number_precision_deep( $value ) { return wc_add_number_precision( $value ); }
function wc_remove_number_precision( $value ) { return $value / 100; }
function wc_round_discount( $value, $precision ) { return round( $value, $precision, PHP_ROUND_HALF_DOWN ); }
function __( $message, $domain ) { return $message; }
function get_woocommerce_currency() { return $GLOBALS['currency']; }
function wc_prices_include_tax() { return $GLOBALS['tax_included']; }
function wc_get_price_decimals() { return 2; }

class WC_Coupon {
	public $type = 'maruderm_exact_price';
	public $code = 'maru-care-fixed';
	public $ids = [ 5840, 6015, 5991 ];
	public $individual = true;
	public $amount = '0';
	public $limit = null;
	public function get_discount_type() { return $this->type; }
	public function get_code() { return $this->code; }
	public function get_product_ids() { return $this->ids; }
	public function get_individual_use() { return $this->individual; }
	public function get_amount() { return $this->amount; }
	public function get_discount_amount( $unit_price, $item, $single ) {
		return apply_filters( 'woocommerce_coupon_get_discount_amount', 0.0, $unit_price, $item, $single, $this );
	}
	public function is_valid_for_product( $product, $values = [] ) {
		return apply_filters( 'woocommerce_coupon_is_valid_for_product', in_array( $product->get_id(), $this->ids, true ), $product, $this, $values );
	}
	public function is_valid_for_cart() { return false; }
	public function get_limit_usage_to_x_items() { return $this->limit; }
	public function set_discount_type( $type ) { $this->type = $type; }
	public function set_product_ids( $ids ) { $this->ids = $ids; }
	public function set_individual_use( $value ) { $this->individual = $value; }
	public function set_amount( $value ) { $this->amount = $value; }
	public function set_limit_usage_to_x_items( $value ) { $this->limit = $value; }
}

class WC_Product {
	public function __construct( private int $id, private string $sku, private string $type = 'simple', private float $price = 0.0 ) {}
	public function is_type( $type ) { return $type === $this->type; }
	public function get_id() { return $this->id; }
	public function get_sku() { return $this->sku; }
	public function get_price() { return $this->price; }
}

class WC_Cart {
	public function __construct( private array $items ) {}
	public function get_cart() { return $this->items; }
}

class WC_Order {
	public function __construct( private array $items, private string $currency = 'UAH' ) {}
	public function get_currency() { return $this->currency; }
	public function get_items() { return $this->items; }
	public function get_prices_include_tax() { return true; }
}

class WC_Order_Item_Product {
	public function __construct( private int $id, private WC_Product $product, private int $quantity, private float $subtotal, private float $subtotal_tax ) {}
	public function get_id() { return $this->id; }
	public function get_product() { return $this->product; }
	public function get_quantity() { return $this->quantity; }
	public function get_subtotal() { return $this->subtotal; }
	public function get_subtotal_tax() { return $this->subtotal_tax; }
}

function check( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	++$GLOBALS['checks'];
}

$checks = 0;
require __DIR__ . '/../wp-content/mu-plugins/maruderm-exact-price-coupon.php';

$coupon = new WC_Coupon();
$validate = $hooks['woocommerce_coupon_is_valid'];
$eligible = $hooks['woocommerce_coupon_is_valid_for_product'];
$calculate = $hooks['woocommerce_coupon_get_discount_amount'];
check( isset( $hooks['woocommerce_coupon_discount_types']( [ 'percent' => 'Percent' ] )[$coupon->type] ), 'Custom discount type not registered.' );
check( in_array( $coupon->type, $hooks['woocommerce_product_coupon_types']( [ 'percent' ] ), true ), 'Product type not registered.' );
check( ! isset( $hooks['woocommerce_cart_coupon_types'] ), 'Must not be a cart-wide type.' );
check( $validate( true, $coupon ) && ! $validate( false, $coupon ), 'Core coupon validation must be preserved.' );

$bundle = 0;
foreach ( [
	[ 5840, '8682397030673', 340, 565, 615 ],
	[ 6015, '8682397030857', 380, 630, 690 ],
	[ 5991, '8682397033469', 455, 755, 825 ],
] as [ $id, $sku, $target, $sale, $regular ] ) {
	$product = new WC_Product( $id, $sku );
	$item = [ 'data' => $product, 'quantity' => 3 ];
	check( $eligible( true, $product, $coupon ) && ! $eligible( false, $product, $coupon ), 'Native product restriction must be preserved.' );
	foreach ( [ $sale, $regular, $target, $target + 23.47 ] as $price ) {
		$discount = $calculate( 0, $price, $item, true, $coupon );
		check( abs( ( $price - $discount ) * 3 - $target * 3 ) < 0.00001, 'Target must not depend on current price or quantity.' );
	}
	check( 0 === $calculate( 0, $target - 1, $item, true, $coupon ), 'Discount must not increase a lower catalog price.' );
	$bundle += $sale - $calculate( 0, $sale, $item, true, $coupon );
}
check( 1175.0 === $bundle, 'One of each must total 1175 UAH before shipping.' );

foreach ( [ new WC_Product( 9999, '8682397030673' ), new WC_Product( 5840, 'wrong' ), new WC_Product( 5840, '8682397030673', 'variation' ) ] as $invalid_product ) {
	check( ! $eligible( true, $invalid_product, $coupon ), 'Unrelated or misidentified product eligible.' );
	check( 0 === $calculate( 0, 565, [ 'data' => $invalid_product ], true, $coupon ), 'Unrelated or misidentified product discounted.' );
}
check( 0 === $calculate( 0, 565, null, true, $coupon ), 'Must not discount a non-cart product.' );
foreach ( [ 'code' => 'different', 'ids' => [], 'individual' => false, 'amount' => '1', 'limit' => 1 ] as $property => $invalid_value ) {
	$invalid_coupon = clone $coupon;
	$invalid_coupon->$property = $invalid_value;
	check( ! $validate( true, $invalid_coupon ), 'Must reject invalid coupon ' . $property );
}
$currency = 'USD';
check( ! $validate( true, $coupon ), 'Must reject another currency.' );
$currency = 'UAH';
$tax_included = false;
check( ! $validate( true, $coupon ), 'Must reject a tax-exclusive catalog.' );
$tax_included = true;

$ordinary = clone $coupon;
$ordinary->type = 'fixed_product';
check( $validate( true, $ordinary ) && ! $validate( false, $ordinary ), 'Ordinary coupon validity changed.' );
check( $eligible( true, $invalid_product, $ordinary ), 'Ordinary coupon eligibility changed.' );
check( 42 === $calculate( 42, 565, null, true, $ordinary ), 'Ordinary coupon discount changed.' );
// Load the shipped Woo engine to verify its minor-unit arithmetic and quantity
// multiplication on both a cart and an already-represented order (no WP/DB).
require __DIR__ . '/../wp-content/plugins/woocommerce/src/Utilities/NumberUtil.php';
require __DIR__ . '/../wp-content/plugins/woocommerce/includes/class-wc-discounts.php';

$serum = new WC_Product( 5840, '8682397030673', 'simple', 565.0 );
$gel = new WC_Product( 6015, '8682397030857', 'simple', 690.0 );
$shampoo = new WC_Product( 5991, '8682397033469', 'simple', 799.99 );
$unrelated = new WC_Product( 9900, 'unrelated', 'simple', 100.0 );
$cart = new WC_Cart( [
	'serum' => [ 'data' => $serum, 'quantity' => 2 ],
	'gel' => [ 'data' => $gel, 'quantity' => 1 ],
	'shampoo' => [ 'data' => $shampoo, 'quantity' => 1 ],
	'unrelated' => [ 'data' => $unrelated, 'quantity' => 1 ],
] );
$engine = new WC_Discounts( $cart );
check( true === $engine->apply_coupon( $coupon, false ), 'Core failed to apply the custom type.' );
$discounts = $engine->get_discounts_by_item( true );
check( 45000 === (int) $discounts['serum'], 'Core did not apply the serum target for both units.' );
check( 31000 === (int) $discounts['gel'], 'Core did not apply the target after a sale change.' );
check( 34499 === (int) $discounts['shampoo'], 'Core did not round a fractional current price correctly.' );
check( 0 === (int) $discounts['unrelated'], 'Core discounted an unrelated line.' );

$orderLine = new WC_Order_Item_Product( 12, $serum, 2, 941.67, 188.33 );
$orderEngine = new WC_Discounts( new WC_Order( [ $orderLine ] ) );
check( true === $orderEngine->apply_coupon( $coupon, false ), 'Core order recalculation failed.' );
check( 45000 === (int) $orderEngine->get_discounts_by_item( true )[12], 'Core order recalculation lost the gross discount.' );

$snapshot = new class() {
	public function get_meta( $key, $single ) {
		return '[99,"maru-care-fixed","maruderm_exact_price",0]';
	}
};
$fallback = clone $ordinary;
$fallback->type = 'fixed_cart';
$fallback->amount = 225;
$fallback->ids = [];
$fallback->individual = false;
$recover = $hooks['woocommerce_order_recalculate_coupons_coupon_object'];
$recovered = $recover( $fallback, $coupon->code, $snapshot, new WC_Order( [ $orderLine ] ) );
check( $recovered !== $fallback && $recovered->type === $coupon->type && $validate( true, $recovered ), 'Deleted or modified order coupon must retain exact campaign scope on recalc.' );
check( $recover( $ordinary, 'ordinary', $snapshot, new WC_Order( [ $orderLine ] ) ) === $ordinary, 'Order hook altered an unrelated coupon.' );
check( null === $recover( $fallback, $coupon->code, $snapshot, new WC_Order( [ $orderLine ], 'USD' ) ), 'Order hook must not apply UAH pricing to USD orders.' );

echo "PASS: {$checks} exact-price coupon checks.\n";
