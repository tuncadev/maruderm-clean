<?php
/**
 * Plugin Name: Maruderm automatic azelaic duo promotion
 * Description: Automatically reduces each matched azelaic serum/cream pair to 1099 UAH.
 */
namespace Maruderm\Retail\AzelaicDuo;

defined( 'ABSPATH' ) || exit;

const CODE = 'maruderm-azelaic-duo-auto';
const TYPE = 'maruderm_azelaic_pair';
const MATCHED = '_maruderm_azelaic_matched_quantity';
const PRODUCTS = [ 5814 => '8682397030864', 5815 => '8682397030802' ];
const TARGET = 549.50;

function configured( $coupon ): bool {
    if ( ! $coupon instanceof \WC_Coupon || CODE !== $coupon->get_code() || TYPE !== $coupon->get_discount_type() ) {
        return false;
    }
    $ids = array_map( 'intval', $coupon->get_product_ids() );
    sort( $ids, SORT_NUMERIC );
    return $ids === array_keys( PRODUCTS ) && 0.0 === (float) $coupon->get_amount()
        && ! $coupon->get_individual_use() && null === $coupon->get_limit_usage_to_x_items();
}

function cart_supported(): bool {
    return 'UAH' === get_woocommerce_currency() && 2 === wc_get_price_decimals()
        && ( ! wc_tax_enabled() || wc_prices_include_tax() );
}

function target_product( $product ): bool {
    return $product instanceof \WC_Product && $product->is_type( 'simple' )
        && isset( PRODUCTS[ $product->get_id() ] ) && PRODUCTS[ $product->get_id() ] === $product->get_sku();
}

/** Match exactly one unit of each product; return awarded quantities keyed by line. */
function pair_quantities( array $items ): array {
    $members = array_fill_keys( array_keys( PRODUCTS ), [] );
    foreach ( $items as $key => $line ) {
        $id = $line['id'];
        if ( ! isset( PRODUCTS[ $id ] ) || ! is_int( $line['quantity'] ) || $line['quantity'] <= 0 ) {
            continue;
        }
        $members[ $id ][ $key ] = $line['quantity'];
    }
    $pairs = min( array_map( 'array_sum', $members ) );
    $matched = [];
    foreach ( $members as $group ) {
        ksort( $group, SORT_STRING );
        $remaining = $pairs;
        foreach ( $group as $key => $qty ) {
            $award = min( $remaining, $qty );
            if ( $award > 0 ) {
                $matched[ $key ] = $award;
            }
            $remaining -= $award;
        }
    }
    return $matched;
}

function cart_matches( \WC_Cart $cart ): array {
    if ( ! cart_supported() ) {
        return [];
    }
    $eligible = [];
    foreach ( $cart->get_cart() as $key => $line ) {
        $product = $line['data'] ?? null;
        if ( isset( $line['_maruderm_holiday_set'] ) || ! target_product( $product )
            || ( $line['product_id'] ?? 0 ) !== $product->get_id() || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
            continue;
        }
        if ( (float) $product->get_price() < TARGET ) {
            // Never raise an independently cheaper product, or misrepresent the pair.
            return [];
        }
        $eligible[ $key ] = [ 'id' => $product->get_id(), 'quantity' => $line['quantity'] ];
    }
    return pair_quantities( $eligible );
}

function order_supported( \WC_Order $order ): bool {
    if ( 'UAH' !== $order->get_currency() ) {
        return false;
    }
    if ( $order->get_prices_include_tax() ) {
        return true;
    }
    // A tax-free store may store prices_include_tax=false. Only accept that
    // historic order representation if all stored tax amounts are zero.
    if ( (float) $order->get_total_tax() !== 0.0 ) {
        return false;
    }
    foreach ( $order->get_items() as $line ) {
        if ( (float) $line->get_subtotal_tax() !== 0.0 || (float) $line->get_total_tax() !== 0.0 ) {
            return false;
        }
    }
    return true;
}

