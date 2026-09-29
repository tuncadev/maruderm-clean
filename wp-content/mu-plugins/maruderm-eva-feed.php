<?php
/** Plugin Name: Maruderm EVA XML Feed */
if (! defined('ABSPATH')) { exit; }

foreach (['settings', 'source', 'catalog', 'storage', 'generator', 'endpoint', 'admin'] as $module) {
    require_once __DIR__ . '/maruderm-eva-feed/class-' . $module . '.php';
}
unset($module);

$settings = new \Maruderm\Eva\Settings();
$storage = new \Maruderm\Eva\Storage();
$generator = new \Maruderm\Eva\Generator($storage, new \Maruderm\Eva\Source());
add_filter('cron_schedules', [$settings, 'intervals']);
add_action(\Maruderm\Eva\Settings::MANUAL_HOOK, [$generator, 'run']);
add_action(\Maruderm\Eva\Settings::AUTO_HOOK, [$generator, 'run']);
add_action('init', [new \Maruderm\Eva\Endpoint($settings, $storage), 'serve'], -1100);
(new \Maruderm\Eva\Admin($settings, $generator))->register();
if (defined('WP_CLI') && WP_CLI) {
    \WP_CLI::add_command('eva-feed generate', [$generator, 'cli']);
}
unset($settings, $storage, $generator);
