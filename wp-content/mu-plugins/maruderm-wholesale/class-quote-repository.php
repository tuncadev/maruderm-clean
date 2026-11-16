<?php

namespace Maruderm\Wholesale;

defined('ABSPATH') || exit;

/** One private document per enquiry; a save atomically retains every earlier revision. */
final class QuoteRepository
{
    public const TYPE = 'maruderm_quote';

    public function __construct(private \wpdb $database) {}

    public function boot(): void
    {
        add_action('init', [$this, 'registerType']);
    }

    public function registerType(): void
    {
        register_post_type(self::TYPE, [
            'label' => 'Wholesale quotes', 'public' => false, 'publicly_queryable' => false,
            'show_ui' => false, 'show_in_rest' => false, 'show_in_graphql' => false,
            'exclude_from_search' => true, 'query_var' => false, 'rewrite' => false,
            'supports' => [], 'map_meta_cap' => false,
            'capabilities' => array_fill_keys([
                'read_post', 'edit_post', 'delete_post', 'edit_posts', 'edit_others_posts',
                'publish_posts', 'read_private_posts', 'delete_posts', 'create_posts',
            ], 'do_not_allow'),
        ]);
    }

    public function read(array $enquiry): array|\WP_Error
    {
        $this->database->last_error = '';
        $posts = get_posts([
            'post_type' => self::TYPE, 'post_status' => 'private', 'post_parent' => $enquiry['id'],
            'posts_per_page' => 2, 'suppress_filters' => true, 'cache_results' => false,
            'update_post_meta_cache' => false, 'update_post_term_cache' => false,
        ]);
        if ($this->database->last_error !== '' || count($posts) > 1) {
            return $this->error();
        }
        if ($posts === []) {
            return ['id' => 0, 'schemaVersion' => 1, 'enquiryId' => $enquiry['id'],
                'customerId' => $enquiry['customerId'], 'versions' => []];
        }
        $post = $posts[0];
        $record = json_decode($post->post_content, true);
        if (! is_array($record) || ($record['schemaVersion'] ?? null) !== 1
            || ($record['enquiryId'] ?? null) !== $enquiry['id']
            || ($record['customerId'] ?? null) !== $enquiry['customerId']
            || $post->post_type !== self::TYPE || $post->post_status !== 'private'
            || (int) $post->post_parent !== $enquiry['id']
            || $post->post_name !== 'wholesale-quote-' . $enquiry['id']
            || (int) $post->post_author !== $enquiry['customerId']
            || ! is_array($record['versions'] ?? null) || ! array_is_list($record['versions'])
            || $record['versions'] === []
        ) {
            return $this->error();
        }
        foreach ($record['versions'] as $index => $version) {
            if (! is_array($version) || ($version['version'] ?? null) !== $index + 1
                || ! in_array($version['status'] ?? null, ['draft', 'sent'], true)
                || ! is_array($version['lines'] ?? null) || ! is_string($version['internalNote'] ?? null)
                || ! is_string($version['currency'] ?? null) || ! is_string($version['terms'] ?? null)
                || ! is_string($version['customerNote'] ?? null) || ! is_string($version['validUntil'] ?? null)
                || ! is_string($version['recordedAt'] ?? null) || ! is_int($version['staffId'] ?? null)
                || $version['staffId'] < 1 || ! preg_match('/^[A-Z]{3}$/D', $version['currency'])
                || ! array_is_list($version['lines']) || count($version['lines']) !== count($enquiry['lines'])
                || ($version['status'] === 'sent' && ($record['versions'][$index - 1]['status'] ?? null) !== 'draft')
            ) {
                return $this->error();
            }
            foreach ($version['lines'] as $lineIndex => $line) {
                $source = $enquiry['lines'][$lineIndex];
                if (! is_array($line) || array_diff(array_keys($line), ['productId', 'sku', 'name', 'quantity', 'unitPrice'])
                    || ($line['productId'] ?? null) !== $source['productId'] || ($line['sku'] ?? null) !== $source['sku']
                    || ($line['name'] ?? null) !== $source['name'] || ($line['quantity'] ?? null) !== $source['quantity']
                    || ! is_string($line['unitPrice'] ?? null) || ! preg_match('/^(?:0|[1-9][0-9]{0,8})\.[0-9]{2}$/D', $line['unitPrice'])
                ) {
                    return $this->error();
                }
            }
        }
        return ['id' => (int) $post->ID] + $record;
    }

    public function save(array $record, array $enquiry): array|\WP_Error
    {
        $id = $record['id'];
        unset($record['id']);
        $json = wp_json_encode($record, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if (! is_string($json)) {
            return $this->error();
        }
        $post = [
            'post_type' => self::TYPE, 'post_status' => 'private', 'post_author' => $record['customerId'],
            'post_parent' => $record['enquiryId'], 'post_title' => 'Wholesale quote',
            'post_name' => 'wholesale-quote-' . $record['enquiryId'], 'post_content' => wp_slash($json),
            'post_excerpt' => '', 'comment_status' => 'closed', 'ping_status' => 'closed',
        ];
        $result = $id ? wp_update_post(['ID' => $id] + $post, true, false) : wp_insert_post($post, true, false);
        if (is_wp_error($result) || ! $result) {
            return $this->error();
        }
        // Reconcile the complete persisted document; never acknowledge a partial/mismatched save.
        $saved = $this->read($enquiry);
        return is_wp_error($saved) ? $saved : (($saved['versions'] === $record['versions']) ? $saved : $this->error());
    }

    private function error(): \WP_Error
    {
        return new \WP_Error('wholesale_quote_unavailable', 'wholesale_quote_unavailable', ['status' => 503]);
    }
}
