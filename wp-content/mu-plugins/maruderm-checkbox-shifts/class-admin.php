<?php
if (! defined('ABSPATH')) { exit; }

final class Maruderm_Checkbox_Shift_Admin
{
    private const SLUG = 'maruderm-checkbox-shifts';

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_post_maruderm_checkbox_schedule', [$this, 'save']);
        add_action('admin_post_maruderm_checkbox_refresh', [$this, 'refresh']);
    }

    public function menu(): void
    {
        add_management_page('Checkbox', 'Checkbox', 'manage_options', self::SLUG, [$this, 'render']);
    }

    private static function text(string $uk, string $ru): string
    {
        return str_starts_with(get_user_locale(), 'ru') ? $ru : $uk;
    }

    private function authorize(string $action): void
    {
        if (! current_user_can('manage_options')) { wp_die(self::text('Недостатньо прав.', 'Недостаточно прав.'), '', ['response' => 403]); }
        check_admin_referer($action);
    }

    private function redirect(string $notice): void
    {
        wp_safe_redirect(add_query_arg(['page' => self::SLUG, 'checkbox_notice' => $notice], admin_url('tools.php')));
        exit;
    }

    public function save(): void
    {
        $this->authorize('maruderm_checkbox_schedule');
        $time = isset($_POST['opening_time']) && is_string($_POST['opening_time']) ? wp_unslash($_POST['opening_time']) : '';
        if (! Maruderm_Checkbox_Shift_Config::validTime($time)) { $this->redirect('invalid_time'); }
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Kyiv'));
        $config = new Maruderm_Checkbox_Shift_Config();
        $this->redirect($config->saveOpeningTime($time, $now) ? 'saved' : 'save_failed');
    }

    public function refresh(): void
    {
        $this->authorize('maruderm_checkbox_refresh');
        $config = new Maruderm_Checkbox_Shift_Config();
        $monitor = new Maruderm_Checkbox_Shift_Monitor($config, new Maruderm_Checkbox_Shift_Client($config));
        $cached = get_transient($monitor->cacheKey());
        // Limit repeated cashier authentication when refresh is clicked in quick succession.
        if (! is_array($cached) || time() - ($cached['checked_at'] ?? 0) >= 15) { delete_transient($monitor->cacheKey()); }
        $this->redirect('refreshed');
    }

    private function date(?int $timestamp): string
    {
        return $timestamp === null ? '—' : wp_date('d.m.Y H:i:s', $timestamp, new DateTimeZone('Europe/Kyiv'));
    }

    public function render(): void
    {
        if (! current_user_can('manage_options')) { return; }
        $config = new Maruderm_Checkbox_Shift_Config();
        $monitor = new Maruderm_Checkbox_Shift_Monitor($config, new Maruderm_Checkbox_Shift_Client($config));
        $snapshot = $monitor->snapshot();
        $cron = Maruderm_Checkbox_Shift_Monitor::scheduler();
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Kyiv'));
        $tomorrow = $now->modify('tomorrow');
        $time = $config->openingTime($tomorrow);
        $state = get_option($config->stateKey(), []);
        $next = $config->openingAt($now);
        if ($next <= $now || (is_array($state) && ($state['date'] ?? '') === $now->format('Y-m-d') && ! empty($state['complete']))) {
            $next = $config->openingAt($tomorrow);
        }
        $statuses = ['OPENED' => self::text('Відкрита', 'Открыта'), 'CLOSED' => self::text('Закрита', 'Закрыта'),
            'CREATED' => self::text('Відкриття очікує підтвердження', 'Открытие ожидает подтверждения'),
            'CLOSING' => self::text('Закривається', 'Закрывается'), 'REJECTED' => self::text('Відкриття відхилено', 'Открытие отклонено')];
        $cronLabels = ['active' => self::text('Нещодавній запуск підтверджено', 'Недавний запуск подтверждён'),
            'stale' => self::text('Немає свіжого запуску — перевірте cron у хостингу', 'Нет свежего запуска — проверьте cron в хостинге'),
            'unknown' => self::text('Запуск ще не підтверджено', 'Запуск ещё не подтверждён')];
        $notices = ['saved' => self::text('Новий час збережено. Він діятиме з наступного дня.', 'Новое время сохранено. Оно будет действовать со следующего дня.'),
            'invalid_time' => self::text('Вкажіть коректний час у форматі ГГ:ХХ.', 'Укажите корректное время в формате ЧЧ:ММ.'),
            'save_failed' => self::text('Не вдалося зберегти час. Спробуйте ще раз.', 'Не удалось сохранить время. Попробуйте ещё раз.')];
        $notice = isset($_GET['checkbox_notice']) && is_string($_GET['checkbox_notice']) ? sanitize_key(wp_unslash($_GET['checkbox_notice'])) : '';
        ?>
        <div class="wrap">
            <h1><?php echo esc_html(self::text('Checkbox: зміни та розклад', 'Checkbox: смены и расписание')); ?></h1>
            <p><?php echo esc_html(self::text('Час на цій сторінці — київський (Europe/Kyiv).', 'Время на этой странице — киевское (Europe/Kyiv).')); ?></p>
            <?php if (isset($notices[$notice])) : ?>
                <div class="notice <?php echo $notice === 'saved' ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html($notices[$notice]); ?></p></div>
            <?php endif; ?>
            <h2><?php echo esc_html(self::text('Поточний стан', 'Текущее состояние')); ?></h2>
            <table class="widefat striped"><tbody>
                <tr><th scope="row"><?php echo esc_html(self::text('Зміна Checkbox', 'Смена Checkbox')); ?></th><td><strong><?php echo esc_html(! empty($snapshot['available']) ? ($statuses[$snapshot['status']] ?? '—') : self::text('Не вдалося підтвердити стан', 'Не удалось подтвердить состояние')); ?></strong></td></tr>
                <tr><th scope="row"><?php echo esc_html(self::text('Перевірено', 'Проверено')); ?></th><td><?php echo esc_html($this->date($snapshot['checked_at'] ?? null)); ?></td></tr>
                <tr><th scope="row"><?php echo esc_html(self::text('Відкрито', 'Открыто')); ?></th><td><?php echo esc_html($this->date($snapshot['opened_at'] ?? null)); ?></td></tr>
                <tr><th scope="row"><?php echo esc_html(self::text('Закрито', 'Закрыто')); ?></th><td><?php echo esc_html($this->date($snapshot['closed_at'] ?? null)); ?></td></tr>
                <tr><th scope="row">Cron</th><td><?php echo esc_html($cronLabels[$cron['health']]); ?></td></tr>
                <tr><th scope="row"><?php echo esc_html(self::text('Останній запуск cron', 'Последний запуск cron')); ?></th><td><?php echo esc_html($this->date($cron['at'] ?? null)); ?></td></tr>
                <tr><th scope="row"><?php echo esc_html(self::text('Автоматичне відкриття', 'Автоматическое открытие')); ?></th><td><?php echo esc_html($config->enabled() && $config->production() && $config->missing() === [] ? self::text('Увімкнено', 'Включено') : self::text('Неактивне: перевірте конфігурацію сервера', 'Неактивно: проверьте конфигурацию сервера')); ?></td></tr>
                <tr><th scope="row"><?php echo esc_html(self::text('Сьогоднішній час відкриття', 'Сегодняшнее время открытия')); ?></th><td><?php echo esc_html($config->openingTime($now)); ?></td></tr>
                <tr><th scope="row"><?php echo esc_html(self::text('Наступний час за розкладом', 'Следующее время по расписанию')); ?></th><td><?php echo esc_html($this->date($next->getTimestamp())); ?></td></tr>
            </tbody></table>
            <?php if (isset($cron['result'])) : ?>
                <p><?php echo esc_html(self::text('Результат останнього запуску', 'Результат последнего запуска')); ?>: <code><?php echo esc_html((string) $cron['result']); ?></code></p>
            <?php endif; ?>
            <p><?php echo esc_html(self::text('Стан cron підтверджується реальним запуском за останні 3 хвилини. Якщо свіжого запуску немає, перевірте завдання у панелі хостингу.', 'Состояние cron подтверждается реальным запуском за последние 3 минуты. Если свежего запуска нет, проверьте задание в панели хостинга.')); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="maruderm_checkbox_refresh">
                <?php wp_nonce_field('maruderm_checkbox_refresh'); ?>
                <?php submit_button(self::text('Оновити стан', 'Обновить состояние'), 'secondary'); ?>
            </form>
            <h2><?php echo esc_html(self::text('Щоденне відкриття', 'Ежедневное открытие')); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="maruderm_checkbox_schedule">
                <?php wp_nonce_field('maruderm_checkbox_schedule'); ?>
                <p><label for="checkbox-opening-time"><?php echo esc_html(self::text('Час відкриття (Київ)', 'Время открытия (Киев)')); ?></label>
                    <input id="checkbox-opening-time" name="opening_time" type="time" step="60" required value="<?php echo esc_attr($time); ?>" aria-describedby="checkbox-schedule-help"></p>
                <p id="checkbox-schedule-help"><?php echo esc_html(self::text('Зміни діятимуть з наступного дня. Поточна зміна не відкривається повторно. Наявне автоматичне закриття в Checkbox не змінюється. Для виконання розкладу потрібне завдання хостингу щохвилини.', 'Изменения будут действовать со следующего дня. Текущая смена не открывается повторно. Существующее автоматическое закрытие в Checkbox не меняется. Для выполнения расписания необходимо ежеминутное задание хостинга.')); ?></p>
                <?php submit_button(self::text('Зберегти час', 'Сохранить время')); ?>
            </form>
        </div>
        <?php
    }
}
