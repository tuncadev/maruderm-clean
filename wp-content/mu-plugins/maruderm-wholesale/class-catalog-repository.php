<?php

namespace Maruderm\Wholesale;

defined('ABSPATH') || exit;

final class CatalogRepository
{
    public function __construct(private CatalogProjection $projection) {}

    public function available(): bool
    {
        return $this->projection->available() && function_exists('wc_get_product');
    }

    public function catalog(string $language): array
    {
        // Read both presentation languages, then deduplicate by commerce identity.
        // Suppression keeps request locale/third-party archive filters out of this dataset.
        $ids = get_posts([
            'post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => -1,
            'fields' => 'ids', 'orderby' => 'ID', 'order' => 'DESC', 'suppress_filters' => true,
        ]);
        $products = [];
        $seen = [];
        foreach ($ids as $id) {
            $canonical = $this->projection->canonicalId((int) $id);
            if (isset($seen[$canonical])) {
                continue;
            }
            $seen[$canonical] = true;
            $product = wc_get_product($canonical);
            if ($product instanceof \WC_Product && $this->projection->visible($product)) {
                $products[] = $this->projection->product($product, $language);
            }
        }
        $filters = [];
        foreach (CatalogProjection::TAXONOMIES as $key => $taxonomy) {
            $options = [];
            foreach ($products as $product) {
                foreach ($product[$key] as $term) {
                    $options[$term['id']] ??= $term + ['count' => 0];
                    $options[$term['id']]['count']++;
                }
            }
            $filters[$key] = array_values($options);
        }
        return ['schemaVersion' => 1, 'language' => $language, 'products' => $products, 'filters' => $filters];
    }

    public function product(int $id, string $language): ?array
    {
        $product = wc_get_product($this->projection->canonicalId($id));
        if (! $product instanceof \WC_Product || ! $this->projection->visible($product)) {
            return null;
        }
        return $this->projection->product($product, $language);
    }
}
