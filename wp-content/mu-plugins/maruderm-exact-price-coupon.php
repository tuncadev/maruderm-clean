<?php
/**
 * Plugin Name: Maruderm exact-price retail coupon
 * Description: Applies target unit prices to the three products eligible for MARU-CARE-FIXED.
 */

namespace Maruderm\Retail\ExactPriceCoupon;

defined( 'ABSPATH' ) || exit;

const TYPE = 'maruderm_exact_price';
const CODE = 'maru-care-fixed';

// Catalog IDs and SKUs must both match. Amounts are gross UAH, as entered in this shop.
const TARGETS = [
	5840 => [ 'sku' => '8682397030673', 'price' => 340 ],
	6015 => [ 'sku' => '8682397030857', 'price' => 380 ],
	5991 => [ 'sku' => '8682397033469', 'price' => 455 ],
];

add_filter( 'woocommerce_coupon_discount_types', static function ( array $types ): array {
	$types[ TYPE ] = __( 'Maruderm exact unit price', 'maruderm' );
	return $types;
} );

add_filter( 'woocommerce_product_coupon_types', static function ( array $types ): array {
	$types[] = TYPE;
	return $types;
} );

function valid_configuration( \WC_Coupon $coupon ): bool {
	$product_ids = array_map( 'intval', $coupon->get_product_ids() );
	sort( $product_ids, SORT_NUMERIC );
	$target_ids = array_keys( TARGETS );
	sort( $target_ids, SORT_NUMERIC );

	return CODE === $coupon->get_code()
		&& $product_ids === $target_ids
		&& $coupon->get_individual_use()
		&& 0.0 === (float) $coupon->get_amount()
		&& null === $coupon->get_limit_usage_to_x_items()
		&& 'UAH' === get_woocommerce_currency()
		&& wc_prices_include_tax()
		&& 2 === wc_get_price_decimals();
}

add_filter( 'woocommerce_coupon_is_valid', static function ( bool $valid, \WC_Coupon $coupon ): bool {
	if ( TYPE !== $coupon->get_discount_type() ) {
		return $valid;
	}
	return $valid && valid_configuration( $coupon );
}, 10, 2 );

function target_for( $product ): ?int {
	if ( ! $product instanceof \WC_Product || ! $product->is_type( 'simple' ) ) {
		return null;
	}

	$target = TARGETS[ $product->get_id() ] ?? null;
	return $target && $target['sku'] === $product->get_sku() ? $target['price'] : null;
}

add_filter( 'woocommerce_coupon_is_valid_for_product', static function ( bool $valid, $product, \WC_Coupon $coupon ): bool {
	if ( TYPE !== $coupon->get_discount_type() ) {
		return $valid;
	}
	return $valid && null !== target_for( $product );
}, 10, 3 );

add_filter( 'woocommerce_coupon_get_discount_amount', static function ( $discount, $unit_price, $cart_item, $single, \WC_Coupon $coupon ) {
	if ( TYPE !== $coupon->get_discount_type() ) {
		return $discount;
	}

	// WC_Discounts::apply_coupon_custom supplies the pre-discount UNIT price and
	// later multiplies this discount by the eligible quantity. Woo also invokes
	// it on WC_Order_Item_Product when recalculating stored orders/cart drafts.
	if ( ! $single || ! valid_configuration( $coupon ) ) {
		return 0;
	}

	$product = is_array( $cart_item ) ? ( $cart_item['data'] ?? null ) : null;
	if ( $cart_item instanceof \WC_Order_Item_Product ) {
		$product = $cart_item->get_product();
	}

	$target = target_for( $product );
	if ( null === $target || ! is_numeric( $unit_price ) ) {
		return 0;
	}

	return max( 0, (float) $unit_price - $target );
}, 10, 5 );

// Woo's deleted-coupon fallback can convert a zero-amount custom coupon
// into a fixed cart discount during order recalculation. Reconstruct this
// campaign's scoped rule only from Woo's verified stored coupon snapshot.
add_filter( 'woocommerce_order_recalculate_coupons_coupon_object', static function ( $coupon, $code, $coupon_item, $order ) {
	if ( CODE !== $code ) {
		return $coupon;
	}

	$raw = $coupon_item->get_meta( 'coupon_info', true );
	$info = is_string( $raw ) ? json_decode( $raw, true ) : null;
	if ( ! is_array( $info ) || ( $info[1] ?? null ) !== CODE || ( $info[2] ?? null ) !== TYPE || ! in_array( $info[3] ?? null, [ 0, 0.0 ], true ) ) {
		return $coupon;
	}

	if ( 'UAH' !== $order->get_currency() || ! $order->get_prices_include_tax() ) {
		return null;
	}

	$original = clone $coupon;
	$original->set_discount_type( TYPE );
	$original->set_product_ids( array_keys( TARGETS ) );
	$original->set_individual_use( true );
	$original->set_amount( 0 );
	$original->set_limit_usage_to_x_items( null );
	return $original;
}, 10, 4 );
