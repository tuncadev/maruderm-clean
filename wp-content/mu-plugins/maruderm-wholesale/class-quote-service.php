<?php

namespace Maruderm\Wholesale;

defined('ABSPATH') || exit;

final class QuoteService
{
    public function __construct(
        private EnquiryRepository $enquiries,
        private QuoteRepository $quotes,
        private ApplicationStore $applications,
        private AccessPolicy $access,
        private UserLock $lock,
        private ?Notifications $notifications = null
    ) {}

    public function staffPage(int $page): array|\WP_Error
    {
        return $this->access->reviewer() ? $this->enquiries->staffPage($page) : $this->error('wholesale_staff_required', 403);
    }

    public function staffRead(int $id): array|\WP_Error
    {
        if (! $this->access->reviewer()) {
            return $this->error('wholesale_staff_required', 403);
        }
        $enquiry = $this->enquiries->staffRead($id);
        if (is_wp_error($enquiry) || $enquiry === null) {
            return $enquiry ?? $this->error('wholesale_enquiry_not_found', 404);
        }
        $quote = $this->quotes->read($enquiry);
        if (! is_wp_error($quote)) {
            $this->notifications?->quote($quote, $enquiry);
        }
        return is_wp_error($quote) ? $quote : ['enquiry' => $enquiry, 'quote' => $quote];
    }

    public function change(int $id, int $expectedVersion, string $action, mixed $input): array|\WP_Error
    {
        $initial = $this->staffRead($id);
        if (is_wp_error($initial)) {
            return $initial;
        }
        return $this->lock->run($initial['enquiry']['customerId'], function () use ($id, $expectedVersion, $action, $input): array|\WP_Error {
            // Fresh permission, enquiry and revision under the same customer lock as approval changes.
            $state = $this->staffRead($id);
            if (is_wp_error($state)) {
                return $state;
            }
            $record = $state['quote'];
            $versions = $record['versions'];
            $current = $versions === [] ? null : $versions[count($versions) - 1];
            if ($expectedVersion < 0 || $expectedVersion !== count($versions)) {
                return $this->error('wholesale_quote_conflict', 409);
            }
            if ($action === 'save') {
                $fields = $this->normalize($input, $state['enquiry']);
                if (is_wp_error($fields)) {
                    return $fields;
                }
                $next = ['status' => 'draft'] + $fields;
            } elseif ($action === 'send' && $current !== null && $current['status'] === 'draft') {
                // Sending is explicit and publishes only the already saved draft, never form edits.
                $application = $this->applications->get($state['enquiry']['customerId']);
                if (is_wp_error($application)) {
                    return $application;
                }
                if ($application['status'] !== 'approved') {
                    return $this->error('wholesale_approval_required', 403);
                }
                $next = array_replace($current, ['status' => 'sent']);
            } else {
                return $this->error('wholesale_invalid_quote_action', 400);
            }
            if (! $this->access->reviewer()) {
                return $this->error('wholesale_staff_required', 403);
            }
            $record['versions'][] = array_replace($next, [
                'version' => count($versions) + 1, 'recordedAt' => gmdate('c'), 'staffId' => get_current_user_id(),
            ]);
            $saved = $this->quotes->save($record, $state['enquiry']);
            if (! is_wp_error($saved)) {
                $this->notifications?->quote($saved, $state['enquiry']);
            }
            return $saved;
        });
    }

    public function customer(int $enquiryId): array|\WP_Error
    {
        $permission = $this->access->approved();
        if (is_wp_error($permission)) {
            return $permission;
        }
        $enquiry = $this->enquiries->owned($enquiryId, get_current_user_id());
        if (is_wp_error($enquiry) || $enquiry === null) {
            return $enquiry ?? $this->error('wholesale_enquiry_not_found', 404);
        }
        $quote = $this->quotes->read($enquiry);
        if (is_wp_error($quote)) {
            return $quote;
        }
        $sent = [];
        foreach ($quote['versions'] as $version) {
            if ($version['status'] !== 'sent') {
                continue;
            }
            // Deliberate allowlist: draft values, internal notes and staff identity never escape.
            $sent[] = array_intersect_key($version, array_flip([
                'version', 'status', 'lines', 'currency', 'terms', 'customerNote', 'validUntil', 'recordedAt',
            ]));
        }
        return ['schemaVersion' => 1, 'enquiryId' => $enquiryId, 'quotes' => $sent];
    }

    private function normalize(mixed $input, array $enquiry): array|\WP_Error
    {
        $fields = ['lines', 'currency', 'terms', 'customerNote', 'internalNote', 'validUntil'];
        if (! is_array($input) || array_diff(array_keys($input), $fields)
            || array_diff($fields, array_keys($input)) || ! is_array($input['lines'])
            || ! array_is_list($input['lines']) || count($input['lines']) !== count($enquiry['lines'])
            || ! is_string($input['currency']) || ! preg_match('/^[A-Z]{3}$/D', $input['currency'])
        ) {
            return $this->error('wholesale_invalid_quote', 400);
        }
        foreach (['terms', 'customerNote', 'internalNote', 'validUntil'] as $key) {
            if (! is_string($input[$key]) || strlen($input[$key]) > ($key === 'validUntil' ? 10 : 5000)) {
                return $this->error('wholesale_invalid_quote', 400);
            }
            $input[$key] = sanitize_textarea_field($input[$key]);
        }
        if ($input['validUntil'] !== '') {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $input['validUntil']);
            if (! $date || $date->format('Y-m-d') !== $input['validUntil']) {
                return $this->error('wholesale_invalid_quote', 400);
            }
        }
        $lines = [];
        foreach ($enquiry['lines'] as $index => $source) {
            $line = $input['lines'][$index];
            if (! is_array($line) || array_diff(array_keys($line), ['productId', 'unitPrice'])
                || ($line['productId'] ?? null) !== $source['productId']
                || ! is_string($line['unitPrice'] ?? null)
                || ! preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\.[0-9]{1,2})?$/D', $line['unitPrice'])
            ) {
                return $this->error('wholesale_invalid_quote', 400);
            }
            $parts = explode('.', $line['unitPrice']);
            $lines[] = ['productId' => $source['productId'], 'sku' => $source['sku'],
                'name' => $source['name'], 'quantity' => $source['quantity'],
                'unitPrice' => $parts[0] . '.' . str_pad($parts[1] ?? '', 2, '0')];
        }
        return array_replace($input, ['lines' => $lines]);
    }

    private function error(string $code, int $status): \WP_Error
    {
        return new \WP_Error($code, $code, ['status' => $status]);
    }
}
