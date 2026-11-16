<?php

namespace Maruderm\Wholesale;

defined('ABSPATH') || exit;

final class ApplicationStore
{
    public const META_KEY = '_maruderm_wholesale_application';
    public const STATES = ['pending', 'approved', 'rejected', 'revoked'];

    public function __construct(private UserLock $lock, private ?Notifications $notifications = null) {}

    public function get(int $userId): array|\WP_Error
    {
        if ($userId < 1 || ! get_userdata($userId)) {
            return $this->error('wholesale_user_missing', 404);
        }

        // Never use a frontend session's cached approval. Also reject ambiguous metadata.
        wp_cache_delete($userId, 'user_meta');
        $records = get_user_meta($userId, self::META_KEY, false);
        if ($records === []) {
            return ['status' => 'not_applied', 'revision' => '', 'business' => []];
        }
        $record = $records[0];
        if (count($records) !== 1 || ! is_array($record)
            || ! in_array($record['status'] ?? '', self::STATES, true)
            || ! is_string($record['revision'] ?? null) || $record['revision'] === ''
            || ! is_array($record['business'] ?? null)
        ) {
            return $this->error('wholesale_record_invalid', 503);
        }
        $this->notifications?->application($userId, $record);
        return $record;
    }

    public function submit(int $userId, array $input): array|\WP_Error
    {
        $allowed = ['company', 'contactName', 'phone', 'website', 'taxId'];
        if (array_diff(array_keys($input), $allowed)) {
            return $this->error('wholesale_invalid_fields', 400);
        }
        $business = [];
        foreach ($allowed as $field) {
            $value = $input[$field] ?? '';
            if (! is_string($value) || strlen($value) > 500) {
                return $this->error('wholesale_invalid_fields', 400);
            }
            $business[$field] = sanitize_text_field($value);
        }
        foreach (['company', 'contactName', 'phone'] as $field) {
            if ($business[$field] === '') {
                return $this->error('wholesale_required_fields', 400);
            }
        }
        if ($business['website'] !== '') {
            $website = esc_url_raw($business['website'], ['https', 'http']);
            if (! $website || ! wp_http_validate_url($website)) {
                return $this->error('wholesale_invalid_website', 400);
            }
            $business['website'] = $website;
        }

        $before = $this->get($userId);
        if (is_wp_error($before)) {
            return $before;
        }
        // Approved details cannot be changed behind the reviewer's back.
        if (in_array($before['status'], ['pending', 'approved'], true)) {
            return $this->error('wholesale_application_exists', 409);
        }
        return $this->save($userId, $before, [
            'status' => 'pending', 'business' => $business,
            'submittedAt' => gmdate('c'), 'reviewedAt' => null, 'reviewedBy' => null,
        ]);
    }

    public function review(int $userId, string $status, string $revision, int $reviewer): array|\WP_Error
    {
        if ($reviewer < 1 || ! user_can($reviewer, AccessPolicy::REVIEW)) {
            return $this->error('wholesale_review_forbidden', 403);
        }
        return $this->lock->run($userId, function () use ($userId, $status, $revision, $reviewer): array|\WP_Error {
            // Quote publication and all application writes share this customer lock.
            // Recheck authority and state inside it; CAS still protects against stale tabs.
            if (! user_can($reviewer, AccessPolicy::REVIEW)) {
                return $this->error('wholesale_review_forbidden', 403);
            }
            $before = $this->get($userId);
            if (is_wp_error($before)) {
                return $before;
            }
            $transitions = ['pending' => ['approved', 'rejected'], 'approved' => ['revoked']];
            if ($revision === '' || ! hash_equals($before['revision'], $revision)
                || ! in_array($status, $transitions[$before['status']] ?? [], true)
            ) {
                return $this->error('wholesale_stale_review', 409);
            }
            return $this->persist($userId, $before, array_merge($before, [
                'status' => $status, 'reviewedAt' => gmdate('c'), 'reviewedBy' => $reviewer,
            ]));
        });
    }

    private function save(int $userId, array $before, array $after): array|\WP_Error
    {
        // add_user_meta(unique=true) alone is SELECT then INSERT. Existing-record
        // resubmission must serialize too, without re-entering the review lock.
        return $this->lock->run($userId, function () use ($userId, $before, $after): array|\WP_Error {
            $current = $this->get($userId);
            if (is_wp_error($current)) {
                return $current;
            }
            if ($before['status'] === 'not_applied' && $current['status'] !== 'not_applied') {
                return $this->error('wholesale_application_exists', 409);
            }
            if ($current !== $before) {
                return $this->error('wholesale_save_conflict', 409);
            }
            return $this->persist($userId, $current, $after);
        });
    }

    private function persist(int $userId, array $before, array $after): array|\WP_Error
    {
        $after['revision'] = wp_generate_uuid4();
        // Compare the entire old record: a stale tab cannot undo a newer staff decision.
        $saved = $before['status'] === 'not_applied'
            ? add_user_meta($userId, self::META_KEY, wp_slash($after), true)
            : update_user_meta($userId, self::META_KEY, wp_slash($after), $before);
        if (! $saved) {
            return $this->error('wholesale_save_conflict', 409);
        }
        $readBack = $this->get($userId);
        if (is_wp_error($readBack) || ($readBack['revision'] ?? '') !== $after['revision']) {
            return $this->error('wholesale_save_unverified', 409);
        }
        return $readBack;
    }

    public function error(string $code, int $status): \WP_Error
    {
        // Stable machine codes let the storefront supply its Ukrainian/Russian copy.
        return new \WP_Error($code, $code, ['status' => $status]);
    }
}
