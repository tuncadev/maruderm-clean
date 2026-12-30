<?php
/**
 * Plugin Name: Maruderm holiday sets
 * Description: Fixed-price retail sets made of real WooCommerce inventory lines.
 */

namespace Maruderm\Retail\HolidaySets;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema;
use Automattic\WooCommerce\StoreApi\Utilities\CartController;

defined( 'ABSPATH' ) || exit;

const EXTENSION = 'maruderm-holiday';
const TAG       = '_maruderm_holiday_set';
const NET_UNIT  = '_maruderm_holiday_net_minor';

// Gross UAH. Both the product ID and the barcode must match the approved lineup.
const OFFERS = [
    'radiance' => [ 1899, [ 5971 => '8682397031960', 5969 => '8682397031984', 5959 => '8682397030772', 5967 => '8682397031977' ] ],
    'winter-hydration' => [ 1799, [ 5890 => '8682397030956', 5844 => '8682397030895', 5846 => '8682397030871', 5901 => '8682397030697' ] ],
    'wide-eyes' => [ 1399, [ 5908 => '8682397032585', 5842 => '8682397030758', 5810 => '8682397031632' ] ],
    'deep-clean' => [ 1799, [ 5904 => '8682397030932', 5880 => '8682397030734', 5878 => '8682397030659', 5993 => '8682397031120' ] ],
    'silky-body' => [ 1899, [ 5834 => '8682397031168', 5979 => '8682397032066', 6015 => '8682397030857', 6032 => '8682397031359' ] ],
    'shine-repair' => [ 1599, [ 5825 => '8682397033414', 5823 => '8682397033421', 6034 => '8682397033551' ] ],
    'azelaic-duo' => [ 1099, [ 5814 => '8682397030864', 5815 => '8682397030802' ] ],
    'premium-snail' => [ 1899, [ 5890 => '8682397030956', 5995 => '8682397031458', 5803 => '8682397031465' ] ],
];

function reject(): void {
    throw new RouteException( 'maruderm_set_unavailable', 'Набір зараз недоступний.', 400 );
}

function groups( \WC_Cart $cart ): array {
    $groups = [];
    foreach ( $cart->get_cart_contents() as $key => $line ) {
        if ( isset( $line[ TAG ] ) ) {
            $groups[ $line[ TAG ] ][ $key ] = $line;
        }
    }
    return $groups;
}

// Allocate the exact set price in minor units in proportion to regular prices.
// Cumulative rounding makes the last component absorb any fractional kopecks.
function allocation( string $slug, array $lines ): array {
    if ( ! isset( OFFERS[ $slug ] ) || 'UAH' !== get_woocommerce_currency()
        || 2 !== wc_get_price_decimals() || ( wc_tax_enabled() && ! wc_prices_include_tax() ) ) {
        return [];
    }
    [ $price, $members ] = OFFERS[ $slug ];
    if ( count( $lines ) !== count( $members ) || count( array_unique( array_column( $lines, 'quantity' ) ) ) !== 1 ) {
        return [];
    }

    $weights = [];
    foreach ( $lines as $line ) {
        $id = $line['product_id'];
        $product = $line['data'];
        if ( ! isset( $members[ $id ] ) || isset( $weights[ $id ] ) || ! $product->is_type( 'simple' )
            || $product->get_id() !== $id || $product->get_sku() !== $members[ $id ]
            || $line['quantity'] <= 0 || (float) $product->get_regular_price() <= 0 ) {
            return [];
        }
        $weights[ $id ] = (int) round( 100 * (float) $product->get_regular_price() );
    }

    $total = array_sum( $weights );
    if ( $total <= $price * 100 ) {
        return [];
    }
    $sum = $allocated = 0;
    $prices = [];
    foreach ( $members as $id => $sku ) {
        $sum += $weights[ $id ];
        $target = (int) round( $price * 100 * $sum / $total );
        $prices[ $id ] = $target - $allocated;
        $allocated = $target;
    }
    return $prices;
}

