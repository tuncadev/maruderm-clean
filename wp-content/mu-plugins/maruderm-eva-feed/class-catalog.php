<?php
namespace Maruderm\Eva;
if (! defined('ABSPATH')) { exit; }

final class Catalog
{
    private function text($value): string
    {
        $value = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', (string) $value);
        $value = html_entity_decode(wp_strip_all_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('#(?:https?://|www\.)\S+|[\w.+-]+@[\w.-]+\.[a-z]{2,}#iu', '', $value);
        $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value);
        if ($value === null) { throw new \RuntimeException('Invalid UTF-8 product text.'); }
        return trim(preg_replace('/\s+/u', ' ', $value));
    }

    private function integer($value, string $field): int
    {
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0
            || (float) $value > 2147483647 || floor((float) $value) !== (float) $value) {
            throw new \RuntimeException("Invalid {$field} value.");
        }
        return (int) $value;
    }

    private function price($value, string $sku): string
    {
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/D', (string) $value) || (float) $value <= 0) {
            throw new \RuntimeException("Invalid regular price: {$sku}.");
        }
        return number_format((float) $value, 2, '.', '');
    }

    private function previous(string $xml): array
    {
        if ($xml === '') { return []; }
        if (str_contains($xml, '<!DOCTYPE') || str_contains($xml, '<!ENTITY')) {
            throw new \RuntimeException('Unsupported previous EVA XML declarations.');
        }
        $document = new \DOMDocument();
        if (! $document->loadXML($xml, LIBXML_NONET) || $document->documentElement->tagName !== 'yml_catalog') {
            throw new \RuntimeException('Invalid previous EVA XML.');
        }
        $previous = [];
        foreach ((new \DOMXPath($document))->query('/yml_catalog/shop/offers/offer') as $offer) {
            $id = $offer->getAttribute('id');
            if ($id === '' || isset($previous[$id])) { throw new \RuntimeException('Duplicate previous EVA offer ID.'); }
            $previous[$id] = ['sku' => $offer->getElementsByTagName('article')->item(0)?->textContent,
                'price' => $offer->getElementsByTagName('price')->item(0)?->textContent];
        }
        return $previous;
    }

    public function build(array $source, string $previousXml = ''): array
    {
        $started = $this->integer($source['started_at'] ?? null, 'snapshot start');
        $completed = $this->integer($source['completed_at'] ?? null, 'snapshot completion');
        if ($started > $completed || $completed > time() || time() - $started > 900) {
            throw new \RuntimeException('EVA source snapshot is stale or invalid.');
        }
        $stocks = [];
        foreach ($source['stocks'] as $row) {
            $sku = trim((string) ($row['sku'] ?? ''));
            if ($sku === '' || isset($stocks[$sku])) { throw new \RuntimeException("Duplicate or missing KeyCRM SKU: {$sku}."); }
            $quantity = $this->integer($row['quantity'] ?? null, 'quantity');
            $reserve = $this->integer($row['reserve'] ?? null, 'reserve');
            $stocks[$sku] = max(0, $quantity - $reserve);
        }
        $previous = $this->previous($previousXml);
        $overrides = json_decode(file_get_contents(__DIR__ . '/category-overrides.json'), true, 512, JSON_THROW_ON_ERROR);
        $offers = $categories = $seenSku = $seenId = $namesUa = $namesRu = [];
        $excluded = [];
        foreach ($source['products'] as $product) {
            $id = (string) ($product['id'] ?? '');
            $sku = trim((string) ($product['sku'] ?? ''));
            if (! preg_match('/^[1-9][0-9]*$/D', $id) || $sku === '' || isset($seenId[$id]) || isset($seenSku[$sku])
                || ($product['type'] ?? '') !== 'simple') { throw new \RuntimeException("Invalid, duplicate or unsupported product: {$sku}."); }
            $seenId[$id] = $seenSku[$sku] = true;
            if (! array_key_exists($sku, $stocks)) { throw new \RuntimeException("Missing KeyCRM stock SKU: {$sku}."); }
            if (isset($previous[$id]) && $previous[$id]['sku'] !== $sku) { throw new \RuntimeException("Offer SKU changed: {$id}."); }
            $stock = $stocks[$sku];
            $rawPrice = $product['price'] ?? '';
            if ($rawPrice === '' || $rawPrice === null) {
                if ($stock > 0) { throw new \RuntimeException("Available product has no regular price: {$sku}."); }
                if (isset($previous[$id])) { $rawPrice = $previous[$id]['price']; }
                else { $excluded[] = ['sku' => $sku, 'reason' => 'zero_stock_without_regular_price']; continue; }
            }
            $price = $this->price($rawPrice, $sku);
            $assigned = $product['categories'] ?? [];
            if ($assigned === []) { throw new \RuntimeException("Missing category: {$sku}."); }
            $maxDepth = max(array_column($assigned, 'depth'));
            $selected = array_values(array_filter($assigned, static fn ($term) => isset($overrides[$sku])
                ? (int) $term['id'] === (int) $overrides[$sku] : (int) $term['depth'] === $maxDepth));
            if (count($selected) !== 1) { throw new \RuntimeException("Ambiguous EVA category: {$sku}."); }
            $category = $selected[0];
            $category['name'] = $this->text($category['name']);
            if ($category['name'] === '' || mb_strlen($category['name']) > 255) { throw new \RuntimeException("Invalid category name: {$sku}."); }
            if (isset($categories[$category['id']]) && $categories[$category['id']] !== $category['name']) {
                throw new \RuntimeException('Category ID changed name during generation.');
            }
            $categories[$category['id']] = $category['name'];
            $nameUa = $this->text($product['name_ua'] ?? '');
            $nameRu = $this->text($product['name_ru'] ?? '');
            $descriptionUa = $this->text($product['description_ua'] ?? '');
            $descriptionRu = $this->text($product['description_ru'] ?? '');
            if ($nameUa === '' || $nameRu === '' || mb_strlen($nameUa) > 255 || mb_strlen($nameRu) > 255
                || isset($namesUa[$nameUa]) || isset($namesRu[$nameRu])
                || mb_strlen($descriptionUa) < 30 || mb_strlen($descriptionRu) < 30
                || mb_strlen($descriptionUa) > 60000 || mb_strlen($descriptionRu) > 60000) {
                throw new \RuntimeException("Invalid or duplicate EVA product text: {$sku}.");
            }
            $namesUa[$nameUa] = $namesRu[$nameRu] = true;
            $images = array_values(array_unique($product['images'] ?? [], SORT_REGULAR));
            if (count($images) < 1 || count($images) > 15) { throw new \RuntimeException("Expected 1–15 EVA images: {$sku}."); }
            foreach ($images as $image) {
                $url = $image['url'] ?? '';
                $parts = wp_parse_url($url);
                if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
                    || ! in_array($parts['host'] ?? '', ['wp.maruderm.com.ua', 'www.maruderm.com.ua', 'maruderm.com.ua'], true)
                    || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
                    || (isset($parts['port']) && $parts['port'] !== 443)
                    || preg_match('/[\s\x{0400}-\x{04FF}]/u', $url) || strlen($url) > 1999
                    || (int) ($image['width'] ?? 0) < 512 || (int) ($image['height'] ?? 0) < 512
                    || (int) ($image['width'] ?? 0) !== (int) ($image['height'] ?? 0)
                    || (int) ($image['bytes'] ?? 0) < 1 || (int) $image['bytes'] > 10485760) {
                    throw new \RuntimeException("Invalid EVA image: {$sku}.");
                }
            }
            $params = [];
            foreach ($product['params'] ?? [] as $key => $value) {
                $key = $this->text($key); $value = $this->text($value);
                if ($key === '' || $value === '' || mb_strlen($key) > 255 || mb_strlen($value) > 255) {
                    throw new \RuntimeException("Invalid EVA parameter: {$sku}.");
                }
                $params[$key] = $value;
            }
            if ($params === []) { throw new \RuntimeException("Missing EVA parameters: {$sku}."); }
            $offers[$id] = compact('id', 'sku', 'stock', 'price', 'nameUa', 'nameRu', 'descriptionUa',
                'descriptionRu', 'images', 'params') + ['categoryId' => (int) $category['id']];
        }
        if ($offers === [] || array_diff_key($previous, $offers) !== []) {
            throw new \RuntimeException('EVA offers disappeared from previous XML; reconcile before replacement.');
        }
        ksort($categories, SORT_NUMERIC);
        $report = ['source_products' => count($source['products']), 'matched_skus' => count($seenSku),
            'exported' => count($offers), 'excluded' => $excluded, 'categories' => count($categories),
            'stock_units' => array_sum(array_column($offers, 'stock')), 'source_completed_at_utc' => gmdate('c', $completed)];
        return compact('offers', 'categories', 'report');
    }

    public function xml(array $catalog): string
    {
        $writer = new \XMLWriter();
        $writer->openMemory(); $writer->setIndent(true); $writer->startDocument('1.0', 'UTF-8');
        $writer->startElement('yml_catalog'); $writer->writeAttribute('date', gmdate('Y-m-d H:i'));
        $writer->startElement('shop');
        $writer->writeElement('name', 'Maruderm');
        $writer->writeElement('url', 'https://www.maruderm.com.ua/');
        $writer->startElement('currencies'); $writer->startElement('currency');
        $writer->writeAttribute('id', 'UAH'); $writer->writeAttribute('rate', '1');
        $writer->endElement(); $writer->endElement();
        $writer->startElement('categories');
        foreach ($catalog['categories'] as $id => $name) {
            $writer->startElement('category'); $writer->writeAttribute('id', (string) $id);
            $writer->text($name); $writer->endElement();
        }
        $writer->endElement(); $writer->startElement('offers');
        foreach ($catalog['offers'] as $offer) {
            $writer->startElement('offer'); $writer->writeAttribute('id', $offer['id']);
            $writer->writeAttribute('available', $offer['stock'] > 0 ? 'true' : 'false');
            foreach (['price' => $offer['price'], 'stock_quantity' => $offer['stock'], 'currencyId' => 'UAH',
                'categoryId' => $offer['categoryId'], 'vendor' => 'Maruderm', 'article' => $offer['sku'],
                'name' => $offer['nameRu'], 'name_ua' => $offer['nameUa'],
                'description' => $offer['descriptionRu'], 'description_ua' => $offer['descriptionUa']] as $key => $value) {
                $writer->writeElement($key, (string) $value);
            }
            foreach ($offer['images'] as $image) { $writer->writeElement('picture', $image['url']); }
            foreach ($offer['params'] as $name => $value) {
                $writer->startElement('param'); $writer->writeAttribute('name', $name);
                $writer->text($value); $writer->endElement();
            }
            $writer->endElement();
        }
        $writer->endElement(); $writer->endElement(); $writer->endElement(); $writer->endDocument();
        $xml = $writer->outputMemory();
        if (count($this->previous($xml)) !== count($catalog['offers'])) { throw new \RuntimeException('EVA XML readback failed.'); }
        return $xml;
    }
}