function engine_matches( \WC_Discounts $discounts ): array {
    $object = $discounts->get_object();
    if ( $object instanceof \WC_Cart ) {
        return cart_matches( $object );
    }
    if ( ! $object instanceof \WC_Order || ! order_supported( $object ) ) {
        return [];
    }
    // For a stored order, only quantities awarded when it was created qualify.
    // Do not infer a historical promotion from today's cart or catalog prices.
    $eligible = [];
    foreach ( $discounts->get_items() as $key => $item ) {
        $line = $item->object;
        if ( ! $line instanceof \WC_Order_Item_Product || ! target_product( $item->product )
            || (int) $line->get_product_id() !== $item->product->get_id() || $line->get_meta( '_maruderm_holiday_set' ) ) {
            continue;
        }
        $awarded = min( (int) $line->get_meta( MATCHED ), (int) $line->get_quantity() );
        if ( $awarded > 0 ) {
            $eligible[ $key ] = [ 'id' => $item->product->get_id(), 'quantity' => $awarded ];
        }
    }
    return pair_quantities( $eligible );
}

add_filter( 'woocommerce_coupon_discount_types', static function ( array $types ): array {
    $types[ TYPE ] = __( 'Maruderm matched azelaic pair', 'maruderm' );
    return $types;
} );
add_filter( 'woocommerce_product_coupon_types', static function ( array $types ): array {
    $types[] = TYPE;
    return $types;
} );

// A real coupon of the same code, if ever added by an administrator, takes precedence.
function reserved_code_available(): bool {
    return ! wc_get_coupon_id_by_code( CODE );
}

add_filter( 'woocommerce_get_shop_coupon_data', static function ( $data, $code ) {
    if ( CODE !== $code || $data || ! reserved_code_available() ) {
        return $data;
    }
    return [
        'discount_type' => TYPE,
        'amount' => 0,
        'product_ids' => array_keys( PRODUCTS ),
        'individual_use' => false,
        'exclude_sale_items' => false,
    ];
}, 20, 2 );

add_action( 'woocommerce_before_calculate_totals', static function ( \WC_Cart $cart ): void {
    if ( ! reserved_code_available() ) {
        return;
    }
    $codes = array_values( array_filter( $cart->get_applied_coupons(), static fn( $code ) => CODE !== $code ) );
    if ( wc_coupons_enabled() && cart_matches( $cart ) ) {
        $codes[] = CODE;
    }
    // No recursive apply_coupon call, no notice spam and no coupon database record.
    $cart->set_applied_coupons( $codes );
}, 120 );

add_filter( 'woocommerce_coupon_is_valid', static function ( $valid, $coupon, $discounts ) {
    if ( TYPE !== $coupon->get_discount_type() ) {
        return $valid;
    }
    return $valid && configured( $coupon ) && $discounts instanceof \WC_Discounts && (bool) engine_matches( $discounts );
}, 20, 3 );

add_filter( 'woocommerce_coupon_is_valid_for_product', static function ( $valid, $product, $coupon ) {
    return TYPE === $coupon->get_discount_type() ? $valid && configured( $coupon ) && target_product( $product ) : $valid;
}, 20, 3 );

add_filter( 'woocommerce_coupon_get_items_to_apply', static function ( $items, $coupon, $discounts ) {
    if ( ! $discounts instanceof \WC_Discounts ) {
        return $items;
    }
    $matched = engine_matches( $discounts );
    if ( TYPE === $coupon->get_discount_type() ) {
        return configured( $coupon ) ? array_filter( $items, static fn( $item ) => isset( $matched[ $item->key ] ) ) : [];
    }
    // As with existing holiday pricing, do not stack other coupons on the lines
    // participating in the automatic promotion. Unrelated lines are untouched.
    $object = $discounts->get_object();
    $codes = $object instanceof \WC_Cart ? $object->get_applied_coupons() : ( $object instanceof \WC_Order ? $object->get_coupon_codes() : [] );
    if ( in_array( CODE, $codes, true ) && ( $object instanceof \WC_Order || reserved_code_available() ) ) {
        return array_filter( $items, static fn( $item ) => ! isset( $matched[ $item->key ] ) );
    }
    return $items;
}, 30, 3 );

add_filter( 'woocommerce_coupon_get_apply_quantity', static function ( $qty, $item, $coupon, $discounts ) {
    if ( TYPE !== $coupon->get_discount_type() ) {
        return $qty;
    }
    return configured( $coupon ) && $discounts instanceof \WC_Discounts
        ? min( $qty, engine_matches( $discounts )[ $item->key ] ?? 0 ) : 0;
}, 30, 4 );