function price_sets( \WC_Cart $cart ): void {
    foreach ( groups( $cart ) as $slug => $lines ) {
        $prices = allocation( $slug, $lines );
        foreach ( $lines as $key => $line ) {
            $id = $line['product_id'];
            // Never change the product object used by a standalone or overlapping line.
            if ( $prices ) {
                $product = clone $line['data'];
                // Subtotals must retain the regular price, even during a sitewide sale.
                $product->set_price( $product->get_regular_price() );
                $cart->cart_contents[ $key ]['data'] = $product;
                $cart->cart_contents[ $key ][ NET_UNIT ] = $prices[ $id ];
            } else {
                // An external cart edit must not leave individual discounted products.
                unset( $cart->cart_contents[ $key ][ NET_UNIT ] );
                $cart->cart_contents[ $key ]['data'] = wc_get_product( $id ) ?: $line['data'];
            }
        }
    }
}

add_action( 'woocommerce_cart_loaded_from_session', static function ( \WC_Cart $cart ): void {
    // Old carts can still have the net price cached as their subtotal.
    if ( groups( $cart ) ) {
        $cart->calculate_totals();
    }
} );
add_action( 'woocommerce_before_calculate_totals', __NAMESPACE__ . '\\price_sets', 100 );

// WooCommerce has already calculated the regular subtotal. Apply the negotiated
// line total here so WooCommerce calculates its taxes and the payable amount once.
add_filter( 'woocommerce_get_discounted_price', static function ( $amount, $line ) {
    return isset( $line[ TAG ], $line[ NET_UNIT ] )
        ? $line[ NET_UNIT ] * $line['quantity'] / 100
        : $amount;
}, 100, 2 );

// The cart's discount counters otherwise include only coupons. The order itself
// derives these fields from the same subtotal/total differences at checkout.
add_action( 'woocommerce_after_calculate_totals', static function ( \WC_Cart $cart ): void {
    if ( ! groups( $cart ) ) {
        return;
    }
    $cart->set_discount_total( round( $cart->get_subtotal() - $cart->get_cart_contents_total(), 2 ) );
    $cart->set_discount_tax( round( $cart->get_subtotal_tax() - $cart->get_cart_contents_tax(), 2 ) );
}, 20 );

// Check the actual tax-inclusive amounts WooCommerce will carry into the order.
function valid_totals( string $slug, array $lines ): bool {
    $prices = allocation( $slug, $lines );
    if ( ! $prices ) {
        return false;
    }
    foreach ( $lines as $line ) {
        $gross = (int) round( 100 * ( $line['line_total'] + $line['line_tax'] ) );
        $subtotal = (int) round( 100 * ( $line['line_subtotal'] + $line['line_subtotal_tax'] ) );
        $regular = (int) round( 100 * (float) $line['data']->get_regular_price() );
        if ( $gross !== $prices[ $line['product_id'] ] * $line['quantity']
            || $subtotal !== $regular * $line['quantity'] ) {
            return false;
        }
    }
    return true;
}

function update( $data ): void {
    $slug = $data['slug'] ?? null;
    $quantity = $data['quantity'] ?? null;
    if ( ! is_string( $slug ) || ! isset( OFFERS[ $slug ] ) || ( null !== $quantity && ( ! is_int( $quantity ) || $quantity < 0 ) ) ) {
        reject();
    }

    $cart = WC()->cart;
    $lines = groups( $cart )[ $slug ] ?? [];
    $current = $lines ? (int) reset( $lines )['quantity'] : 0;
    $target = $quantity ?? ( $current + 1 );
    [ $price, $members ] = OFFERS[ $slug ];

    // The client can signal a stale offer but can never supply a selling price.
    if ( $target > 0 && ( ( $data['expectedPrice'] ?? null ) !== $price
        || ( $data['productIds'] ?? null ) !== array_keys( $members )
        || ( $lines && ! allocation( $slug, $lines ) ) ) ) {
        reject();
    }

    $controller = new CartController();
    $requests = [];
    if ( $target > $current ) {
        foreach ( $members as $id => $sku ) {
            $product = wc_get_product( $id );
            if ( ! $product || 'publish' !== $product->get_status() || ! $product->is_type( 'simple' )
                || $sku !== $product->get_sku() || 'instock' !== $product->get_stock_status()
                || $target > $current + 1 ) {
                reject();
            }
            $request = [
                'id' => $id, 'quantity' => 1, 'variation' => [],
                'cart_item_data' => [ TAG => $slug ],
            ];
            // Includes existing loose items, other sets, reserved stock and validation hooks.
            $controller->validate_add_to_cart( $product, $request );
            $requests[] = $request;
        }
    }

    $before = $cart->get_cart_contents();
    $removed = $cart->get_removed_cart_contents();
    $coupons = $cart->get_applied_coupons();
    try {
        if ( $requests ) {
            foreach ( $requests as $request ) {
                $controller->add_to_cart( $request );
            }
        } else {
            foreach ( $lines as $key => $line ) {
                $cart->set_quantity( $key, $target, false );
            }
        }
        $cart->calculate_totals();
        $after = groups( $cart )[ $slug ] ?? [];
        if ( $target ? ( ! valid_totals( $slug, $after ) || (int) reset( $after )['quantity'] !== $target ) : $after ) {
            reject();
        }
    } catch ( \Throwable $error ) {
        $cart->set_cart_contents( $before );
        $cart->set_removed_cart_contents( $removed );
        $cart->set_applied_coupons( $coupons );
        $cart->calculate_totals();
        ( new \WC_Cart_Session( $cart ) )->persistent_cart_update();
        throw $error;
    }
}

