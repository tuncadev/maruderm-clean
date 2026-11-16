<?php
/** Focused offline price/privacy and canonical-identity checks; no WordPress writes. */
define('ABSPATH', __DIR__ . '/nonexistent-wordpress/');
final class WP_Error {
    public function __construct(public string $code, public string $message, public array $data) {}
}
final class WP_REST_Request {
    public function __construct(private array $params = []) {}
    public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
}
final class WP_Post {
    public function __construct(public int $ID, public string $post_title, public string $post_name,
        public string $post_status = 'publish', public string $post_content = '<p>Догляд [products ids="1"]</p>',
        public string $post_excerpt = 'Короткий опис', public string $post_password = '', public int $post_parent = 0) {}
}
final class WP_Term {
    public function __construct(public int $term_id, public string $slug, public string $name,
        public string $taxonomy = 'product_cat', public int $parent = 0) {}
}
final class WC_Product {
    public string $secret = 'DO_NOT_EXPOSE_94856';
    public function __construct(public int $id, public string $type = 'simple', public string $status = 'publish',
        public string $visibility = 'visible', public string $stock = 'instock', public string $sku = 'SKU', public int $parent = 0) {}
    public function get_id(): int { return $this->id; }
    public function get_status(): string { return $this->status; }
    public function get_catalog_visibility(): string { return $this->visibility; }
    public function is_type(string $type): bool { return $type === $this->type; }
    public function get_type(): string { return $this->type; }
    public function get_sku(string $context = 'view'): string {
        // Installed WooCommerce variation view getters inherit a missing parent SKU.
        return $this->type === 'variation' && $context === 'view' && $this->sku === ''
            ? wc_get_product($this->parent)->get_sku() : $this->sku;
    }
    public function get_stock_status(): string { return $this->stock; }
    public function is_in_stock(): bool { return $this->stock !== 'outofstock'; }
    public function get_slug(): string { return 'canonical-' . $this->id; }
    public function get_parent_id(): int { return $this->parent; }
    public function get_image_id(): int { return $this->id === 2 ? 0 : 50; }
    public function get_gallery_image_ids(): array { return $this->id === 2 ? [] : [50, 51, 51]; }
    public function get_children(): array { return $this->type === 'variable' ? [6, 7, 13] : []; }
    public function get_attributes(): array { return ['pa_size' => 'small', 'wholesale_price' => $this->secret]; }
    public function __call(string $name, array $args): never { throw new RuntimeException('Unexpected/price-dependent product access: ' . $name); }
}
final class Fixture {
    public static array $products = [];
    public static array $posts = [];
    public static array $terms = [];
    public static array $routes = [];
    public static array $query = [];
    public static bool $taxonomyFailure = false;
    public static int $count = 0;
    public static array $translations = [];
}
function check(bool $value, string $why): void { if (! $value) { throw new RuntimeException($why); } Fixture::$count++; }
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function wc_get_product(int $id): WC_Product|false { return Fixture::$products[$id] ?? false; }
function wc_get_products(array $args): array { return array_values(Fixture::$products); }
function get_posts(array $args): array { Fixture::$query = $args; return [101, 1, 2, 3, 4, 5, 8, 9, 10]; }
function get_post(int $id): WP_Post|false { return Fixture::$posts[$id] ?? false; }
function post_password_required(int $id): bool { return false; } // Simulate an unlocked cookie; public projection must still exclude protection.
function pll_get_post_translations(int $id): array { return Fixture::$translations[$id] ?? (in_array($id, [1, 101], true) ? ['uk' => 1, 'ru' => 101] : ['uk' => $id]); }
function pll_get_post(int $id, string $lang): int { return pll_get_post_translations($id)[$lang] ?? 0; }
function pll_get_post_language(int $id, string $field): string {
    foreach (Fixture::$translations as $translations) { if (($translations['ru'] ?? null) === $id) { return 'ru'; } }
    return $id === 101 ? 'ru' : 'uk';
}
function pll_get_term(int $id, string $language): int { return ['ru' => [10 => 110, 11 => 111, 20 => 120, 30 => 130]][$language][$id] ?? 0; }
function wp_get_object_terms(int $id, string $taxonomy): array|WP_Error {
    if (Fixture::$taxonomyFailure) { return new WP_Error('internal_secret', 'secret backend text', []); }
    $ids = $taxonomy === 'product_cat' ? ($id === 1 ? [11] : [10]) : ($taxonomy === 'pa_skin_type' ? [20] : []);
    return array_map(fn (int $id): WP_Term => Fixture::$terms[$id], $ids);
}
function get_term(int $id, string $taxonomy): WP_Term|false { return Fixture::$terms[$id] ?? false; }
function get_term_by(string $field, string $value, string $taxonomy): WP_Term|false {
    foreach (Fixture::$terms as $term) { if ($term->taxonomy === $taxonomy && $term->slug === $value) { return $term; } }
    return false;
}
function get_ancestors(int $id, string $taxonomy, string $type): array { return $id === 11 ? [10] : []; }
function wp_get_attachment_image_url(int $id, string $size): string { return 'https://media.example.invalid/' . $id . '-' . $size . '.jpg'; }
function esc_url_raw(string $url): string { return $url; }
function wp_strip_all_tags(string $text): string { return strip_tags(preg_replace('#<(script|style)[^>]*>.*?</\1>#is', '', $text)); }
function strip_shortcodes(string $text): string { return preg_replace('/\[products[^\]]*\]/', '', $text); }
function add_action(string $hook, mixed $callback): void {}
function register_rest_route(string $namespace, string $route, array $args): void { Fixture::$routes[$namespace . $route] = $args; }

