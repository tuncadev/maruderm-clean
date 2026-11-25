<?php

namespace Maruderm\Analytics;

final class AnalyticsAdminPage
{
    private const SESSIONS_PER_PAGE = 100;

    public function __construct(
        private readonly AnalyticsRepository $repository,
        private readonly AnalyticsExclusionPolicy $exclusionPolicy
    ) {
    }

    public function register(): void
    {
        add_menu_page(
            __('Maruderm Analytics', 'maruderm-analytics'),
            __('Analytics', 'maruderm-analytics'),
            AnalyticsAccess::menuCapability(),
            'maruderm-analytics',
            [$this, 'render'],
            'dashicons-chart-area',
            56
        );
    }

    public function render(): void
    {
        if (! AnalyticsAccess::canView()) {
            wp_die(esc_html__('You do not have permission to access this page.', 'maruderm-analytics'));
        }

        $days = isset($_GET['days']) ? absint($_GET['days']) : 30;
        $days = in_array($days, [7, 30, 90], true) ? $days : 30;
        $report = $this->repository->report($days);
        $selectedSession = isset($_GET['journey']) ? sanitize_text_field(wp_unslash($_GET['journey'])) : '';
        $journey = $selectedSession !== '' ? $this->repository->journey($selectedSession, AnalyticsSessionFilter::RETENTION_DAYS) : [];
        $sessionFilter = AnalyticsSessionFilter::fromRequest(wp_unslash($_GET), $days);
        ?>
        <div class="wrap maruderm-analytics">
            <h1><?php esc_html_e('Maruderm Analytics', 'maruderm-analytics'); ?></h1>
            <p><?php esc_html_e('Aggregated statistics without names, email addresses, account IDs, IP addresses, or fingerprints. Raw events are retained for 90 days.', 'maruderm-analytics'); ?></p>
            <?php if (isset($_GET['settings-updated'])) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Tracking exclusions saved.', 'maruderm-analytics'); ?></p></div>
            <?php endif; ?>
            <?php if (current_user_can('manage_woocommerce')) : ?>
                <?php $this->renderExclusions(); ?>
            <?php endif; ?>
            <nav class="nav-tab-wrapper">
                <?php foreach ([7, 30, 90] as $period) : ?>
                    <a class="nav-tab <?php echo $days === $period ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url(admin_url('admin.php?page=maruderm-analytics&days=' . $period)); ?>"><?php echo esc_html(sprintf(__('%d days', 'maruderm-analytics'), $period)); ?></a>
                <?php endforeach; ?>
            </nav>
            <div class="maruderm-analytics__cards">
                <?php
                $cards = [
                    __('Sessions', 'maruderm-analytics') => $report['sessions'],
                    __('Page views', 'maruderm-analytics') => $report['page_views'],
                    __('Engaged sessions', 'maruderm-analytics') => $report['engaged_sessions'],
                    __('Bounce rate', 'maruderm-analytics') => $report['bounce_rate'] . '%',
                    __('Product views', 'maruderm-analytics') => $report['product_views'],
                    __('Added to cart', 'maruderm-analytics') => $report['add_to_cart'],
                    __('Checkout starts', 'maruderm-analytics') => $report['checkout_started'],
                    __('Completed checkouts', 'maruderm-analytics') => $report['checkout_completed'],
                ];
                foreach ($cards as $label => $value) :
                    ?>
                    <article><span><?php echo esc_html($label); ?></span><strong><?php echo esc_html((string) $value); ?></strong></article>
                <?php endforeach; ?>
            </div>
            <div class="maruderm-analytics__grid">
                <?php $this->renderTable(__('Most viewed products', 'maruderm-analytics'), $report['top_products'], __('Product', 'maruderm-analytics')); ?>
                <?php $this->renderTable(__('Most viewed categories', 'maruderm-analytics'), $report['top_categories'], __('Category', 'maruderm-analytics')); ?>
                <?php $this->renderTable(__('Most viewed pages', 'maruderm-analytics'), $report['top_pages'], __('Path', 'maruderm-analytics')); ?>
                <?php $this->renderTable(__('Checkout funnel', 'maruderm-analytics'), array_map(static fn (array $row): array => ['label' => AnalyticsI18n::checkoutStep((string) $row['label']), 'total' => $row['total']], $report['checkout_steps']), __('Step', 'maruderm-analytics')); ?>
                <?php $this->renderTable(__('Scroll depth', 'maruderm-analytics'), $report['scroll_depth'], __('Percentage', 'maruderm-analytics'), '%'); ?>
                <?php $this->renderTable(__('Session type', 'maruderm-analytics'), array_map(static fn (array $row): array => ['label' => (int) $row['label'] === 1 ? __('Logged in', 'maruderm-analytics') : __('Anonymous', 'maruderm-analytics'), 'total' => $row['total']], $report['login_split']), __('Type', 'maruderm-analytics')); ?>
            </div>
            <?php $this->renderUtmCampaigns($report['utm_campaigns']); ?>
            <?php $this->renderSessions($sessionFilter, $days); ?>
            <?php if ($selectedSession !== '') : ?>
                <?php $this->renderJourney($selectedSession, $journey, $days, $sessionFilter); ?>
            <?php endif; ?>
        </div>
        <style>
            #results,#sessions{scroll-margin-top:64px}
            #results{overflow-x:auto}#results table{min-width:1000px}#results td:nth-child(5),#results td:nth-child(6),#results td:nth-child(7){overflow-wrap:anywhere;min-width:120px;max-width:260px}
            .maruderm-analytics__cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:14px;margin:22px 0}.maruderm-analytics__cards article,.maruderm-analytics__panel{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:18px}.maruderm-analytics__cards span{display:block;color:#646970;margin-bottom:8px}.maruderm-analytics__cards strong{font-size:28px}.maruderm-analytics__grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.maruderm-analytics__panel{margin-top:16px}.maruderm-analytics__grid .maruderm-analytics__panel{margin-top:0}.maruderm-analytics__panel h2{margin-top:0}.maruderm-analytics__panel table{width:100%;border-collapse:collapse}.maruderm-analytics__panel th{text-align:left}.maruderm-analytics__panel td{padding:8px;border-top:1px solid #eee}.maruderm-analytics__panel td:last-child{text-align:right;font-weight:600}.maruderm-analytics__journey td:last-child{text-align:left;font-weight:400}.maruderm-analytics__journey-sequence{width:48px;color:#646970}.maruderm-analytics__muted{color:#646970;font-size:12px}.maruderm-analytics__settings{margin:20px 0}.maruderm-analytics__settings-grid{display:grid;grid-template-columns:minmax(260px,1fr) minmax(260px,1fr);gap:24px}.maruderm-analytics__settings textarea{width:100%;min-height:112px}.maruderm-analytics__filters{display:flex;flex-wrap:wrap;align-items:flex-end;gap:10px;margin:12px 0}.maruderm-analytics__filters label{display:flex;flex-direction:column;gap:4px;font-weight:600}.maruderm-analytics__roles{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}@media(max-width:782px){.maruderm-analytics__grid,.maruderm-analytics__settings-grid{grid-template-columns:1fr}.maruderm-analytics__panel{overflow-x:auto}}
        </style>
        <?php
    }