add_filter( 'woocommerce_coupon_get_discount_amount', static function ( $discount, $unit_price, $line, $single, $coupon ) {
    if ( TYPE !== $coupon->get_discount_type() ) {
        return $discount;
    }
    $product = is_array( $line ) ? ( $line['data'] ?? null ) : ( $line instanceof \WC_Order_Item_Product ? $line->get_product() : null );
    return configured( $coupon ) && $single && target_product( $product ) && is_numeric( $unit_price )
        ? max( 0, (float) $unit_price - TARGET ) : 0;
}, 20, 5 );

add_action( 'woocommerce_checkout_create_order_line_item', static function ( $item, $key, $line, $order ): void {
    if ( ! WC()->cart instanceof \WC_Cart || ! in_array( CODE, WC()->cart->get_applied_coupons(), true ) || ! reserved_code_available() ) {
        return;
    }
    $quantity = cart_matches( WC()->cart )[ $key ] ?? 0;
    if ( $quantity > 0 ) {
        $item->add_meta_data( MATCHED, $quantity, true );
    }
}, 20, 4 );

// WooCommerce reconstructs virtual coupons for order recalculation. Restore only
// the known, zero-amount custom coupon from its persisted coupon_info snapshot.
add_filter( 'woocommerce_order_recalculate_coupons_coupon_object', static function ( $coupon, $code, $coupon_item, $order ) {
    if ( CODE !== $code ) {
        return $coupon;
    }
    $raw = $coupon_item->get_meta( 'coupon_info', true );
    $info = is_string( $raw ) ? json_decode( $raw, true ) : null;
    if ( ! is_array( $info ) || ( $info[1] ?? null ) !== CODE || ( $info[2] ?? null ) !== TYPE
        || ! in_array( $info[3] ?? null, [ 0, 0.0 ], true ) ) {
        return $coupon;
    }
    if ( ! order_supported( $order ) ) {
        return null;
    }
    $original = clone $coupon;
    $original->set_code( CODE );
    $original->set_discount_type( TYPE );
    $original->set_product_ids( array_keys( PRODUCTS ) );
    $original->set_individual_use( false );
    $original->set_amount( 0 );
    $original->set_limit_usage_to_x_items( null );
    return $original;
}, 20, 4 );

// KeyCRM's connector rounds unit discounts to kopecks before multiplying.
// An unmatched extra unit can make a partial-line discount indivisible by
// quantity (e.g. 80.50 / 3). Preserve the exact line saving by transferring
// only that line's discount to the order-level accounting discount, following
// the established holiday integration. All other lines remain untouched.
add_filter( 'keycrm_process_order', static function ( array $payload, \WC_Order $order ): array {
    if ( ! in_array( CODE, $order->get_coupon_codes(), true ) ) {
        return $payload;
    }
    $saving = 0;
    foreach ( array_values( $order->get_items() ) as $index => $line ) {
        if ( ! $line->get_meta( MATCHED ) || $line->get_meta( '_maruderm_holiday_set' ) || $line->get_quantity() < 1 ) {
            continue;
        }
        $row = $payload['items'][ $index ] ?? [];
        $identity = $line->get_product_id() . '_' . $line->get_id();
        if ( ( $row['externalIds'][0]['value'] ?? '' ) !== $identity
            || (float) ( $row['quantity'] ?? 0 ) !== (float) $line->get_quantity()
            || ! isset( $row['discountManualAmount'] ) ) {
            continue;
        }
        $before = (int) round( 100 * ( $line->get_subtotal() + $line->get_subtotal_tax() ) );
        $after = (int) round( 100 * ( $line->get_total() + $line->get_total_tax() ) );
        $actual = $before - $after;
        $rounded = (int) round( 100 * (float) $row['discountManualAmount'] * $line->get_quantity() );
        if ( $actual > 0 && $rounded !== $actual ) {
            $saving += $actual;
            $payload['items'][ $index ]['discountManualAmount'] = 0;
        }
    }
    if ( $saving ) {
        $payload['discountManualAmount'] = round( ( $payload['discountManualAmount'] ?? 0 ) + $saving / 100, 2 );
    }
    return $payload;
}, 21, 2 );