require __DIR__ . '/../wp-content/mu-plugins/maruderm-multilingual/class-product-identity-resolver.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-multilingual/class-taxonomy-presentation-resolver.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-access-policy.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-catalog-projection.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-catalog-repository.php';
require __DIR__ . '/../wp-content/mu-plugins/maruderm-wholesale/class-catalog-controller.php';

foreach ([new WC_Product(1, sku: 'SKU-1'), new WC_Product(101, sku: 'WRONG_TRANSLATED_SKU'),
    new WC_Product(2, stock: 'outofstock'), new WC_Product(3, visibility: 'hidden'),
    new WC_Product(4, status: 'draft'), new WC_Product(5, type: 'variable'),
    new WC_Product(6, type: 'variation', sku: 'SKU-6', parent: 5), new WC_Product(7, type: 'variation', stock: 'outofstock', parent: 5),
    new WC_Product(8, type: 'external'), new WC_Product(9, sku: ''), new WC_Product(10),
    new WC_Product(13, type: 'variation', status: 'draft', parent: 5)] as $product) {
    Fixture::$products[$product->id] = $product;
    Fixture::$posts[$product->id] = new WP_Post($product->id, 'Товар ' . $product->id, 'uk-' . $product->id, $product->status, post_parent: $product->parent);
}
Fixture::$posts[101] = new WP_Post(101, 'Товар по-русски', 'ru-product');
foreach ([new WP_Term(10, 'skin', 'Шкіра'), new WP_Term(11, 'serums', 'Сироватки', parent: 10),
    new WP_Term(110, 'kozha', 'Кожа'), new WP_Term(111, 'syvorotki', 'Сыворотки', parent: 110),
    new WP_Term(20, 'dry', 'Суха', 'pa_skin_type'), new WP_Term(120, 'suhaya', 'Сухая', 'pa_skin_type'),
    new WP_Term(30, 'small', 'Малий', 'pa_size'), new WP_Term(130, 'malyy', 'Малый', 'pa_size')] as $term) {
    Fixture::$terms[$term->term_id] = $term;
}
$projection = new Maruderm\Wholesale\CatalogProjection(new Maruderm\Multilingual\ProductIdentityResolver(), new Maruderm\Multilingual\TaxonomyPresentationResolver());
$repository = new Maruderm\Wholesale\CatalogRepository($projection);
$controller = new Maruderm\Wholesale\CatalogController($repository);
$uk = $controller->catalog(new WP_REST_Request(['language' => 'uk']));
$ru = $controller->catalog(new WP_REST_Request(['language' => 'ru']));
check(is_array($uk) && is_array($ru), 'Both languages resolve');
check(count($uk['products']) === 6, 'Canonical identity deduplicates translations and excludes hidden/draft products');
check(array_column($uk['products'], 'databaseId') === array_column($ru['products'], 'databaseId'), 'Language never changes commerce IDs');
check(array_column($uk['products'], 'sku') === array_column($ru['products'], 'sku'), 'Language never changes canonical SKUs');
check($ru['products'][0]['databaseId'] === 1 && $ru['products'][0]['sku'] === 'SKU-1', 'Translated post cannot supply commerce identity');
check($ru['products'][0]['name'] === 'Товар по-русски' && $ru['products'][0]['slug'] === 'ru-product', 'Russian authored presentation used');
check($uk['products'][0]['name'] === 'Товар 1', 'Ukrainian authored presentation used');
check($ru['products'][0]['resolvedLanguage'] === 'ru' && ! $ru['products'][0]['fallbackUsed'], 'Actual translation identified');
check($ru['products'][1]['resolvedLanguage'] === 'uk' && $ru['products'][1]['fallbackUsed'], 'Missing translation explicitly flagged');
check(Fixture::$query['suppress_filters'] === true && Fixture::$query['post_status'] === 'publish', 'Independent published query contract');
check(count($uk['products'][0]['images']) === 2, 'Featured and gallery images deduplicated');
check($uk['products'][1]['images'] === [], 'Missing media remains absent rather than fake');
check(! str_contains($uk['products'][0]['description'], '<') && ! str_contains($uk['products'][0]['description'], '[products'), 'Descriptions contain no HTML or rendered commerce shortcodes');
check($uk['products'][0]['availability']['enquiryEligible'], 'Simple in-stock product eligible without reading price');
check(! $uk['products'][1]['availability']['enquiryEligible'] && $uk['products'][1]['availability']['stockStatus'] === 'outofstock', 'Unavailable product retains actual stock and is ineligible');
$variable = $repository->product(5, 'ru');
check($variable['availability']['requiresVariation'] && ! $variable['availability']['enquiryEligible'], 'Variable parent requires an exact variation');
check(count($variable['variations']) === 2, 'Only published variation identities exposed');
check($variable['variations'][0]['databaseId'] === 6 && $variable['variations'][0]['parentId'] === 5, 'Variation identity and parent preserved');
check($variable['variations'][0]['availability']['enquiryEligible'], 'In-stock variation eligible');
check(! $variable['variations'][1]['availability']['enquiryEligible'], 'Unavailable variation ineligible');
check(count($variable['variations'][0]['variationAttributes']) === 1, 'Financial variation attributes never serialized');
check($variable['variations'][0]['variationAttributes'][0]['label'] === 'Малый', 'Variation attribute localized');
check(! $repository->product(8, 'uk')['availability']['enquiryEligible'], 'External checkout products cannot bypass exact-SKU enquiry support');
check(! $repository->product(9, 'uk')['availability']['enquiryEligible'], 'Missing SKU cannot be used for an enquiry');
check($repository->product(101, 'ru')['databaseId'] === 1, 'Translated numeric lookup canonicalized');
foreach ([3, 4, 999] as $id) { check($repository->product($id, 'uk') === null, 'Disabled/missing lookup absent: ' . $id); }
check($ru['products'][0]['categories'][0]['id'] === 11 && $ru['products'][0]['categories'][0]['slug'] === 'syvorotki', 'Category keeps canonical ID and localized slug');
check(count($ru['products'][0]['categories']) === 2, 'Parent categories available for filter unions');
check($ru['filters']['skinTypes'][0]['id'] === 20 && $ru['filters']['skinTypes'][0]['label'] === 'Сухая', 'Localized filter metadata uses canonical identity');
check($uk['filters']['categories'][0]['count'] === 1, 'Category counts use canonical products once');
check($uk['products'][0]['minimumQuantity'] === 10, 'Only approved per-product quantity minimum exposed');
$wire = json_encode([$uk, $ru], JSON_THROW_ON_ERROR);
check(! str_contains($wire, 'DO_NOT_EXPOSE') && ! str_contains($wire, 'WRONG_TRANSLATED_SKU'), 'Private price sentinel and translated commerce identity never leak');
$scan = function (array $data) use (&$scan): bool {
    foreach ($data as $key => $value) {
        if (is_string($key) && preg_match('/price|cost|margin|tier|currency|discount|floor/i', $key)) { return false; }
        if (is_array($value) && ! $scan($value)) { return false; }
    }
    return true;
};
check($scan([$uk, $ru]), 'Financial keys absent at every nesting level');
$bad = $controller->catalog(new WP_REST_Request(['language' => ['ru']]));
check($bad instanceof WP_Error && $bad->data['status'] === 400, 'Malformed language rejected');
check($controller->catalog(new WP_REST_Request(['language' => 'en'])) instanceof WP_Error, 'Unsupported language rejected');
check($controller->product(new WP_REST_Request(['id' => 999]))->data['status'] === 404, 'Missing product route returns404');
check($controller->product(new WP_REST_Request(['id' => -1]))->data['status'] === 404, 'Malformed product route returns404');

