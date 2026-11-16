<?php
/** Optional wholesale price storage; retail pricing remains independent. */

if (! defined('ABSPATH')) {
    exit;
}

final class Maruderm_Wholesale_Price_Editor
{
    public const META_KEY = 'wholesale_price';

    private Maruderm_Product_Pricing_Policy $policy;

    public function __construct(Maruderm_Product_Pricing_Policy $policy)
    {
        $this->policy = $policy;
    }

    public function register(): void
    {
        add_action('woocommerce_product_options_general_product_data', [$this, 'render_product_field']);
        add_action('woocommerce_variation_options_pricing', [$this, 'render_variation_field'], 10, 3);
        add_action('woocommerce_admin_process_product_object', [$this, 'save_product']);
        add_action('woocommerce_admin_process_variation_object', [$this, 'save_variation'], 10, 2);
    }

    public function render_product_field(): void
    {
        global $product_object;

        if ($product_object instanceof WC_Product) {
            $this->render_field($product_object, self::META_KEY, self::META_KEY);
        }
    }

    public function render_variation_field(int $loop, array $variation_data, WP_Post $variation): void
    {
        $product = wc_get_product($variation->ID);
        if ($product instanceof WC_Product_Variation) {
            $this->render_field(
                $product,
                'variable_wholesale_price_' . $loop,
                'variable_wholesale_price[' . $loop . ']',
                'form-row form-row-full'
            );
        }
    }

    private function render_field(WC_Product $product, string $id, string $name, string $wrapper = ''): void
    {
        woocommerce_wp_text_input([
            'id' => $id,
            'name' => $name,
            'value' => $product->get_meta(self::META_KEY, true, 'edit'),
            'label' => 'Оптова ціна (' . get_woocommerce_currency_symbol() . ')',
            'data_type' => 'price',
            'desc_tip' => true,
            'description' => 'Необов’язкова оптова ціна за одиницю. Залиште порожнім, якщо не встановлена. Роздрібна ціна не змінюється.',
            'wrapper_class' => $wrapper,
            'custom_attributes' => [
                'min' => '0',
                'step' => 'any',
                'autocomplete' => 'off',
            ],
        ]);
    }

    public function save_product(WC_Product $product): void
    {
        if (array_key_exists(self::META_KEY, $_POST)) {
            $this->set_price($product, $_POST[self::META_KEY]);
        }
    }

    public function save_variation(WC_Product_Variation $variation, int $index): void
    {
        if (isset($_POST['variable_wholesale_price'])
            && is_array($_POST['variable_wholesale_price'])
            && array_key_exists($index, $_POST['variable_wholesale_price'])) {
            $this->set_price($variation, $_POST['variable_wholesale_price'][$index]);
        }
    }

    private function set_price(WC_Product $product, $raw_value): void
    {
        // WooCommerce's editor handlers verify capability and nonce before these hooks.
        if (! current_user_can('edit_post', $product->get_id())) {
            return;
        }

        if (! is_string($raw_value) || (trim($raw_value) !== '' && ! preg_match('/^[0-9.,\s]+$/u', $raw_value))) {
            WC_Admin_Meta_Boxes::add_error('Оптову ціну не збережено: введіть коректну невід’ємну суму.');
            return;
        }

        $price = $this->policy->parse_money($raw_value, 'Wholesale price');
        if (is_wp_error($price) || ($price !== null && ! is_finite($price))) {
            WC_Admin_Meta_Boxes::add_error('Оптову ціну не збережено: введіть коректну невід’ємну суму.');
            return;
        }

        if ($price === null) {
            $product->delete_meta_data(self::META_KEY);
            return;
        }

        $product->update_meta_data(self::META_KEY, wc_format_decimal($price, wc_get_price_decimals()));
    }
}
