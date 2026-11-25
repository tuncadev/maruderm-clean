<?php

namespace Maruderm\Analytics;

use DateTimeImmutable;
use Throwable;
use WC_Order;

/** Cohorts are website orders placed in the selected Kyiv dates, scored by their current Woo status. */
final class AnalyticsOrderReport
{
    private const PAGE_SIZE = 150;
    private const MAX_ORDERS = 6000;
    private const WEBSITE_ORIGINS = ['checkout', 'store-api'];
    private const SOCIAL_META = '_maruderm_analytics_social_source';
    private const IDENTITY_META = '_maruderm_analytics_checkout_identity';

    /** Result contains only fixed cohort names, platform slugs and aggregate counts. */
    public function get(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if (!function_exists('wc_get_orders') || $from > $to || $from->diff($to)->days >= 366) {
            return ['state' => 'unavailable'];
        }
        $dates = $from->setTime(0, 0)->getTimestamp() . '...' . ($to->setTime(0, 0)->modify('+1 day')->getTimestamp() - 1);
        $counts = ['orders' => 0, 'completed' => 0];
        $buyers = ['guest' => $counts, 'accountLinked' => $counts, 'signedIn' => $counts, 'unknown' => $counts];
        $identityRecorded = false;
        $socials = [];
        $attribution = ['attributedOrders' => 0, 'unattributedOrders' => 0];

        try {
            $statuses = array_diff(array_keys(wc_get_order_statuses()), ['wc-checkout-draft', 'wc-auto-draft', 'wc-trash']);
            for ($page = 1; ; $page++) {
                $result = wc_get_orders([
                    'type' => 'shop_order',
                    'status' => $statuses,
                    'date_created' => $dates,
                    'orderby' => 'ID',
                    'order' => 'ASC',
                    'limit' => self::PAGE_SIZE,
                    'paged' => $page,
                    'paginate' => true,
                ]);
                if (!is_object($result) || !is_array($result->orders ?? null)
                    || !is_numeric($result->total ?? null) || (int) $result->total > self::MAX_ORDERS
                    || !is_numeric($result->max_num_pages ?? null)
                    || (int) $result->max_num_pages > (int) ceil(self::MAX_ORDERS / self::PAGE_SIZE)) {
                    // Never present a truncated or failed query as complete.
                    return ['state' => 'unavailable'];
                }

                foreach ($result->orders as $order) {
                    if (!$order instanceof WC_Order || !in_array($order->get_created_via('edit'), self::WEBSITE_ORIGINS, true)
                        || !in_array('wc-' . $order->get_status('edit'), $statuses, true)) {
                        continue;
                    }
                    $completed = $order->get_status('edit') === 'completed';
                    $customer = $order->get_customer_id('edit');
                    $identity = $order->get_meta(self::IDENTITY_META, true, 'edit');
                    $signedIn = $identity === 'signed_in';
                    $cohort = match (true) {
                        (is_int($customer) || (is_string($customer) && ctype_digit($customer))) && (int) $customer > 0 => 'accountLinked',
                        ($customer === 0 || $customer === '0') && !$signedIn => 'guest',
                        default => 'unknown',
                    };
                    self::increment($buyers[$cohort], $completed);
                    if (($signedIn && $cohort === 'accountLinked') || $identity === 'guest') {
                        $identityRecorded = true;
                    }
                    if ($signedIn && $cohort === 'accountLinked') {
                        self::increment($buyers['signedIn'], $completed);
                    }

                    $platform = self::platform($order);
                    if ($platform === null) {
                        $attribution['unattributedOrders']++;
                        continue;
                    }
                    $attribution['attributedOrders']++;
                    $socials[$platform] ??= ['site' => $platform] + $counts;
                    self::increment($socials[$platform], $completed);
                }

                if ($page >= (int) $result->max_num_pages) {
                    break;
                }
            }
        } catch (Throwable) {
            return ['state' => 'unavailable'];
        }

        if (!$identityRecorded) {
            unset($buyers['signedIn']);
        }
        ksort($socials);
        return ['state' => 'available', 'buyers' => $buyers, 'socials' => array_values($socials), 'attribution' => $attribution];
    }

    private static function platform(WC_Order $order): ?string
    {
        $recorded = $order->get_meta(self::SOCIAL_META, true, 'edit');
        if (is_string($recorded) && preg_match('/^[a-z_]+$/D', $recorded) === 1
            && ($platform = AnalyticsSocialSource::normalize($recorded)) !== null) {
            return $platform;
        }

        $source = $order->get_meta('_wc_order_attribution_utm_source', true, 'edit');
        if (is_string($source) && !in_array(strtolower(trim($source)), ['', '(none)', '(not set)', 'unknown'], true)) {
            // A named non-social campaign stays non-social, even if it has a social referrer.
            $source = trim($source);

            return preg_match('/^[a-z0-9_.-]+$/iD', $source) === 1 ? AnalyticsSocialSource::normalize($source) : null;
        }

        $referrer = $order->get_meta('_wc_order_attribution_referrer', true, 'edit');

        if (!is_string($referrer)) {
            return null;
        }
        $url = parse_url(trim($referrer));
        if (is_array($url) && in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true) && isset($url['host'])) {
            $referrer = $url['host'];
        }

        return preg_match('/^[a-z0-9.-]+[.][a-z0-9-]+[.]?$/iD', $referrer) === 1
            ? AnalyticsSocialSource::normalize(rtrim($referrer, '.'))
            : null;
    }

    private static function increment(array &$counts, bool $completed): void
    {
        $counts['orders']++;
        if ($completed) {
            $counts['completed']++;
        }
    }
}
