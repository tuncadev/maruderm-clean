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
        if (! current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to perform this action.'));
        }

        check_admin_referer(self::ACTION);
        $filter = AnalyticsSessionFilter::fromRequest(wp_unslash($_GET), 30);
        $filename = sprintf('maruderm-sessions-%s-%s%s.xlsx', $filter->from, $filter->to, $filter->source !== '' ? '-' . $filter->source : '');

        try {
            $workbook = new AnalyticsXlsxWriter(
                'Sessions',
                ['Session', 'Type', 'Started (UTC)', 'Last activity (UTC)', 'Source', 'Referrer host', 'Entry', 'Exit', 'Pages', 'Actions'],
                [14, 12, 20, 20, 12, 30, 40, 40, 8, 9]
            );

            for ($offset = 0; ($sessions = $this->repository->sessions($filter, self::BATCH_SIZE, $offset)) !== []; $offset += self::BATCH_SIZE) {
                foreach ($sessions as $session) {
                    $host = (string) $session['referrer_host'];
                    $workbook->addRow([
                        substr((string) $session['session_hash'], 0, 10),
                        (int) $session['logged_in'] === 1 ? 'Logged in' : 'Anonymous',
                        (string) $session['started_at'],
                        (string) $session['ended_at'],
                        AnalyticsTrafficSource::label(AnalyticsTrafficSource::classify($host)),
                        $host,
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