    private function renderUtmCampaigns(array $campaigns): void
    {
        $columns = [
            'utm_source' => __('Source', 'maruderm-analytics'),
            'utm_medium' => __('Medium', 'maruderm-analytics'),
            'utm_campaign' => __('Campaign', 'maruderm-analytics'),
            'utm_id' => __('Campaign ID', 'maruderm-analytics'),
            'utm_content' => __('Ad ID / content', 'maruderm-analytics'),
            'sessions' => __('Sessions', 'maruderm-analytics'),
        ];
        ?>
        <section class="maruderm-analytics__panel" id="utm-campaigns">
            <h2><?php esc_html_e('UTM campaigns', 'maruderm-analytics'); ?></h2>
            <?php if ($campaigns === []) : ?>
                <p><?php esc_html_e('No tagged sessions in this period.', 'maruderm-analytics'); ?></p>
            <?php else : ?>
                <div style="overflow-x:auto">
                    <table>
                        <thead><tr>
                            <?php foreach ($columns as $label) : ?>
                                <th scope="col"><?php echo esc_html($label); ?></th>
                            <?php endforeach; ?>
                        </tr></thead>
                        <tbody>
                            <?php foreach ($campaigns as $campaign) : ?>
                                <tr>
                                    <?php foreach (array_keys($columns) as $field) : ?>
                                        <td><?php echo esc_html((string) ($campaign[$field] !== '' ? $campaign[$field] : '–')); ?></td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    public function saveExclusions(): void
    {
        if (! current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to perform this action.', 'maruderm-analytics'));
        }

        check_admin_referer('maruderm_analytics_save_exclusions');
        $ipInput = isset($_POST['excluded_ips']) ? sanitize_textarea_field(wp_unslash($_POST['excluded_ips'])) : '';
        $roles = isset($_POST['excluded_roles']) && is_array($_POST['excluded_roles'])
            ? array_map('sanitize_key', wp_unslash($_POST['excluded_roles']))
            : [];
        $this->exclusionPolicy->update($this->exclusionPolicy->parseIpInput($ipInput), $roles);

        wp_safe_redirect(admin_url('admin.php?page=maruderm-analytics&settings-updated=1'));
        exit;
    }

    private function renderExclusions(): void
    {
        $excludedIps = $this->exclusionPolicy->excludedIps();
        $excludedRoles = $this->exclusionPolicy->excludedRoles();
        $roles = wp_roles()->roles;
        ?>
        <section class="maruderm-analytics__panel maruderm-analytics__settings">
            <h2><?php esc_html_e('Tracking exclusions', 'maruderm-analytics'); ?></h2>
            <p><?php esc_html_e('Matching visits are rejected before an analytics event is stored. IP addresses are used only for comparison and are never added to event records.', 'maruderm-analytics'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="maruderm_analytics_save_exclusions">
                <?php wp_nonce_field('maruderm_analytics_save_exclusions'); ?>
                <div class="maruderm-analytics__settings-grid">
                    <div>
                        <label for="maruderm-analytics-excluded-ips"><strong><?php esc_html_e('Excluded IP addresses', 'maruderm-analytics'); ?></strong></label>
                        <p class="description"><?php esc_html_e('Enter one exact IPv4 or IPv6 address per line. Current request IP:', 'maruderm-analytics'); ?> <code><?php echo esc_html($this->exclusionPolicy->currentRequestIp() ?: __('Unavailable', 'maruderm-analytics')); ?></code></p>
                        <textarea id="maruderm-analytics-excluded-ips" name="excluded_ips" spellcheck="false"><?php echo esc_textarea(implode("\n", $excludedIps)); ?></textarea>
                    </div>
                    <div>
                        <strong><?php esc_html_e('Excluded user roles', 'maruderm-analytics'); ?></strong>
                        <p class="description"><?php esc_html_e('Logged-in storefront sessions with any selected WordPress role are not tracked.', 'maruderm-analytics'); ?></p>
                        <div class="maruderm-analytics__roles">
                            <?php foreach ($roles as $role => $details) : ?>
                                <label><input type="checkbox" name="excluded_roles[]" value="<?php echo esc_attr($role); ?>" <?php checked(in_array($role, $excludedRoles, true)); ?>> <?php echo esc_html(translate_user_role((string) $details['name'])); ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <?php submit_button(__('Save exclusions', 'maruderm-analytics')); ?>
            </form>
        </section>
        <?php
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function renderTable(string $title, array $rows, string $labelHeading, string $suffix = ''): void
    {
        ?>
        <section class="maruderm-analytics__panel">
            <h2><?php echo esc_html($title); ?></h2>
            <table><thead><tr><th><?php echo esc_html($labelHeading); ?></th><th><?php esc_html_e('Sessions / events', 'maruderm-analytics'); ?></th></tr></thead><tbody>
            <?php if ($rows === []) : ?><tr><td colspan="2"><?php esc_html_e('No data yet', 'maruderm-analytics'); ?></td></tr><?php endif; ?>
            <?php foreach ($rows as $row) : ?><tr><td><?php echo esc_html((string) $row['label'] . $suffix); ?></td><td><?php echo esc_html((string) $row['total']); ?></td></tr><?php endforeach; ?>
            </tbody></table>
        </section>
        <?php
    }

    private function renderSessions(AnalyticsSessionFilter $filter, int $days): void
    {
        $sessions = $this->repository->sessions($filter, self::SESSIONS_PER_PAGE);
        $total = $this->repository->countSessions($filter);
        $journeyArgs = ['page' => 'maruderm-analytics', 'days' => $days] + $filter->queryArgs();
        $today = gmdate('Y-m-d');
        ?>
        <section class="maruderm-analytics__panel" id="results">
            <span id="sessions" aria-hidden="true"></span>
            <h2><?php esc_html_e('Individual session journeys', 'maruderm-analytics'); ?></h2>
            <p class="maruderm-analytics__muted"><?php esc_html_e('The anonymous code is the first 10 characters of a one-way temporary session hash, not a user identifier.', 'maruderm-analytics'); ?></p>
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>#results" class="maruderm-analytics__filters">
                <input type="hidden" name="page" value="maruderm-analytics">
                <input type="hidden" name="days" value="<?php echo esc_attr((string) $days); ?>">
                <label><?php esc_html_e('From (UTC)', 'maruderm-analytics'); ?><input type="date" name="from" value="<?php echo esc_attr($filter->from); ?>" min="<?php echo esc_attr($filter->minDate()); ?>" max="<?php echo esc_attr($today); ?>"></label>
                <label><?php esc_html_e('To (UTC)', 'maruderm-analytics'); ?><input type="date" name="to" value="<?php echo esc_attr($filter->to); ?>" min="<?php echo esc_attr($filter->minDate()); ?>" max="<?php echo esc_attr($today); ?>"></label>
                <label><?php esc_html_e('Source', 'maruderm-analytics'); ?><select name="source">
                    <option value=""><?php esc_html_e('All sources', 'maruderm-analytics'); ?></option>
                    <?php foreach (AnalyticsTrafficSource::options() as $value => $label) : ?>
                        <option value="<?php echo esc_attr($value); ?>" <?php selected($filter->source, $value); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select></label>
                <button type="submit" class="button button-primary"><?php esc_html_e('Apply filter', 'maruderm-analytics'); ?></button>
                <a class="button" href="<?php echo esc_url(add_query_arg(['page' => 'maruderm-analytics', 'days' => $days], admin_url('admin.php')) . '#results'); ?>"><?php esc_html_e('Reset', 'maruderm-analytics'); ?></a>
                <?php if (AnalyticsAccess::canExport()) : ?>
                    <a class="button" href="<?php echo esc_url(AnalyticsSessionExporter::url($filter)); ?>"><?php esc_html_e('Export Excel (.xlsx)', 'maruderm-analytics'); ?></a>
                <?php endif; ?>
            </form>
            <p class="maruderm-analytics__muted">
                <?php echo esc_html(sprintf(__('%d matching sessions.', 'maruderm-analytics'), $total)); ?>
                <?php if ($total > self::SESSIONS_PER_PAGE) : ?>
                    <?php echo esc_html(sprintf(__('Showing the newest %d; the Excel export contains all of them.', 'maruderm-analytics'), self::SESSIONS_PER_PAGE)); ?>
                <?php endif; ?>
                <?php echo esc_html(sprintf(__('Events older than %d days are deleted automatically.', 'maruderm-analytics'), AnalyticsSessionFilter::RETENTION_DAYS)); ?>
            </p>
            <table><thead><tr><th><?php esc_html_e('Session', 'maruderm-analytics'); ?></th><th><?php esc_html_e('Type', 'maruderm-analytics'); ?></th><th><?php esc_html_e('Started', 'maruderm-analytics'); ?></th><th><?php esc_html_e('Source', 'maruderm-analytics'); ?></th><th><?php esc_html_e('Page Title', 'maruderm-analytics'); ?></th><th><?php esc_html_e('Entry', 'maruderm-analytics'); ?></th><th><?php esc_html_e('Exit', 'maruderm-analytics'); ?></th><th><?php esc_html_e('Pages', 'maruderm-analytics'); ?></th><th><?php esc_html_e('Actions', 'maruderm-analytics'); ?></th><th></th></tr></thead><tbody>
            <?php if ($sessions === []) : ?><tr><td colspan="10"><?php esc_html_e('No sessions match this filter', 'maruderm-analytics'); ?></td></tr><?php endif; ?>
            <?php foreach ($sessions as $session) : ?>
                <?php $host = (string) $session['referrer_host']; ?>
                <tr>
                    <td><code><?php echo esc_html(substr((string) $session['session_hash'], 0, 10)); ?></code></td>
                    <td><?php echo esc_html((int) $session['logged_in'] === 1 ? __('Logged in', 'maruderm-analytics') : __('Anonymous', 'maruderm-analytics')); ?></td>
                    <td><?php echo esc_html((string) $session['started_at']); ?></td>
                    <td><?php echo esc_html(AnalyticsTrafficSource::label(AnalyticsTrafficSource::classify($host))); ?><?php if ($host !== '') : ?><br><span class="maruderm-analytics__muted"><?php echo esc_html($host); ?></span><?php endif; ?></td>
                    <td><?php echo esc_html(AnalyticsEntryPage::title((string) $session['entry_path'])); ?></td>
                    <td>
                        <?php $entryUrl = AnalyticsEntryPage::url((string) $session['entry_path']); ?>
                        <?php if ($entryUrl !== '') : ?>
                            <a href="<?php echo esc_url($entryUrl); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html((string) $session['entry_path']); ?></a>
                        <?php else : ?>
                            <?php echo esc_html((string) $session['entry_path']); ?>
                        <?php endif; ?>
                    </td>
                    <td><?php echo esc_html((string) $session['exit_path']); ?></td>
                    <td><?php echo esc_html((string) $session['pages']); ?></td>
                    <td><?php echo esc_html((string) $session['actions']); ?></td>
                    <td><a class="button button-small" href="<?php echo esc_url(add_query_arg($journeyArgs + ['journey' => (string) $session['session_hash']], admin_url('admin.php')) . '#journey'); ?>"><?php esc_html_e('View journey', 'maruderm-analytics'); ?></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
        </section>
        <?php
    }

    /** @param array<int, array<string, mixed>> $events */
    private function renderJourney(string $sessionHash, array $events, int $days, AnalyticsSessionFilter $filter): void
    {
        ?>
        <section class="maruderm-analytics__panel maruderm-analytics__journey" id="journey">
            <h2><?php esc_html_e('Session journey', 'maruderm-analytics'); ?> <code><?php echo esc_html(substr($sessionHash, 0, 10)); ?></code></h2>
            <p><a href="<?php echo esc_url(add_query_arg(['page' => 'maruderm-analytics', 'days' => $days] + $filter->queryArgs(), admin_url('admin.php')) . '#results'); ?>"><?php esc_html_e('Close details', 'maruderm-analytics'); ?></a></p>
            <table><thead><tr><th>#</th><th><?php esc_html_e('Time (UTC)', 'maruderm-analytics'); ?></th><th><?php esc_html_e('Action', 'maruderm-analytics'); ?></th><th><?php esc_html_e('Page', 'maruderm-analytics'); ?></th><th><?php esc_html_e('Previous/source', 'maruderm-analytics'); ?></th><th><?php esc_html_e('Details', 'maruderm-analytics'); ?></th></tr></thead><tbody>
            <?php if ($events === []) : ?><tr><td colspan="6"><?php esc_html_e('No session events were found in the selected period.', 'maruderm-analytics'); ?></td></tr><?php endif; ?>
            <?php foreach ($events as $event) : ?>
                <tr>
                    <td class="maruderm-analytics__journey-sequence"><?php echo esc_html((string) $event['sequence_no']); ?></td>
                    <td><?php echo esc_html((string) $event['occurred_at']); ?></td>
                    <td><?php echo esc_html($this->eventLabel((string) $event['event_type'])); ?></td>
                    <td><?php echo esc_html((string) $event['path']); ?></td>
                    <td><?php echo esc_html((string) ($event['referrer_path'] ?: $event['referrer_host'])); ?></td>
                    <td><?php echo esc_html($this->eventDetails($event)); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table>
        </section>
        <?php
    }

    private function eventLabel(string $eventType): string
    {
        return [
            'page_view' => __('Page view', 'maruderm-analytics'),
            'engagement' => __('Engagement', 'maruderm-analytics'),
            'scroll_depth' => __('Scroll depth', 'maruderm-analytics'),
            'product_view' => __('Product view', 'maruderm-analytics'),
            'category_view' => __('Category view', 'maruderm-analytics'),
            'add_to_cart' => __('Added to cart', 'maruderm-analytics'),
            'checkout_started' => __('Checkout started', 'maruderm-analytics'),
            'checkout_step' => __('Checkout step', 'maruderm-analytics'),
            'checkout_completed' => __('Checkout completed', 'maruderm-analytics'),
        ][$eventType] ?? $eventType;
    }

    /** @param array<string, mixed> $event */
    private function eventDetails(array $event): string
    {
        $details = array_filter([
            (string) $event['object_name'],
            (string) $event['category_name'],
            AnalyticsI18n::checkoutStep((string) $event['checkout_step']),
            (int) $event['scroll_depth'] > 0 ? $event['scroll_depth'] . '%' : '',
            (int) $event['duration_ms'] > 0 ? sprintf(__('%s s', 'maruderm-analytics'), round(((int) $event['duration_ms']) / 1000, 1)) : '',
        ]);

        return implode(' · ', $details);
    }
}
