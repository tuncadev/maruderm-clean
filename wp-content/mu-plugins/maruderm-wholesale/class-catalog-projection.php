<?php

namespace Maruderm\Wholesale;

use Maruderm\Multilingual\ProductIdentityResolver;
use Maruderm\Multilingual\TaxonomyPresentationResolver;

defined('ABSPATH') || exit;

/** Explicit allowlist: never serialize retail DTOs, product metadata or price HTML. */
final class CatalogProjection
{
    public const TAXONOMIES = [
        'categories' => 'product_cat', 'skinTypes' => 'pa_skin_type',
        'concerns' => 'pa_skin_problem', 'hairNeeds' => 'pa_hair_need',
    ];

    public function __construct(
        private ?ProductIdentityResolver $identities,
        private ?TaxonomyPresentationResolver $taxonomy
    ) {}

    public function available(): bool
    {
        return $this->identities !== null && $this->taxonomy !== null && function_exists('wc_get_products');
    }

    public function canonicalId(int $id): int
    {
        return $this->identities->canonicalId($id);
    }

    public function visible(\WC_Product $product): bool
    {
        if ($product->get_status() !== 'publish' || $product->get_catalog_visibility() === 'hidden'
            || $this->publicPost($product->get_id()) === null
        ) {
            return false;
        }
        if ($product->is_type('variation')) {
            $parent = wc_get_product($product->get_parent_id());
            return $parent instanceof \WC_Product && $parent->get_status() === 'publish'
                && $parent->get_catalog_visibility() !== 'hidden'
                && $this->publicPost($parent->get_id()) !== null;
        }
        return true;
    }

    public function product(\WC_Product $product, string $language, bool $withVariations = true): array
    {
        if (! $this->visible($product)) {
            throw new \RuntimeException('Wholesale product unavailable');
        }
        $id = $product->get_id();
        $identity = $this->identities->resolveByProductId($id, $language);
        $post = $this->identities->presentationPost($id, $language);
        if (! is_array($identity) || ! $post instanceof \WP_Post || $post->post_status !== 'publish') {
            throw new \RuntimeException('Wholesale product presentation unavailable');
        }
        // Never unlock content according to request cookies: both customer states
        // receive only public copy. A protected translation falls back explicitly.
        $presentationParent = (int) $post->post_parent;
        $expectedParent = $product->is_type('variation') ? $product->get_parent_id() : 0;
        $resolvedParent = $presentationParent > 0 ? $this->identities->canonicalId($presentationParent) : 0;
        if ($this->publicPost($post->ID) === null || $resolvedParent !== $expectedParent) {
            $post = $this->publicPost($id);
            $canonicalIdentity = $this->identities->resolveByProductId($id, 'uk');
            if ($post === null || ! is_array($canonicalIdentity)) {
                throw new \RuntimeException('Wholesale product presentation unavailable');
            }
            $identity['presentationDatabaseId'] = $post->ID;
            $identity['resolvedLanguage'] = $canonicalIdentity['resolvedLanguage'];
            $identity['fallbackUsed'] = $identity['resolvedLanguage'] !== $language;
        }
        // The view-context variation getter inherits the parent SKU when empty.
        // Identity and exact-SKU eligibility must use the value owned by this row.
        $sku = trim((string) $product->get_sku('edit'));
        $stockStatus = (string) $product->get_stock_status();
        $supported = $product->is_type('simple') || $product->is_type('variation');
        $result = [
            'databaseId' => $id,
            'presentationDatabaseId' => $identity['presentationDatabaseId'],
            'requestedLanguage' => $language,
            'resolvedLanguage' => $identity['resolvedLanguage'],
            'fallbackUsed' => $identity['fallbackUsed'],
            'sku' => $sku,
            'slug' => $post->post_name,
            'canonicalSlug' => $product->get_slug(),
            'type' => $product->get_type(),
            'name' => $this->text($post->post_title),
            'lead' => $this->text($post->post_excerpt),
            'description' => $this->text($post->post_content),
            'images' => $this->images($product, $post->post_title),
            'availability' => [
                'stockStatus' => $stockStatus,
                'inStock' => $product->is_in_stock(),
                // Retail is_purchasable depends on a price; wholesale enquiries do not.
                'enquiryEligible' => $supported && $sku !== '' && $stockStatus === 'instock',
                'requiresVariation' => $product->is_type('variable'),
            ],
            'minimumQuantity' => 10,
        ];
        $termProduct = $product->is_type('variation') ? wc_get_product($product->get_parent_id()) : $product;
        foreach (self::TAXONOMIES as $key => $taxonomy) {
            $result[$key] = $this->terms($termProduct->get_id(), $taxonomy, $language);
        }
        if ($product->is_type('variation')) {
            $result['parentId'] = $product->get_parent_id();
            $result['variationAttributes'] = $this->variationAttributes($product, $language);
        }
        $result['variations'] = [];
        if ($withVariations && $product->is_type('variable')) {
            foreach ($product->get_children() as $childId) {
                $child = wc_get_product($childId);
                if ($child instanceof \WC_Product && $this->visible($child)) {
                    $result['variations'][] = $this->product($child, $language, false);
                }
            }
        }
        return $result;
    }

