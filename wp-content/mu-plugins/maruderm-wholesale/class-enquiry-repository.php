<?php

namespace Maruderm\Wholesale;

defined('ABSPATH') || exit;

/** Private, single-row snapshots; never WooCommerce orders or post-meta fragments. */
final class EnquiryRepository
{
    public const TYPE = 'maruderm_enquiry';

    public function __construct(private \wpdb $database) {}

    public function boot(): void
    {
        add_action('init', [$this, 'registerType']);
    }

    public function registerType(): void
    {
        register_post_type(self::TYPE, [
            'label' => 'Wholesale enquiries', 'public' => false, 'publicly_queryable' => false,
            'show_ui' => false, 'show_in_rest' => false, 'show_in_graphql' => false,
            'exclude_from_search' => true, 'query_var' => false, 'rewrite' => false,
            'supports' => [], 'map_meta_cap' => false,
            'capabilities' => array_fill_keys([
                'read_post', 'edit_post', 'delete_post', 'edit_posts', 'edit_others_posts',
                'publish_posts', 'read_private_posts', 'delete_posts', 'create_posts',
            ], 'do_not_allow'),
        ]);
    }

    public function existing(int $customerId, string $keyHash): array|\WP_Error|null
    {
        $posts = $this->query([
            'post_type' => self::TYPE, 'post_status' => 'private', 'author' => $customerId,
            'name' => $this->slug($customerId, $keyHash), 'posts_per_page' => 2,
            'suppress_filters' => true,
        ]);
        if (is_wp_error($posts)) {
            return $posts;
        }
        if (count($posts) > 1) {
            return $this->error();
        }
        return $posts === [] ? null : $this->decode($posts[0], $customerId);
    }

    public function owned(int $id, int $customerId): array|\WP_Error|null
    {
        wp_cache_delete($id, 'posts');
        $this->database->last_error = '';
        $post = get_post($id);
        if ($this->database->last_error !== '') {
            return $this->error();
        }
        if (! $post instanceof \WP_Post || $post->post_type !== self::TYPE
            || $post->post_status !== 'private' || (int) $post->post_author !== $customerId
        ) {
            return null;
        }
        return $this->decode($post, $customerId);
    }

    public function page(int $customerId, int $page): array|\WP_Error
    {
        $posts = $this->query([
            'post_type' => self::TYPE, 'post_status' => 'private', 'author' => $customerId,
            'posts_per_page' => 21, 'offset' => ($page - 1) * 20,
            'orderby' => 'ID', 'order' => 'DESC', 'suppress_filters' => true,
        ]);
        if (is_wp_error($posts)) {
            return $posts;
        }
        $records = [];
        foreach (array_slice($posts, 0, 20) as $post) {
            $record = $this->decode($post, $customerId);
            if (is_wp_error($record)) {
                return $record;
            }
            $records[] = $record;
        }
        return ['enquiries' => $records, 'page' => $page, 'perPage' => 20, 'hasMore' => count($posts) > 20];
    }

    /** Staff callers must authorize separately; customer endpoints never call this. */
    public function staffRead(int $id): array|\WP_Error|null
    {
        wp_cache_delete($id, 'posts');
        $this->database->last_error = '';
        $post = get_post($id);
        if ($this->database->last_error !== '') {
            return $this->error();
        }
        return $post instanceof \WP_Post && $post->post_type === self::TYPE && $post->post_status === 'private'
            ? $this->decode($post, (int) $post->post_author) : null;
    }

    public function staffPage(int $page): array|\WP_Error
    {
        $posts = $this->query([
            'post_type' => self::TYPE, 'post_status' => 'private',
            'posts_per_page' => 21, 'offset' => ($page - 1) * 20,
            'orderby' => 'ID', 'order' => 'DESC', 'suppress_filters' => true,
        ]);
        if (is_wp_error($posts)) {
            return $posts;
        }
        $records = [];
        foreach (array_slice($posts, 0, 20) as $post) {
            $record = $this->decode($post, (int) $post->post_author);
            if (is_wp_error($record)) {
                return $record;
            }
            $records[] = $record;
        }
        return ['enquiries' => $records, 'page' => $page, 'hasMore' => count($posts) > 20];
    }

    public function create(int $customerId, array $record): array|\WP_Error
    {
        // Encoding HTML-significant characters keeps core content sanitization
        // from rewriting JSON. All fields are validated before this one insert.
        $json = wp_json_encode($record, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if (! is_string($json)) {
            return $this->error();
        }
        $id = wp_insert_post([
            'post_type' => self::TYPE, 'post_status' => 'private', 'post_author' => $customerId,
            'post_title' => 'Wholesale enquiry', 'post_name' => $this->slug($customerId, $record['keyHash']),
            'post_content' => wp_slash($json), 'post_excerpt' => '',
            'comment_status' => 'closed', 'ping_status' => 'closed',
        ], true, false);
        if (is_wp_error($id) || ! $id) {
            return $this->error();
        }
        return $this->owned((int) $id, $customerId) ?? $this->error();
    }

    private function decode(\WP_Post $post, int $customerId): array|\WP_Error
    {
        try {
            $record = json_decode($post->post_content, true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return $this->error();
        }
        if ($post->post_type !== self::TYPE || $post->post_status !== 'private'
            || (int) $post->post_author !== $customerId || ! is_array($record)
            || ($record['schemaVersion'] ?? null) !== 1 || ($record['customerId'] ?? null) !== $customerId
            || ($record['status'] ?? null) !== 'submitted' || ! is_array($record['company'] ?? null)
            || ! is_array($record['lines'] ?? null) || $record['lines'] === []
            || ! in_array($record['language'] ?? null, ['uk', 'ru'], true)
            || ! is_string($record['submittedAt'] ?? null) || ! is_string($record['supportRequest'] ?? null)
            || ! is_string($record['keyHash'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/', $record['keyHash'])
            || ! is_string($record['requestHash'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/', $record['requestHash'])
            || $post->post_name !== $this->slug($customerId, $record['keyHash'])
        ) {
            return $this->error();
        }
        return array_replace($record, ['id' => (int) $post->ID]);
    }

    private function slug(int $customerId, string $keyHash): string
    {
        return 'wholesale-' . $customerId . '-' . $keyHash;
    }

    private function query(array $args): array|\WP_Error
    {
        // A failed lookup must never be mistaken for an unused idempotency key.
        // Force fresh query results while holding the caller's per-user lock.
        $this->database->last_error = '';
        $posts = get_posts($args + [
            'cache_results' => false, 'update_post_meta_cache' => false, 'update_post_term_cache' => false,
        ]);
        return $this->database->last_error === '' ? $posts : $this->error();
    }

    private function error(): \WP_Error
    {
        return new \WP_Error('wholesale_enquiry_unavailable', 'wholesale_enquiry_unavailable', ['status' => 503]);
    }
}
