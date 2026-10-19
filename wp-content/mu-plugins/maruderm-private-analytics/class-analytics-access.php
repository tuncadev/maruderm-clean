<?php

namespace Maruderm\Analytics;

defined('ABSPATH') || exit;

final class AnalyticsAccess
{
    public const VIEW = 'maruderm_view_analytics';
    public const EXPORT = 'maruderm_export_analytics';

    public static function canView(): bool
    {
        return current_user_can('manage_woocommerce') || current_user_can(self::VIEW);
    }

    public static function canExport(): bool
    {
        return current_user_can('manage_woocommerce') || current_user_can(self::EXPORT);
    }

    public static function menuCapability(): string
    {
        return current_user_can('manage_woocommerce') ? 'manage_woocommerce' : self::VIEW;
    }
}