$savedPosts = [];
foreach ([1, 101, 5, 6] as $id) { $savedPosts[$id] = clone Fixture::$posts[$id]; }
Fixture::$posts[1]->post_password = 'fixture-password';
Fixture::$posts[1]->post_content = 'PRIVATE_CANONICAL_COPY';
check($controller->product(new WP_REST_Request(['id' => 1]))->data['status'] === 404, 'Protected canonical detail excluded even with simulated unlocked cookie');
check($controller->product(new WP_REST_Request(['id' => 101, 'language' => 'ru']))->data['status'] === 404, 'Translated ID cannot bypass protected canonical product');
$protectedUk = $repository->catalog('uk'); $protectedRu = $repository->catalog('ru');
check(! in_array(1, array_column($protectedUk['products'], 'databaseId'), true), 'Protected canonical absent from catalog');
check(array_column($protectedUk['products'], 'databaseId') === array_column($protectedRu['products'], 'databaseId'), 'Protection preserves canonical IDs across languages');
check(! str_contains(json_encode([$protectedUk, $protectedRu]), 'PRIVATE_CANONICAL_COPY'), 'Protected canonical body never escapes');
Fixture::$posts[1] = clone $savedPosts[1];
Fixture::$posts[101]->post_password = 'fixture-password';
Fixture::$posts[101]->post_content = 'PRIVATE_TRANSLATED_COPY';
Fixture::$posts[101]->post_excerpt = 'PRIVATE_TRANSLATED_LEAD';
Fixture::$posts[101]->post_title = 'PRIVATE_TRANSLATED_TITLE';
$protectedTranslation = $repository->product(1, 'ru');
check($protectedTranslation['presentationDatabaseId'] === 1 && $protectedTranslation['resolvedLanguage'] === 'uk' && $protectedTranslation['fallbackUsed'], 'Protected translation explicitly falls back to public canonical copy');
check($protectedTranslation['databaseId'] === 1 && $protectedTranslation['name'] === 'Товар 1', 'Protected translation fallback preserves commerce identity and safe title');
check(! str_contains(json_encode($protectedTranslation), 'PRIVATE_TRANSLATED'), 'Protected title/lead/body never escape');
check(array_column($repository->catalog('uk')['products'], 'databaseId') === array_column($repository->catalog('ru')['products'], 'databaseId'), 'Protected translation does not remove IDs from one language');
Fixture::$posts[101] = clone $savedPosts[101];
Fixture::$posts[6]->post_password = 'fixture-variation-password';
Fixture::$posts[6]->post_content = 'PRIVATE_VARIATION_COPY';
check($controller->product(new WP_REST_Request(['id' => 6]))->data['status'] === 404, 'Protected variation detail excluded');
check(! in_array(6, array_column($repository->product(5, 'uk')['variations'], 'databaseId'), true), 'Protected variation excluded from parent choices');
Fixture::$posts[6] = clone $savedPosts[6];
Fixture::$posts[5]->post_password = 'fixture-parent-password';
Fixture::$posts[6]->post_content = 'PRIVATE_PARENT_VARIATION_COPY';
check($controller->product(new WP_REST_Request(['id' => 6]))->data['status'] === 404, 'Protected parent prevents direct child access');
check($controller->product(new WP_REST_Request(['id' => 5]))->data['status'] === 404, 'Protected parent detail excluded');
check(! str_contains(json_encode($repository->catalog('uk')), 'PRIVATE_PARENT_VARIATION_COPY'), 'Protected-parent child content never escapes in catalog');
Fixture::$posts[5] = clone $savedPosts[5]; Fixture::$posts[6] = clone $savedPosts[6];
$ownSku = Fixture::$products[6]->sku; Fixture::$products[6]->sku = '';
check(Fixture::$products[6]->get_sku() === Fixture::$products[5]->sku, 'Fixture models actual WooCommerce view-context parent-SKU fallback');
$missingOwnSku = $repository->product(6, 'uk');
check($missingOwnSku['sku'] === '' && ! $missingOwnSku['availability']['enquiryEligible'], 'Inherited parent SKU never qualifies as exact variation identity');
check($repository->product(5, 'uk')['variations'][0]['sku'] === '', 'Nested variation also exposes only its own SKU');
Fixture::$products[6]->sku = $ownSku;
check($repository->product(6, 'uk')['sku'] === $ownSku && $repository->product(6, 'uk')['availability']['enquiryEligible'], 'Actual variation-owned SKU remains eligible');

