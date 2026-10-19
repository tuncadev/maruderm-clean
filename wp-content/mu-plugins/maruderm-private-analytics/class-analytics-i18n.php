<?php

namespace Maruderm\Analytics;

defined('ABSPATH') || exit;

/** Plugin-scoped Turkish: never changes the language of WordPress or WooCommerce. */
final class AnalyticsI18n
{
    private array $turkish;

    public function __construct()
    {
        $this->turkish = require __DIR__ . '/languages/tr.php';
    }

    public function boot(): void
    {
        add_filter('gettext_maruderm-analytics', [$this, 'translate'], 10, 3);
    }

    public function translate(string $translation, string $text, string $domain): string
    {
        $user = wp_get_current_user();
        $isTurkish = in_array('yonetici', $user->roles, true)
            || str_starts_with(get_user_locale($user), 'tr');

        return $isTurkish ? ($this->turkish[$text] ?? $translation) : $translation;
    }

    public static function checkoutStep(string $step): string
    {
        return match ($step) {
            'contact' => __('Contact information', 'maruderm-analytics'),
            'delivery' => __('Delivery', 'maruderm-analytics'),
            'payment' => __('Payment', 'maruderm-analytics'),
            'confirmation' => __('Confirmation', 'maruderm-analytics'),
            default => $step,
        };
    }
}
