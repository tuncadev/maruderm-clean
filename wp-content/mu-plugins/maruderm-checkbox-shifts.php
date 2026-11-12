<?php
/** Plugin Name: Maruderm Checkbox daily shift opening */
if (! defined('ABSPATH')) { exit; }

require_once __DIR__ . '/maruderm-checkbox-shifts/class-config.php';
require_once __DIR__ . '/maruderm-checkbox-shifts/class-client.php';
require_once __DIR__ . '/maruderm-checkbox-shifts/class-opener.php';
require_once __DIR__ . '/maruderm-checkbox-shifts/class-monitor.php';
require_once __DIR__ . '/maruderm-checkbox-shifts/class-admin.php';

// Owner scope 2026-11-12: administrator-editable Kyiv opening time, default 00:30.
// Checkbox still owns automatic closing. Schedule edits start on the following calendar day.
// Only an explicitly installed server cron invoking this command may run it; never trigger from web traffic.
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('checkbox-shifts run', function (array $args, array $assoc): void {
        $config = new Maruderm_Checkbox_Shift_Config();
        $opener = new Maruderm_Checkbox_Shift_Opener($config, new Maruderm_Checkbox_Shift_Client($config));
        $result = $opener->run(isset($assoc['dry-run']));
        if (! isset($assoc['dry-run'])) { Maruderm_Checkbox_Shift_Monitor::record($result); }
        WP_CLI::line(wp_json_encode($result, JSON_UNESCAPED_SLASHES));
        if ($result['status'] === 'error') { WP_CLI::halt(1); }
    });
}

if (is_admin()) { (new Maruderm_Checkbox_Shift_Admin())->register(); }