add_action( 'woocommerce_blocks_loaded', static function (): void {
    woocommerce_store_api_register_update_callback( [
        'namespace' => EXTENSION,
        'callback'  => __NAMESPACE__ . '\\update',
    ] );
    woocommerce_store_api_register_endpoint_data( [
        'endpoint' => CartItemSchema::IDENTIFIER,
        'namespace' => EXTENSION,
        'data_callback' => static fn( $item ) => [ 'slug' => $item[ TAG ] ?? '' ],
        'schema_callback' => static fn() => [ 'slug' => [ 'type' => 'string', 'readonly' => true ] ],
        'schema_type' => ARRAY_A,
    ] );
} );

add_action( 'woocommerce_checkout_create_order_line_item', static function ( $item, $key, $line ): void {
    if ( isset( $line[ TAG ] ) ) {
        $item->add_meta_data( TAG, $line[ TAG ], true );
    }
}, 10, 3 );

// Both KeyCRM create and update use this filter. Move only the set savings
// from the item discounts to one order discount. Never reprice past orders
// from the live catalog or conflate duplicate SKUs in different sets.
function keycrm_discount( array $payload, \WC_Order $order ): array {
    $savings = 0;
    foreach ( array_values( $order->get_items() ) as $index => $item ) {
        if ( ! $item->get_meta( TAG ) ) {
            continue;
        }
        $row = $payload['items'][ $index ] ?? [];
        $identity = $item->get_product_id() . '_' . $item->get_id();
        if ( ( $row['externalIds'][0]['value'] ?? '' ) !== $identity ) {
            // Leave the connector's item discounts intact if its mapping changes.
            continue;
        }
        $before = (int) round( 100 * ( $item->get_subtotal() + $item->get_subtotal_tax() ) );
        $after = (int) round( 100 * ( $item->get_total() + $item->get_total_tax() ) );
        if ( $before <= $after ) {
            continue;
        }
        $savings += $before - $after;
        $payload['items'][ $index ]['discountManualAmount'] = 0;
    }
    if ( $savings ) {
        $payload['discountManualAmount'] = round( ( $payload['discountManualAmount'] ?? 0 ) + $savings / 100, 2 );
    }
    return $payload;
}

add_filter( 'keycrm_process_order', __NAMESPACE__ . '\\keycrm_discount', 20, 2 );

// Keep coupons available for loose products without stacking discounts on a set.
add_filter( 'woocommerce_coupon_get_items_to_apply', static function ( $items ) {
    return array_filter( $items, static function ( $item ) {
        $line = $item->object;
        return $line instanceof \WC_Order_Item_Product ? ! $line->get_meta( TAG ) : ! isset( $line[ TAG ] );
    } );
} );

add_action( 'woocommerce_store_api_cart_errors', static function ( $errors, $cart ): void {
    foreach ( groups( $cart ) as $slug => $lines ) {
        if ( ! valid_totals( $slug, $lines ) ) {
            $errors->add( 'maruderm_set_incomplete', 'Видаліть неповний набір і додайте його знову.' );
        }
    }
}, 10, 2 );
