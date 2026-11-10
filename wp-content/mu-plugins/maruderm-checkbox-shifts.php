<?php
/** Plugin Name: Maruderm Checkbox daily shift opening */
if (! defined('ABSPATH')) { exit; }

require_once __DIR__ . '/maruderm-checkbox-shifts/class-config.php';
require_once __DIR__ . '/maruderm-checkbox-shifts/class-client.php';
require_once __DIR__ . '/maruderm-checkbox-shifts/class-opener.php';

// Owner scope 2026-11-02: open daily at 00:30 Europe/Kyiv. Checkbox already owns automatic closing.
// Only an explicitly installed server cron invoking this command may run it; never trigger from web traffic.
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('checkbox-shifts run', function (array $args, array $assoc): void {
        $config = new Maruderm_Checkbox_Shift_Config();
        $opener = new Maruderm_Checkbox_Shift_Opener($config, new Maruderm_Checkbox_Shift_Client($config));
        $result = $opener->run(isset($assoc['dry-run']));
        WP_CLI::line(wp_json_encode($result, JSON_UNESCAPED_SLASHES));
        if ($result['status'] === 'error') { WP_CLI::halt(1); }
    });
}
