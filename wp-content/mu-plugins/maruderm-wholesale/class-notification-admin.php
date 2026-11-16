<?php
namespace Maruderm\Wholesale;
defined('ABSPATH') || exit;

final class NotificationAdmin
{
    public const SLUG = 'maruderm-wholesale-notifications';

    public function __construct(private Notifications $notifications, private NotificationQueue $queue,
        private NotificationConfig $config, private AccessPolicy $access) {}

    private function text(string $uk, string $ru): string
    {
        return str_starts_with(get_user_locale(), 'ru') ? $ru : $uk;
    }

    public function boot(): void
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_post_maruderm_wholesale_notification_retry', [$this, 'retry']);
    }

    public function menu(): void
    {
        $title = $this->text('Оптові сповіщення', 'Оптовые уведомления');
        add_submenu_page('woocommerce', $title, $title, AccessPolicy::REVIEW, self::SLUG, [$this, 'render']);
    }

    private function authorize(): void
    {
        if (! $this->access->reviewer()) {
            wp_die(esc_html($this->text('Недостатньо прав.', 'Недостаточно прав.')), '', ['response' => 403]);
        }
    }

    public function retry(): void
    {
        $this->authorize();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('', '', ['response' => 405]);
        }
        $key = isset($_POST['event']) && is_string($_POST['event']) ? wp_unslash($_POST['event']) : '';
        check_admin_referer('maruderm_wholesale_notification_' . $key);
        $this->notifications->dispatch($key, true);
        wp_safe_redirect(add_query_arg(['page' => self::SLUG], admin_url('admin.php')));
        exit;
    }

    public function render(): void
    {
        $this->authorize();
        nocache_headers();
        echo '<div class="wrap"><h1>' . esc_html($this->text('Оптові сповіщення', 'Оптовые уведомления')) . '</h1><p>';
        echo esc_html($this->config->ready() ? $this->text(
            'Надсилання дозволено конфігурацією. Прийняття поштою не підтверджує доставку адресату.',
            'Отправка разрешена конфигурацией. Принятие почтой не подтверждает доставку адресату.'
        ) : $this->text(
            'Надсилання вимкнено. Перед увімкненням власник має підтвердити одержувача, відправника та доставку.',
            'Отправка отключена. Перед включением владелец должен подтвердить получателя, отправителя и доставку.'
        ));
        echo '</p>';
        if (get_option(NotificationQueue::HEALTH, '') !== '') {
            echo '<div class="notice notice-error"><p>' . esc_html($this->text(
                'Не вдалося зберегти або прочитати журнал сповіщень. Перевірте сховище; повідомлення може бути відсутнім. Не повторюйте бізнес-операцію.',
                'Не удалось сохранить или прочитать журнал уведомлений. Проверьте хранилище; сообщение может отсутствовать. Не повторяйте бизнес-операцию.'
            )) . '</p></div>';
        }
        $page = isset($_GET['paged']) && is_string($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
        $result = $this->queue->page($page);
        $states = [
            'disabled' => ['Вимкнено', 'Отключено'], 'queued' => ['У черзі', 'В очереди'],
            'schedule_failed' => ['Збій планування', 'Ошибка планирования'], 'failed' => ['Помилка передавання', 'Ошибка передачи'],
            'submitting' => ['Передавання: результат невідомий', 'Передача: результат неизвестен'],
            'uncertain' => ['Невизначено — перевірте у провайдера', 'Неопределённо — проверьте у провайдера'],
            'submitted' => ['Прийнято транспортом — доставку не перевірено', 'Принято транспортом — доставка не проверена'],
            'suppressed' => ['Пропущено: стан або доступ змінився', 'Пропущено: состояние или доступ изменился'],
        ];
        $kinds = [
            'application_staff' => ['Заявка → менеджер', 'Заявка → менеджер'],
            'application_customer' => ['Заявка → клієнт', 'Заявка → клиент'],
            'decision_customer' => ['Рішення → клієнт', 'Решение → клиент'],
            'enquiry_staff' => ['Запит → менеджер', 'Запрос → менеджер'],
            'enquiry_customer' => ['Запит → клієнт', 'Запрос → клиент'],
            'quote_customer' => ['Пропозиція → клієнт', 'Предложение → клиент'],
        ];
        echo '<table class="widefat"><thead><tr><th>' . esc_html($this->text('Подія / запис', 'Событие / запись'))
            . '</th><th>' . esc_html($this->text('Стан / спроби', 'Состояние / попытки')) . '</th><th>'
            . esc_html($this->text('Дія', 'Действие')) . '</th></tr></thead><tbody>';
        foreach ($result['rows'] as $row) {
            $event = $row['event'];
            $kind = $kinds[$event['kind']] ?? ['?', '?'];
            $state = $states[$row['state']] ?? ['?', '?'];
            echo '<tr><td>' . esc_html($this->text(...$kind) . ' #' . $event['sourceId'] . ' / ' . $event['revision'])
                . '</td><td>' . esc_html($this->text(...$state) . ' / ' . $row['attempts']) . '</td><td>';
            if ($this->config->ready() && in_array($row['state'], ['disabled', 'queued', 'failed', 'schedule_failed'], true)) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('maruderm_wholesale_notification_' . $row['key']);
                echo '<input type="hidden" name="action" value="maruderm_wholesale_notification_retry"><input type="hidden" name="event" value="'
                    . esc_attr($row['key']) . '"><button class="button">' . esc_html($this->text('Надіслати / повторити вручну', 'Отправить / повторить вручную')) . '</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table><p>' . esc_html($this->text(
            'Невизначені та прийняті транспортом повідомлення автоматично не повторюються. Перевірте результат у провайдера. Журнал не підтверджує доставку.',
            'Неопределённые и принятые транспортом сообщения автоматически не повторяются. Проверьте результат у провайдера. Журнал не подтверждает доставку.'
        )) . '</p>';
        foreach ([$page > 1 ? $page - 1 : null, $result['more'] ? $page + 1 : null] as $target) {
            if ($target !== null) {
                echo '<a class="button" href="' . esc_url(add_query_arg(['page' => self::SLUG, 'paged' => $target], admin_url('admin.php'))) . '">'
                    . esc_html((string) $target) . '</a> ';
            }
        }
        echo '</div>';
    }
}
