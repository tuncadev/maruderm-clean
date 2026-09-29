<?php
namespace Maruderm\Eva;
if (! defined('ABSPATH')) { exit; }

final class Generator
{
    public function __construct(private Storage $storage, private Source $source) {}

    public function queue(): void
    {
        if (wp_next_scheduled(Settings::MANUAL_HOOK)) { return; }
        $result = wp_schedule_single_event(time(), Settings::MANUAL_HOOK, [], true);
        if (is_wp_error($result) || ! $result) { throw new \RuntimeException('Cannot queue EVA XML generation.'); }
        update_option(Settings::STATUS, ['state' => 'queued', 'queued_at' => time()], false);
        spawn_cron();
    }

    public function cli(): void
    {
        $status = $this->run();
        if ($status['state'] !== 'success') { \WP_CLI::error($status['error'] ?? 'Generation already running.'); return; }
        \WP_CLI::success(sprintf('EVA XML: %d offers, %d available units.',
            $status['report']['exported'], $status['report']['stock_units']));
    }

    public function run(): array
    {
        $lock = false;
        $old = get_option(Settings::STATUS, []);
        $old = is_array($old) ? $old : [];
        try {
            $lock = fopen($this->storage->path('generation.lock', true), 'c');
            if ($lock === false) { throw new \RuntimeException('Cannot open EVA generation lock.'); }
            if (! flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return ['state' => 'running']; }
            chmod($this->storage->path('generation.lock'), 0600);
            update_option(Settings::STATUS, ['state' => 'running', 'started_at' => time()], false);
            wp_raise_memory_limit('admin');
            if (is_callable('set_time_limit')) { set_time_limit(300); }
            $source = $this->source->collect();
            $catalog = new Catalog();
            $built = $catalog->build($source, $this->storage->read());
            $xml = $catalog->xml($built);
            $this->storage->write($xml);
            $status = ['state' => 'success', 'last_success_at' => time(), 'error' => '', 'report' => $built['report']];
        } catch (\Throwable $error) {
            $status = array_merge($old, ['state' => 'failed', 'finished_at' => time(), 'error' => $error->getMessage()]);
        } finally {
            if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
        }
        update_option(Settings::STATUS, $status, false);
        return $status;
    }
}
