<?php

namespace Maruderm\Wholesale;

defined('ABSPATH') || exit;

final class EnquiryService
{
    public function __construct(
        private EnquiryRepository $records,
        private CatalogRepository $catalog,
        private ApplicationStore $applications,
        private UserLock $lock,
        private ?Notifications $notifications = null
    ) {}

    public function submit(int $customerId, mixed $input, string $key): array|\WP_Error
    {
        if (! preg_match('/^[A-Za-z0-9_.:-]{16,128}$/D', $key)) {
            return $this->error('wholesale_invalid_idempotency_key', 400);
        }
        $body = $this->normalize($input);
        if (is_wp_error($body)) {
            return $body;
        }
        $encoded = wp_json_encode($body);
        if (! is_string($encoded)) {
            return $this->error('wholesale_invalid_enquiry', 400);
        }
        $requestHash = hash('sha256', $encoded);
        $keyHash = hash('sha256', $key);
        return $this->lock->run($customerId, function () use ($customerId, $body, $keyHash, $requestHash): array|\WP_Error {
            $application = $this->approved($customerId);
            if (is_wp_error($application)) {
                return $application;
            }
            $existing = $this->records->existing($customerId, $keyHash);
            if (is_wp_error($existing)) {
                return $existing;
            }
            if ($existing !== null) {
                return hash_equals($existing['requestHash'], $requestHash)
                    ? $this->view($existing) : $this->error('wholesale_idempotency_conflict', 409);
            }
            if (! $this->catalog->available()) {
                return $this->error('wholesale_catalog_unavailable', 503);
            }
            $lines = [];
            foreach ($body['lines'] as $line) {
                $product = $this->catalog->product($line['productId'], $body['language']);
                if ($product === null || $product['databaseId'] !== $line['productId']
                    || ! $product['availability']['enquiryEligible'] || $product['sku'] !== $line['sku']
                ) {
                    // No partial acceptance or silent substitution after a stale selection.
                    return $this->error('wholesale_product_changed', 409);
                }
                $lines[] = [
                    'productId' => $product['databaseId'], 'sku' => $product['sku'],
                    'quantity' => $line['quantity'], 'name' => $product['name'],
                    'type' => $product['type'], 'parentId' => $product['parentId'] ?? null,
                    'stockStatus' => $product['availability']['stockStatus'],
                    'presentationDatabaseId' => $product['presentationDatabaseId'],
                    'resolvedLanguage' => $product['resolvedLanguage'], 'fallbackUsed' => $product['fallbackUsed'],
                ];
            }
            // Re-read approval after product validation; never persist from a stale session flag.
            $application = $this->approved($customerId);
            if (is_wp_error($application)) {
                return $application;
            }
            $user = get_userdata($customerId);
            if (! $user instanceof \WP_User || ! is_string($user->user_email)) {
                return $this->error('wholesale_record_invalid', 503);
            }
            $company = [];
            foreach (['company', 'contactName', 'phone', 'website', 'taxId'] as $field) {
                $value = $application['business'][$field] ?? '';
                if (! is_string($value)) {
                    return $this->error('wholesale_record_invalid', 503);
                }
                $company[$field] = $value;
            }
            $company['email'] = $user->user_email;
            $record = $this->records->create($customerId, [
                'schemaVersion' => 1, 'customerId' => $customerId, 'status' => 'submitted',
                'company' => $company, 'lines' => $lines, 'language' => $body['language'],
                'supportRequest' => $body['supportRequest'], 'submittedAt' => gmdate('c'),
                'keyHash' => $keyHash, 'requestHash' => $requestHash,
            ]);
            return is_wp_error($record) ? $record : $this->view($record);
        });
    }

    public function owned(int $id, int $customerId): array|\WP_Error
    {
        $permission = $this->approved($customerId);
        if (is_wp_error($permission)) {
            return $permission;
        }
        $record = $this->records->owned($id, $customerId);
        return $record === null ? $this->error('wholesale_enquiry_not_found', 404)
            : (is_wp_error($record) ? $record : $this->view($record));
    }

    public function page(int $customerId, int $page): array|\WP_Error
    {
        $permission = $this->approved($customerId);
        if (is_wp_error($permission)) {
            return $permission;
        }
        $result = $this->records->page($customerId, $page);
        if (is_wp_error($result)) {
            return $result;
        }
        $result['enquiries'] = array_map([$this, 'view'], $result['enquiries']);
        return ['schemaVersion' => 1] + $result;
    }

    private function approved(int $customerId): array|\WP_Error
    {
        if ($customerId < 1) {
            return $this->error('wholesale_login_required', 401);
        }
        $application = $this->applications->get($customerId);
        return is_wp_error($application) ? $application : ($application['status'] === 'approved'
            ? $application : $this->error('wholesale_approval_required', 403));
    }

    private function normalize(mixed $input): array|\WP_Error
    {
        if (! is_array($input) || $input === [] || array_is_list($input)
            || array_diff(array_keys($input), ['lines', 'language', 'supportRequest'])
            || ! is_array($input['lines'] ?? null) || ! array_is_list($input['lines'])
            || count($input['lines']) < 1 || count($input['lines']) > 200
        ) {
            return $this->error('wholesale_invalid_enquiry', 400);
        }
        $language = $input['language'] ?? 'uk';
        $support = $input['supportRequest'] ?? '';
        if (! in_array($language, ['uk', 'ru'], true) || ! is_string($support) || strlen($support) > 2000) {
            return $this->error('wholesale_invalid_enquiry', 400);
        }
        $lines = [];
        $seen = [];
        foreach ($input['lines'] as $line) {
            if (! is_array($line) || array_diff(array_keys($line), ['productId', 'sku', 'quantity'])
                || ! is_int($line['productId'] ?? null) || $line['productId'] < 1
                || ! is_int($line['quantity'] ?? null) || $line['quantity'] < 10 || $line['quantity'] > 2147483647
                || ! is_string($line['sku'] ?? null) || $line['sku'] === '' || strlen($line['sku']) > 200
                || isset($seen[$line['productId']])
            ) {
                return $this->error('wholesale_invalid_enquiry_line', 400);
            }
            $seen[$line['productId']] = true;
            $lines[] = ['productId' => $line['productId'], 'sku' => $line['sku'], 'quantity' => $line['quantity']];
        }
        usort($lines, static fn (array $a, array $b): int => $a['productId'] <=> $b['productId']);
        return ['lines' => $lines, 'language' => $language, 'supportRequest' => sanitize_textarea_field($support)];
    }

    private function view(array $record): array
    {
        $this->notifications?->enquiry($record);
        return array_intersect_key($record, array_flip([
            'id', 'schemaVersion', 'status', 'company', 'lines', 'language', 'supportRequest', 'submittedAt',
        ]));
    }

    private function error(string $code, int $status): \WP_Error
    {
        return new \WP_Error($code, $code, ['status' => $status]);
    }
}
