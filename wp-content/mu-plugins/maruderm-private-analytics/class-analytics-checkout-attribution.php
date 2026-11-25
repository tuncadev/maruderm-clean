<?php

namespace Maruderm\Analytics;

use Throwable;
use WC_Order;
use WP_REST_Request;

final class AnalyticsCheckoutAttribution
{
    public const SOURCE_META = '_maruderm_analytics_social_source';
    public const IDENTITY_META = '_maruderm_analytics_checkout_identity';
    private const CHECKOUT_HEADER = 'x-maruderm-retail-checkout';
    private const SESSION_HEADER = 'x-maruderm-analytics-session';

    public function __construct(private readonly AnalyticsRepository $repository) {}

    public function capture(WC_Order $order, WP_REST_Request $request): void
    {
        if ($request->get_method() !== 'POST' || rtrim($request->get_route(), '/') !== '/wc/store/v1/checkout'
            || $request->get_header(self::CHECKOUT_HEADER) !== '1') {
            return;
        }

        try {
            // This is the authenticated Store API request, not a guess from an order linked to an account later.
            $order->update_meta_data(self::IDENTITY_META, get_current_user_id() > 0 ? 'signed_in' : 'guest');

            // The Next server provides this only with analytics consent. The identifier is never stored on the order.
            $session = (string) $request->get_header(self::SESSION_HEADER);
            $source = $this->repository->checkoutSocialSource($session);
            if ($source !== null) {
                $order->update_meta_data(self::SOURCE_META, $source);
            } else {
                // A draft retried after withdrawal, expiry, or a changed session must not retain an earlier attribution.
                $order->delete_meta_data(self::SOURCE_META);
            }
        } catch (Throwable) {
            // Analytics errors never prevent checkout or change payment behavior.
        }
    }
}
