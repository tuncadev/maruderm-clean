<?php
/** Run only against the synthetic localhost QA database with fake catalog entries. */
use Maruderm\Retail\AzelaicDuo as Duo;
use Maruderm\Retail\HolidaySets as Holiday;

if ( ! defined( 'MARUDERM_DUO_SYNTHETIC_QA' ) || ! MARUDERM_DUO_SYNTHETIC_QA || 'local' !== wp_get_environment_type() || ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL
    || get_option('home') !== 'http://127.0.0.1:18755' || get_current_user_id() || ! WC()->cart->is_empty() ) {
    throw new RuntimeException( 'An empty isolated local guest cart is required.' );
}
$cart=WC()->cart;
$checks=0;
$check=static function($condition,$msg)use(&$checks){if(!$condition)throw new RuntimeException($msg);++$checks;};
$minor=static fn($value)=>(int)round((float)$value*100);
$assert=static function($total,$discount,$label)use($cart,$check,$minor){
 $cart->calculate_totals();
 $check($minor($cart->get_cart_contents_total()+$cart->get_cart_contents_tax())===$total,$label.' total');
 $check($minor($cart->get_coupon_discount_amount(Duo\CODE,false))===$discount,$label.' promotion');
 $check(in_array(Duo\CODE,$cart->get_applied_coupons(),true)===($discount>0),$label.' coupon lifecycle');
};
$serum=$cart->add_to_cart(5814);
$assert(63000,0,'serum only');
$cream=$cart->add_to_cart(5815);
$assert(109900,16100,'pair');
$other=$cart->add_to_cart(5901);
$assert(159900,16100,'pair plus unrelated');
$check($minor($cart->get_cart_contents()[$other]['line_total'])===50000,'unrelated line unchanged');
$cart->set_quantity($serum,2);
$assert(222900,16100,'unequal quantity + unrelated');
$cart->set_quantity($cream,2);
$assert(269800,32200,'two pairs + unrelated');
$assert(269800,32200,'recalculate twice');
$cart->remove_cart_item($other);
$assert(219800,32200,'remove unrelated');
$cart->remove_cart_item($serum);
$assert(126000,0,'remove serum');
$cart->empty_cart(false);
$cart->add_to_cart(5815);
$assert(63000,0,'cream only');
$cart->add_to_cart(5814,2);
$assert(172900,16100,'reverse order/asymmetry');
$cart->empty_cart(false);
$cart->add_to_cart(5814);
$cart->add_to_cart(5815);
$other=$cart->add_to_cart(5901);
$virtual=static fn($data,$code)=>'duo-qa-unrelated'===$code?['discount_type'=>'percent','amount'=>10]:$data;
add_filter('woocommerce_get_shop_coupon_data',$virtual,10,2);
try {
 $check($cart->apply_coupon('duo-qa-unrelated'),'normal coupon');
 $cart->calculate_totals();
 $check($minor($cart->get_coupon_discount_amount('duo-qa-unrelated',false))===5000,'normal coupon affects only unrelated line, no stacking');
 $check($minor($cart->get_coupon_discount_amount(Duo\CODE,false))===16100,'matched duo discount preserved');
 $check($minor($cart->get_cart_contents_total())===154900,'combined payable correct');
}finally { $cart->remove_coupon('duo-qa-unrelated');remove_filter('woocommerce_get_shop_coupon_data',$virtual,10); }
$cart->empty_cart(false);
$cart->add_to_cart(5814);
$cart->add_to_cart(5815);
$cart->add_to_cart(5901);
$order=new WC_Order();
$order->set_currency('UAH');$order->set_prices_include_tax(true);
WC()->checkout()->create_order_line_items($order,$cart);
WC()->checkout()->create_order_coupon_lines($order,$cart);
$order->calculate_totals(false);
$check(get_option('home')==='http://127.0.0.1:18755','synthetic order isolated');
$check($minor($order->get_total())===159900,'unsaved order totals');
$check(count($order->get_items())===3,'three real inventory lines');
foreach($order->get_items() as $item){
 $expected=in_array($item->get_product_id(),[5814,5815],true)?8050:0;
 $check($minor($item->get_subtotal()-$item->get_total())===$expected,'line-specific discount');
 $check((int)$item->get_meta(Duo\MATCHED)===( $expected?1:0 ),'persisted award amount');
}
$coupon_lines=$order->get_items('coupon');
$coupon_line=reset($coupon_lines);
$check($minor($coupon_line->get_discount())===16100,'native coupon discount');
$order->recalculate_coupons();
$check($minor($order->get_total())===159900,'order recalculation preserves promotion');
$check(get_option('home')==='http://127.0.0.1:18755','synthetic order recalc isolated');
$cart->empty_cart(false);
$cart->add_to_cart(5814);
$cart->add_to_cart(5815);
[$price,$members]=Holiday\OFFERS['radiance'];
Holiday\update(['slug'=>'radiance','expectedPrice'=>$price,'productIds'=>array_keys($members)]);
$cart->calculate_totals();
$check($minor($cart->get_cart_contents_total())===299800,'legacy holiday set and duo independent');
$check($minor($cart->get_coupon_discount_amount(Duo\CODE,false))===16100,'duo discount does not affect existing sets');
$cart->empty_cart(false);

// Exercise the exact public KeyCRM line builder without bootstrapping it.
$connector = WP_PLUGIN_DIR . '/woo-keycrm/include/';
require_once $connector . 'class-wc-keycrm-plugin.php';
require_once $connector . 'abstracts/class-wc-keycrm-abstracts-data.php';
require_once $connector . 'order/class-wc-keycrm-order-item.php';
foreach ( [ [1,1], [3,1], [3,2], [2,2] ] as [$serum_qty,$cream_qty] ) {
    $cart->add_to_cart(5814,$serum_qty);
    $cart->add_to_cart(5815,$cream_qty);
    $cart->add_to_cart(5901);
    $cart->calculate_totals();
    $order=new WC_Order();
    $order->set_currency('UAH');
    $order->set_prices_include_tax(false);
    WC()->checkout()->create_order_line_items($order,$cart);
    WC()->checkout()->create_order_coupon_lines($order,$cart);
    $order->calculate_totals(false);
    $expected=($serum_qty+$cream_qty)*63000+50000-min($serum_qty,$cream_qty)*16100;
    $check($minor($order->get_total())===$expected,'exact order total');
    $order->recalculate_coupons();
    $check($minor($order->get_total())===$expected,'tax-free recalc retains exact pair');
    $builder=new WC_Keycrm_Order_Item([]);
    $payload=['items'=>[],'discountManualAmount'=>0];
    foreach($order->get_items() as $line) {
        $payload['items'][]=$builder->build($line)->get_data();
        $builder->reset_data();
    }
    $mapped=apply_filters('keycrm_process_order',$payload,$order);
    $sum=0;
    foreach($mapped['items'] as $row) {
        $sum+=$minor($row['initialPrice']*$row['quantity'])-$minor($row['discountManualAmount']*$row['quantity']);
    }
    $sum-=$minor($mapped['discountManualAmount']);
    $check($sum===$expected,'KeyCRM exact payable, without provider contact');
    $check($mapped['items'][2]===$payload['items'][2],'Unrelated KeyCRM row unchanged');
    $cart->empty_cart(false);
}
echo "PASS: {$checks} native Woo cart/order promotion assertions.".PHP_EOL;
