<?php
/** Run with wp eval-file scripts/test-holiday-sets.php. Guest cart, no saved orders. */

use Maruderm\Retail\HolidaySets as Holiday;
use Automattic\WooCommerce\StoreApi\Utilities\CartController;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== Maruderm_Environment::current()
    || get_current_user_id() || ! WC()->cart->is_empty() ) {
    throw new RuntimeException( 'An empty local guest cart is required.' );
}

$check = static function ( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
};
$cart = WC()->cart;
$controller = new CartController();
$controller->load_cart();

$offer = static function ( $slug ) {
    [ $price, $members ] = Holiday\OFFERS[ $slug ];
    return [ 'slug' => $slug, 'expectedPrice' => $price, 'productIds' => array_keys( $members ) ];
};

foreach ( Holiday\OFFERS as $slug => [ $price, $members ] ) {
    Holiday\update( $offer( $slug ) );
    $controller->validate_cart();
    $order = new WC_Order();
    WC()->checkout()->create_order_line_items( $order, $cart );
    $check( 0 === $order->get_id(), 'Unexpected saved order' );
    $total = 0;
    $ids = [];
    foreach ( $order->get_items() as $item ) {
        $check( $slug === $item->get_meta( Holiday\TAG ) && 1 === $item->get_quantity(), 'Set metadata' );
        $total += (int) round( 100 * ( $item->get_total() + $item->get_total_tax() ) );
        $ids[] = $item->get_product_id();
    }
    $check( $ids === array_keys( $members ) && $total === $price * 100, $slug . ' order lines' );
    Holiday\update( $offer( $slug ) + [ 'quantity' => 0 ] );
}

$controller->add_to_cart( [ 'id' => 5890, 'quantity' => 1 ] );
$before = $cart->get_cart_hash();
$fail = static function ( $key, $id ) {
    if ( 5846 === $id ) {
        throw new RuntimeException( 'Simulated third-line failure' );
    }
};
add_action( 'woocommerce_add_to_cart', $fail, 99, 2 );
try {
    Holiday\update( $offer( 'winter-hydration' ) );
    $check( false, 'Expected simulated failure' );
} catch ( RuntimeException $error ) {
    $check( 'Simulated third-line failure' === $error->getMessage(), 'Unexpected failure' );
} finally {
    remove_action( 'woocommerce_add_to_cart', $fail, 99 );
}
$check( $before === $cart->get_cart_hash(), 'Existing cart was not restored' );

$unavailable = static fn( $status, $product ) => 5901 === $product->get_id() ? 'outofstock' : $status;
add_filter( 'woocommerce_product_get_stock_status', $unavailable, 10, 2 );
try {
    Holiday\update( $offer( 'winter-hydration' ) );
    $check( false, 'Expected stock rejection' );
} catch ( RouteException $error ) {
    $check( $before === $cart->get_cart_hash(), 'Out-of-stock cart changed' );
} finally {
    remove_filter( 'woocommerce_product_get_stock_status', $unavailable, 10 );
}

Holiday\update( $offer( 'winter-hydration' ) );
$coupon = new WC_Coupon();
$coupon->set_code( 'holiday-test-unsaved' );
$coupon->set_discount_type( 'percent' );
$coupon->set_amount( 10 );
$discounts = new WC_Discounts( $cart );
$discounts->apply_coupon( $coupon, false );
$loose = reset( $cart->cart_contents );
$check( (int) round( array_sum( $discounts->get_discounts_by_item() ) * 100 ) === (int) round( $loose['data']->get_price() * 10 ), 'Coupon leaked onto set' );

$group = Holiday\groups( $cart )['winter-hydration'];
$cart->remove_cart_item( array_key_first( $group ) );
$check( $controller->get_cart_errors()->has_errors(), 'Broken set must block checkout' );
$cart->empty_cart( false );
WP_CLI::success( 'Seven unsaved checkout lineups, rollback, unavailable member, mixed coupon and incomplete set.' );
