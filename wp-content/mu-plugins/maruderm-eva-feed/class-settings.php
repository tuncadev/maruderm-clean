<?php
namespace Maruderm\Eva;
if (! defined('ABSPATH')) { exit; }

final class Settings
{
    public const OPTION = 'maruderm_eva_feed_settings';
    public const STATUS = 'maruderm_eva_feed_status';
    public const MANUAL_HOOK = 'maruderm_eva_feed_manual';
    public const AUTO_HOOK = 'maruderm_eva_feed_refresh';

    public function get(): array
    {
        $saved = get_option(self::OPTION, []);
        return array_merge(['enabled' => false, 'automatic' => false, 'max_age_hours' => 24], is_array($saved) ? $saved : []);
    }

    public function save(array $input): void
    {
        $settings = ['enabled' => ! empty($input['enabled']), 'automatic' => ! empty($input['automatic']),
            'max_age_hours' => max(1, min(48, (int) ($input['max_age_hours'] ?? 24)))];
        $settings['automatic'] = $settings['enabled'] && $settings['automatic'];
        update_option(self::OPTION, $settings, false);
        $this->schedule();
    }

    public function schedule(): void
    {
        $settings = $this->get();
        if (! $settings['enabled'] || ! $settings['automatic']) {
            wp_clear_scheduled_hook(self::AUTO_HOOK);
        } elseif (! wp_next_scheduled(self::AUTO_HOOK)) {
            $result = wp_schedule_event(time() + 60, 'maruderm_eva_quarter_hour', self::AUTO_HOOK, [], true);
            if (is_wp_error($result) || ! $result) { throw new \RuntimeException('Cannot schedule EVA refresh.'); }
        }
    }

    public function intervals(array $schedules): array
    {
        $schedules['maruderm_eva_quarter_hour'] = ['interval' => 900, 'display' => 'EVA XML every 15 minutes'];
        return $schedules;
    }

    public function url(): string { return home_url('/eva-feed/products.xml', 'https'); }
}
