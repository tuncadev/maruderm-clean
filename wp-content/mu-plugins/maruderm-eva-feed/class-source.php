<?php
namespace Maruderm\Eva;
if (! defined('ABSPATH')) { exit; }

final class Source
{
    public function collect(): array
    {
        if (! function_exists('pll_get_post_language') || ! class_exists('KeyCRM_Sync_Config') || ! function_exists('wc_get_product')) {
            throw new \RuntimeException('WooCommerce, Polylang and KeyCRM configuration are required.');
        }
        if (get_woocommerce_currency() !== 'UAH') { throw new \RuntimeException('EVA feed requires UAH prices.'); }
        $started = time();
        $products = [];
        $ids = get_posts(['post_type' => 'product', 'post_status' => 'publish', 'fields' => 'ids',
            'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'suppress_filters' => true]);
        foreach ($ids as $id) {
            if (pll_get_post_language($id, 'slug') !== 'uk') { continue; }
            $parent = wc_get_product($id);
            if (! $parent instanceof \WC_Product) { throw new \RuntimeException("Cannot read product {$id}."); }
            if (! $parent->is_type(['simple', 'variable'])) { throw new \RuntimeException("Unsupported product type {$id}."); }
            foreach ($parent->is_type('variable') ? $parent->get_children() : [$id] as $sellableId) {
                $sellable = wc_get_product($sellableId);
                if (! $sellable instanceof \WC_Product || $sellable->get_status() !== 'publish') { continue; }
                $products[] = $this->product($sellable, $parent);
            }
        }
        return ['started_at' => $started, 'completed_at' => time(), 'products' => $products, 'stocks' => $this->stocks()];
    }

    private function product(\WC_Product $product, \WC_Product $parent): array
    {
        $ruId = (int) pll_get_post($parent->get_id(), 'ru');
        $ru = $ruId > 0 && pll_get_post_language($ruId, 'slug') === 'ru' ? wc_get_product($ruId) : null;
        $terms = wp_get_post_terms($parent->get_id(), 'product_cat');
        if (is_wp_error($terms)) { throw new \RuntimeException('Cannot read product categories.'); }
        $categories = [];
        foreach ($terms as $term) {
            $categories[] = ['id' => $term->term_id, 'name' => $term->name,
                'depth' => count(get_ancestors($term->term_id, 'product_cat'))];
        }
        $imageIds = array_values(array_unique(array_filter(array_merge(
            [$product->get_image_id(), $parent->get_image_id()], $parent->get_gallery_image_ids()
        ))));
        $images = [];
        foreach ($imageIds as $imageId) {
            $metadata = wp_get_attachment_metadata($imageId);
            $url = wp_get_original_image_url($imageId);
            $file = get_attached_file($imageId);
            if (! $url || ! is_array($metadata) || ! is_file($file)) {
                throw new \RuntimeException("Missing image attachment {$imageId}.");
            }
            $images[] = ['url' => $this->publicImageUrl($url), 'width' => (int) ($metadata['width'] ?? 0),
                'height' => (int) ($metadata['height'] ?? 0), 'bytes' => filesize($file)];
        }
        $params = [];
        foreach ($parent->get_attributes() as $attribute) {
            $label = wc_attribute_label($attribute->get_name(), $parent);
            $value = $product->get_attribute($attribute->get_name());
            if ($value !== '') { $params[$label] = $value; }
        }
        return ['id' => $product->get_id(), 'type' => $product->get_type(),
            'sku' => trim($product->get_sku('edit')), 'price' => $product->get_regular_price('edit'),
            'name_ua' => $product->get_name('edit'), 'name_ru' => $ru instanceof \WC_Product ? $ru->get_name('edit') : '',
            'description_ua' => $product->get_description('edit') ?: $parent->get_description('edit'),
            'description_ru' => $ru instanceof \WC_Product ? $ru->get_description('edit') : '',
            'categories' => $categories, 'images' => $images, 'params' => $params];
    }

    private function publicImageUrl(string $url): string
    {
        // The local clone keeps production media paths but rewrites the site URL.
        $local = 'https://maruderm.dev/wp-content/uploads/';
        return str_starts_with($url, $local)
            ? 'https://wp.maruderm.com.ua/wp-content/uploads/' . substr($url, strlen($local)) : $url;
    }

    private function stocks(): array
    {
        $token = (new \KeyCRM_Sync_Config())->get_token();
        if ($token === '') { throw new \RuntimeException('Missing KeyCRM token.'); }
        $items = [];
        $expected = null;
        for ($page = 1; $page <= 100; $page++) {
            if ($page > 1) { usleep(1100000); }
            $response = wp_remote_get('https://openapi.keycrm.app/v1/offers/stocks?limit=50&page=' . $page,
                ['headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'],
                    'redirection' => 0, 'timeout' => 30]);
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                throw new \RuntimeException('KeyCRM stock read failed.');
            }
            $body = json_decode(wp_remote_retrieve_body($response), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($body['data'] ?? null) || (int) ($body['current_page'] ?? 0) !== $page
                || ! isset($body['total'], $body['last_page'])) { throw new \RuntimeException('Invalid KeyCRM stock pagination.'); }
            $expected ??= (int) $body['total'];
            if ($expected !== (int) $body['total']) { throw new \RuntimeException('KeyCRM stock changed during collection.'); }
            foreach ($body['data'] as $row) {
                $items[] = array_intersect_key($row, array_flip(['id', 'sku', 'quantity', 'reserve']));
            }
            if ($page >= (int) $body['last_page']) {
                if (count($items) !== $expected) { throw new \RuntimeException('Incomplete KeyCRM stock snapshot.'); }
                return $items;
            }
        }
        throw new \RuntimeException('KeyCRM stock page limit exceeded.');
    }
}
