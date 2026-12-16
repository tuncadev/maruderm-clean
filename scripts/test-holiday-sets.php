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

// Only the connector's pure line builder. No plugin bootstrap, client, or order save.
$connector = WP_PLUGIN_DIR . '/woo-keycrm/include/';
require_once $connector . 'class-wc-keycrm-plugin.php';
require_once $connector . 'abstracts/class-wc-keycrm-abstracts-data.php';
require_once $connector . 'order/class-wc-keycrm-order-item.php';

$check_discount = static function ( int $expected_sets, int $expected_lines ) use ( $cart, $check ): void {
    $order = new WC_Order();
    WC()->checkout()->create_order_line_items( $order, $cart );
    $builder = new WC_Keycrm_Order_Item( [] );
    $payload = [ 'items' => [], 'discountManualAmount' => 0 ];
    $regular = $payable = $loose_discount = 0;
    foreach ( $order->get_items() as $item ) {
        $row = $builder->build( $item )->get_data();
        $builder->reset_data();
        $payload['items'][] = $row;
        $paid = (int) round( 100 * ( $item->get_total() + $item->get_total_tax() ) );
        $payable += $paid;
        if ( $item->get_meta( Holiday\TAG ) ) {
            $unit = (int) round( 100 * $item->get_product()->get_regular_price() );
            $check( (int) round( $row['initialPrice'] * 100 ) === $unit, 'Original price' );
            $regular += $unit * $item->get_quantity();
        } else {
            $loose_discount += (int) round( 100 * $row['discountManualAmount'] * $row['quantity'] );
            $payable -= $paid;
        }
    }
    $mapped = apply_filters( 'keycrm_process_order', $payload, $order );
    $discount = (int) round( $mapped['discountManualAmount'] * 100 );
    $check( ! $order->get_id() && count( $mapped['items'] ) === $expected_lines, 'Unsaved order lines' );
    $check( $payable === $expected_sets * 100 && $discount === $regular - $payable, 'Combined set discount' );
    foreach ( array_values( $order->get_items() ) as $index => $item ) {
        $row = $mapped['items'][ $index ];
        $check( $item->get_meta( Holiday\TAG ) ? 0.0 === (float) $row['discountManualAmount']
            : $row === $payload['items'][ $index ], 'Set discount applied once, loose item untouched' );
    }
    $check( $discount + $loose_discount === (int) round( 100 * ( $cart->get_discount_total() + $cart->get_discount_tax() ) ), 'Cart discount' );
};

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
    $check_discount( $price, count( $members ) );
    Holiday\update( $offer( $slug ) + [ 'quantity' => 0 ] );
}

// Two sets share SKU 8682397030956. Each needs its own price allocation.
foreach ( [ 'radiance', 'premium-snail', 'winter-hydration' ] as $slug ) {
    Holiday\update( $offer( $slug ) );
}
$check_discount( 5597, 11 );
Holiday\update( $offer( 'radiance' ) + [ 'quantity' => 2 ] );
$check_discount( 7496, 11 );
Holiday\update( $offer( 'premium-snail' ) + [ 'quantity' => 0 ] );
$check_discount( 5597, 8 );
$cart->empty_cart( false );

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

$virtual_coupon = static function ( $data, $code ) {
    return 'holiday-test-unsaved' === $code ? [ 'discount_type' => 'percent', 'amount' => 10 ] : $data;
};
add_filter( 'woocommerce_get_shop_coupon_data', $virtual_coupon, 10, 2 );
try {
    $check( $cart->apply_coupon( 'holiday-test-unsaved' ), 'Virtual coupon' );
    $cart->calculate_totals();
    $check( $cart->get_coupon_discount_amount( 'holiday-test-unsaved' ) > 0, 'Loose product coupon' );
    $check_discount( 1799, 5 );
    $cart->remove_coupon( 'holiday-test-unsaved' );
} finally {
    remove_filter( 'woocommerce_get_shop_coupon_data', $virtual_coupon );
}

$group = Holiday\groups( $cart )['winter-hydration'];
$cart->remove_cart_item( array_key_first( $group ) );
$check( $controller->get_cart_errors()->has_errors(), 'Broken set must block checkout' );
$cart->empty_cart( false );
WP_CLI::success( 'Seven sets, combined KeyCRM savings, overlapping SKUs, quantities, removal, rollback, stock, mixed coupon and incomplete set.' );