    private function publicPost(int $id): ?\WP_Post
    {
        $initial = get_post($id);
        $post = $initial;
        $seen = [];
        // Apply the same guard to canonical and selected localized ancestry.
        // A public translation child does not unlock its private/hidden parent.
        while ($post instanceof \WP_Post) {
            if (isset($seen[$post->ID]) || $post->post_status !== 'publish' || $post->post_password !== '') {
                return null;
            }
            $entity = wc_get_product((int) $post->ID);
            if (! $entity instanceof \WC_Product || $entity->get_status() !== 'publish') {
                return null;
            }
            // Imported presentation-only records are deliberately hidden from
            // retail catalog/search; that is not content password protection.
            // Commerce visibility is enforced on canonical products in visible().
            $seen[$post->ID] = true;
            $parentId = (int) $post->post_parent;
            if ($parentId === 0) {
                return $initial;
            }
            $post = get_post($parentId);
        }
        return null;
    }

    private function text(string $content): string
    {
        // No the_content, do_shortcode, rendered blocks or arbitrary HTML attributes.
        return trim(wp_strip_all_tags(strip_shortcodes($content)));
    }

    private function images(\WC_Product $product, string $name): array
    {
        $ids = array_values(array_unique(array_filter(array_merge(
            [$product->get_image_id()], $product->get_gallery_image_ids()
        ))));
        $images = [];
        foreach ($ids as $id) {
            $url = wp_get_attachment_image_url($id, 'full');
            if (! is_string($url) || $url === '') {
                continue;
            }
            $thumbnail = wp_get_attachment_image_url($id, 'woocommerce_thumbnail');
            $images[] = ['id' => (int) $id, 'url' => esc_url_raw($url),
                'thumbnailUrl' => esc_url_raw(is_string($thumbnail) ? $thumbnail : $url),
                'alt' => $this->text($name)];
        }
        return $images;
    }

    private function terms(int $productId, string $taxonomy, string $language): array
    {
        $terms = wp_get_object_terms($productId, $taxonomy);
        if (is_wp_error($terms)) {
            throw new \RuntimeException('Wholesale taxonomy unavailable');
        }
        $all = [];
        foreach ($terms as $term) {
            if (! $term instanceof \WP_Term) {
                continue;
            }
            $all[$term->term_id] = $term;
            if ($taxonomy === 'product_cat') {
                foreach (get_ancestors($term->term_id, $taxonomy, 'taxonomy') as $ancestor) {
                    $parent = get_term((int) $ancestor, $taxonomy);
                    if ($parent instanceof \WP_Term) {
                        $all[$parent->term_id] = $parent;
                    }
                }
            }
        }
        return array_values(array_map(function (\WP_Term $term) use ($language): array {
            $translated = $this->taxonomy->translateTerm($term, $language);
            return ['id' => (int) $term->term_id, 'canonicalSlug' => $term->slug,
                'slug' => $translated->slug, 'label' => $this->text($translated->name),
                'parentId' => (int) $term->parent];
        }, $all));
    }

    private function variationAttributes(\WC_Product $product, string $language): array
    {
        $attributes = [];
        foreach ($product->get_attributes() as $taxonomy => $slug) {
            if (! is_string($slug) || preg_match('/price|cost|margin|tier|discount|floor/i', (string) $taxonomy)) {
                continue;
            }
            $term = get_term_by('slug', $slug, $taxonomy);
            $translated = $term instanceof \WP_Term ? $this->taxonomy->translateTerm($term, $language) : null;
            $attributes[] = ['attribute' => $this->text((string) $taxonomy),
                'canonicalValue' => $slug, 'value' => $translated?->slug ?? $this->text($slug),
                'label' => $translated !== null ? $this->text($translated->name) : $this->text($slug)];
        }
        return $attributes;
    }
}
