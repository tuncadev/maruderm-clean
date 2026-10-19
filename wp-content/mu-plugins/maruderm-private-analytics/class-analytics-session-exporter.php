<?php

namespace Maruderm\Analytics;

/**
 * Exports the session journey list as XLSX using the dashboard's current filter.
 */
final class AnalyticsSessionExporter
{
    public const ACTION = 'maruderm_analytics_export_sessions';
    private const BATCH_SIZE = 1000;

    public function __construct(private readonly AnalyticsRepository $repository)
    {
    }

    public static function url(AnalyticsSessionFilter $filter): string
    {
        return wp_nonce_url(
            add_query_arg(['action' => self::ACTION] + $filter->queryArgs(), admin_url('admin-post.php')),
            self::ACTION
        );
    }

    public function export(): void
    {
        if (! AnalyticsAccess::canExport()) {
            wp_die(esc_html__('You do not have permission to perform this action.', 'maruderm-analytics'));
        }

        check_admin_referer(self::ACTION);
        $filter = AnalyticsSessionFilter::fromRequest(wp_unslash($_GET), 30);
        $filename = sprintf('maruderm-sessions-%s-%s%s.xlsx', $filter->from, $filter->to, $filter->source !== '' ? '-' . $filter->source : '');

        try {
            $workbook = new AnalyticsXlsxWriter(
                __('Sessions', 'maruderm-analytics'),
                [__('Session', 'maruderm-analytics'), __('Type', 'maruderm-analytics'), __('Started (UTC)', 'maruderm-analytics'), __('Last activity (UTC)', 'maruderm-analytics'), __('Source', 'maruderm-analytics'), __('Referrer host', 'maruderm-analytics'), __('Page Title', 'maruderm-analytics'), __('Entry', 'maruderm-analytics'), __('Exit', 'maruderm-analytics'), __('Pages', 'maruderm-analytics'), __('Actions', 'maruderm-analytics')],
                [14, 12, 20, 20, 12, 30, 45, 40, 40, 8, 9]
            );

            for ($offset = 0; ($sessions = $this->repository->sessions($filter, self::BATCH_SIZE, $offset)) !== []; $offset += self::BATCH_SIZE) {
                foreach ($sessions as $session) {
                    $host = (string) $session['referrer_host'];
                    $workbook->addRow([
                        substr((string) $session['session_hash'], 0, 10),
                        (int) $session['logged_in'] === 1 ? __('Logged in', 'maruderm-analytics') : __('Anonymous', 'maruderm-analytics'),
                        (string) $session['started_at'],
                        (string) $session['ended_at'],
                        AnalyticsTrafficSource::label(AnalyticsTrafficSource::classify($host)),
                        $host,
                        AnalyticsEntryPage::title((string) $session['entry_path']),
                        (string) $session['entry_path'],
                        (string) $session['exit_path'],
                        (int) $session['pages'],
                        (int) $session['actions'],
                    ]);
                }
            }

            $workbook->send($filename);
        } catch (\RuntimeException $exception) {
            wp_die(esc_html($exception->getMessage()));
        }

        exit;
    }
}