foreach ([5 => 105, 6 => 106] as $canonical => $translated) {
    Fixture::$translations[$canonical] = Fixture::$translations[$translated] = ['uk' => $canonical, 'ru' => $translated];
}
Fixture::$products[105] = new WC_Product(105, type: 'variable');
Fixture::$products[106] = new WC_Product(106, type: 'variation', sku: 'WRONG_TRANSLATED_VARIANT_SKU', parent: 105);
Fixture::$posts[105] = new WP_Post(105, 'Локализованный родитель', 'ru-parent');
Fixture::$posts[106] = new WP_Post(106, 'Локализованный вариант', 'ru-variation', post_content: 'PRIVATE_TRANSLATED_PARENT_CHILD_COPY', post_parent: 105);
$localizedParent = clone Fixture::$posts[105];
$localizedChild = clone Fixture::$posts[106];
foreach (['password', 'draft', 'private', 'missing', 'cycle', 'non_product_parent', 'mismatched_parent'] as $mode) {
    Fixture::$posts[105] = clone $localizedParent; Fixture::$posts[106] = clone $localizedChild;
    Fixture::$products[105]->status = 'publish'; Fixture::$products[105]->visibility = 'visible';
    if ($mode === 'password') { Fixture::$posts[105]->post_password = 'fixture-localized-parent-password'; }
    if (in_array($mode, ['draft', 'private'], true)) { Fixture::$posts[105]->post_status = $mode; Fixture::$products[105]->status = $mode; }
    if ($mode === 'missing') { Fixture::$posts[106]->post_parent = 9999; }
    if ($mode === 'cycle') { Fixture::$posts[105]->post_parent = 106; }
    if ($mode === 'non_product_parent') { Fixture::$posts[107] = new WP_Post(107, 'Not a product', 'not-product'); Fixture::$posts[106]->post_parent = 107; }
    if ($mode === 'mismatched_parent') { Fixture::$posts[106]->post_parent = 10; }
    $safeChild = $repository->product(6, 'ru'); $safeParent = $repository->product(5, 'ru');
    check($safeChild['presentationDatabaseId'] === 6 && $safeChild['resolvedLanguage'] === 'uk' && $safeChild['fallbackUsed'], 'Nonpublic localized ancestry uses explicit safe fallback: ' . $mode);
    check(! str_contains(json_encode([$safeChild, $safeParent]), 'PRIVATE_TRANSLATED_PARENT_CHILD_COPY'), 'Localized-parent child copy absent in direct and nested responses: ' . $mode);
    check($safeChild['databaseId'] === 6 && $safeChild['sku'] === $ownSku && $safeParent['variations'][0]['databaseId'] === 6, 'Localized ancestry never changes canonical variant identity: ' . $mode);
}
Fixture::$posts[105] = clone $localizedParent; Fixture::$posts[106] = clone $localizedChild;
Fixture::$products[105]->status = 'publish'; Fixture::$products[105]->visibility = 'visible';
$publicLocalizedChild = $repository->product(6, 'ru');
check($publicLocalizedChild['presentationDatabaseId'] === 106 && $publicLocalizedChild['resolvedLanguage'] === 'ru' && ! $publicLocalizedChild['fallbackUsed'], 'Public translated child and parent remain localized');
check($publicLocalizedChild['sku'] === $ownSku && $publicLocalizedChild['description'] === 'PRIVATE_TRANSLATED_PARENT_CHILD_COPY', 'Public authored child content allowed without localized SKU substitution');
Fixture::$products[105]->visibility = 'hidden'; Fixture::$products[106]->visibility = 'hidden';
check($repository->product(6, 'ru')['presentationDatabaseId'] === 106 && ! $repository->product(6, 'ru')['fallbackUsed'], 'Intentionally catalog-hidden presentation copies remain readable translations');
Fixture::$products[5]->visibility = 'hidden';
check($controller->product(new WP_REST_Request(['id' => 6, 'language' => 'ru']))->data['status'] === 404, 'Hidden canonical commerce parent still prevents translated child access');
Fixture::$products[5]->visibility = 'visible';
Fixture::$posts[105]->post_password = 'fixture-localized-parent-password';
check($repository->product(106, 'ru')['presentationDatabaseId'] === 6, 'Translated numeric variation ID cannot bypass localized-parent protection');
unset(Fixture::$products[105], Fixture::$products[106], Fixture::$posts[105], Fixture::$posts[106], Fixture::$posts[107]);
Fixture::$translations = [];

Fixture::$taxonomyFailure = true;
$failed = $controller->catalog(new WP_REST_Request());
check($failed instanceof WP_Error && $failed->code === 'wholesale_catalog_unavailable' && $failed->data['status'] === 503, 'Backend failure produces generic503 without partial output');
check(! str_contains(json_encode($failed), 'secret backend text'), 'Internal error text never escapes');
$unavailable = new Maruderm\Wholesale\CatalogController(new Maruderm\Wholesale\CatalogRepository(new Maruderm\Wholesale\CatalogProjection(null, null)));
check($unavailable->catalog(new WP_REST_Request())->data['status'] === 503, 'Missing dependencies fail safely');
$controller->routes();
foreach (Fixture::$routes as $route) { check($route['methods'] === 'GET' && $route['permission_callback'] === '__return_true', 'Public price-free read-only route'); }
echo 'Wholesale catalog: ' . Fixture::$count . " focused checks passed.\n";
