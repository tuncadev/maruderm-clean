<?php

namespace Maruderm\Wholesale;

defined('ABSPATH') || exit;

final class QuoteAdmin
{
    public const SLUG = 'maruderm-wholesale-enquiries';
    private ?\WP_Error $failure = null;
    private ?array $submitted = null;

    public function __construct(private QuoteService $service, private AccessPolicy $access) {}

    public function boot(): void
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_init', [$this, 'handle']);
    }

    private function text(string $uk, string $ru): string
    {
        return str_starts_with(get_user_locale(), 'ru') ? $ru : $uk;
    }

    private function url(array $args = []): string
    {
        return add_query_arg(['page' => self::SLUG] + $args, admin_url('admin.php'));
    }

    public function menu(): void
    {
        $title = $this->text('Оптові запити та пропозиції', 'Оптовые запросы и предложения');
        add_submenu_page('woocommerce', $title, $title, AccessPolicy::REVIEW, self::SLUG, [$this, 'render']);
    }

    public function handle(): void
    {
        if (($_GET['page'] ?? null) !== self::SLUG || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            return;
        }
        $this->authorize();
        $id = isset($_GET['enquiry']) && is_string($_GET['enquiry']) ? absint($_GET['enquiry']) : 0;
        check_admin_referer('maruderm_wholesale_quote_' . $id);
        $post = wp_unslash($_POST);
        $version = filter_var($post['version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $action = is_string($post['quote_action'] ?? null) ? $post['quote_action'] : '';
        $input = [];
        foreach (['lines', 'currency', 'terms', 'customerNote', 'internalNote', 'validUntil'] as $key) {
            $input[$key] = $post[$key] ?? null;
        }
        // HTML successful controls are strings; convert identity only, never monetary values.
        if (is_array($input['lines'])) {
            foreach ($input['lines'] as &$line) {
                if (is_array($line)) {
                    $line['productId'] = filter_var($line['productId'] ?? null, FILTER_VALIDATE_INT);
                }
            }
            unset($line);
        }
        try {
            $result = $version === false ? new \WP_Error('wholesale_quote_conflict')
                : $this->service->change($id, $version, $action, $input);
        } catch (\Throwable) {
            $result = new \WP_Error('wholesale_quote_unavailable');
        }
        if (is_wp_error($result)) {
            $this->failure = $result;
            $this->submitted = $action === 'save' ? $input : null;
            return;
        }
        wp_safe_redirect($this->url(['enquiry' => $id, 'saved' => 1]));
        exit;
    }

    private function authorize(): void
    {
        if (! $this->access->reviewer()) {
            wp_die(esc_html($this->text('Недостатньо прав.', 'Недостаточно прав.')), '', ['response' => 403]);
        }
    }

    public function render(): void
    {
        $this->authorize();
        nocache_headers();
        $id = isset($_GET['enquiry']) && is_string($_GET['enquiry']) ? absint($_GET['enquiry']) : 0;
        echo '<div class="wrap"><h1>' . esc_html($this->text('Оптові запити та пропозиції', 'Оптовые запросы и предложения')) . '</h1>';
        if ($this->failure) {
            echo '<div class="notice notice-error"><p>' . esc_html($this->text(
                'Не збережено або відповідь невизначена. Перевірте історію нижче перед повторною дією. Зміни іншого менеджера не перезаписано.',
                'Не сохранено или ответ неопределён. Проверьте историю ниже перед повторным действием. Изменения другого менеджера не перезаписаны.'
            ) . ' (' . $this->failure->get_error_code() . ')') . '</p></div>';
        } elseif (isset($_GET['saved'])) {
            echo '<div class="notice notice-success"><p>' . esc_html($this->text('Збережено. Поточний стан наведено нижче.', 'Сохранено. Текущее состояние приведено ниже.')) . '</p></div>';
        }
        if ($id) {
            $state = $this->service->staffRead($id);
            if (is_wp_error($state)) {
                echo '<p>' . esc_html($this->text('Запит недоступний. Оновіть сторінку.', 'Запрос недоступен. Обновите страницу.')) . '</p>';
            } else {
                $this->detail($state);
            }
        } else {
            $this->listing();
        }
        echo '</div>';
    }

    private function listing(): void
    {
        $page = isset($_GET['paged']) && is_string($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
        $result = $this->service->staffPage($page);
        if (is_wp_error($result)) {
            echo '<p>' . esc_html($this->text('Дані недоступні.', 'Данные недоступны.')) . '</p>';
            return;
        }
        echo '<table class="widefat striped"><thead><tr><th>ID</th><th>' . esc_html($this->text('Компанія / контакт', 'Компания / контакт')) . '</th><th>' . esc_html($this->text('Подано', 'Подано')) . '</th></tr></thead><tbody>';
        foreach ($result['enquiries'] as $enquiry) {
            echo '<tr><td><a href="' . esc_url($this->url(['enquiry' => $enquiry['id']])) . '">#' . esc_html((string) $enquiry['id']) . '</a></td><td>'
                . esc_html(($enquiry['company']['company'] ?? '') . ' / ' . ($enquiry['company']['contactName'] ?? '') . ' / ' . ($enquiry['company']['email'] ?? ''))
                . '</td><td>' . esc_html($enquiry['submittedAt']) . '</td></tr>';
        }
        echo '</tbody></table>';
        if ($result['enquiries'] === []) {
            echo '<p>' . esc_html($this->text('Запитів немає.', 'Запросов нет.')) . '</p>';
        }
        foreach ([$page > 1 ? $page - 1 : null, $result['hasMore'] ? $page + 1 : null] as $next) {
            if ($next !== null) {
                echo '<a class="button" href="' . esc_url($this->url(['paged' => $next])) . '">' . esc_html((string) $next) . '</a> ';
            }
        }
    }

    private function detail(array $state): void
    {
        $enquiry = $state['enquiry'];
        $versions = $state['quote']['versions'];
        $current = $versions === [] ? [] : $versions[count($versions) - 1];
        $fields = $this->submitted ?? $current;
        echo '<p><a href="' . esc_url($this->url()) . '">' . esc_html($this->text('Усі запити', 'Все запросы')) . '</a></p>';
        echo '<h2>#' . esc_html((string) $enquiry['id']) . '</h2><dl>';
        $companyLabels = [
            'company' => $this->text('Компанія', 'Компания'),
            'contactName' => $this->text('Контактна особа', 'Контактное лицо'),
            'phone' => $this->text('Телефон', 'Телефон'), 'email' => 'Email',
            'website' => $this->text('Сайт', 'Сайт'), 'taxId' => $this->text('Податковий номер', 'Налоговый номер'),
        ];
        foreach ($companyLabels as $key => $label) {
            echo '<dt>' . esc_html($label) . '</dt><dd>' . esc_html($enquiry['company'][$key] ?? '') . '</dd>';
        }
        echo '</dl><p>' . esc_html($this->text('Матеріали / консультація: ', 'Материалы / консультация: ') . $enquiry['supportRequest']) . '</p>';
        echo '<p>' . esc_html($this->text('Усі ціни вводить менеджер. Збереження створює чернетку; клієнт бачить лише надіслану версію. Термін дії — текст пропозиції, без автоматичної зміни статусу.',
            'Все цены вводит менеджер. Сохранение создаёт черновик; клиент видит только отправленную версию. Срок действия — текст предложения, без автоматической смены статуса.')) . '</p>';
        echo '<form method="post" action="' . esc_url($this->url(['enquiry' => $enquiry['id']])) . '">';
        $this->hidden($enquiry['id'], count($versions));
        echo '<table class="widefat"><thead><tr><th>' . esc_html($this->text('Товар / SKU', 'Товар / SKU')) . '</th><th>' . esc_html($this->text('Кількість', 'Количество')) . '</th><th>' . esc_html($this->text('Ціна за одиницю', 'Цена за единицу')) . '</th></tr></thead><tbody>';
        foreach ($enquiry['lines'] as $index => $line) {
            $price = $fields['lines'][$index]['unitPrice'] ?? '';
            echo '<tr><td>' . esc_html($line['name'] . ' / ' . $line['sku']) . '</td><td>' . esc_html((string) $line['quantity']) . '</td><td>';
            echo '<input type="hidden" name="lines[' . $index . '][productId]" value="' . esc_attr((string) $line['productId']) . '">';
            echo '<input required type="text" inputmode="decimal" aria-label="' . esc_attr($this->text('Ціна: ', 'Цена: ') . $line['name']) . '" name="lines[' . $index . '][unitPrice]" value="' . esc_attr(is_string($price) ? $price : '') . '"></td></tr>';
        }
        echo '</tbody></table>';
        $labels = [
            'currency' => $this->text('Код валюти (3 великі латинські літери)', 'Код валюты (3 заглавные латинские буквы)'),
            'terms' => $this->text('Умови для клієнта', 'Условия для клиента'),
            'customerNote' => $this->text('Примітка для клієнта', 'Примечание для клиента'),
            'internalNote' => $this->text('Внутрішня примітка (лише персонал)', 'Внутренняя заметка (только персонал)'),
            'validUntil' => $this->text('Дійсна до (необов’язково)', 'Действительна до (необязательно)'),
        ];
        foreach ($labels as $key => $label) {
            $value = is_string($fields[$key] ?? null) ? $fields[$key] : '';
            echo '<p><label for="quote-' . $key . '">' . esc_html($label) . '</label><br>';
            if (in_array($key, ['currency', 'validUntil'], true)) {
                echo '<input id="quote-' . $key . '" name="' . $key . '" type="' . ($key === 'validUntil' ? 'date' : 'text') . '" value="' . esc_attr($value) . '"' . ($key === 'currency' ? ' required pattern="[A-Z]{3}" maxlength="3"' : '') . '>';
            } else {
                echo '<textarea class="large-text" rows="3" maxlength="5000" id="quote-' . $key . '" name="' . $key . '">' . esc_textarea($value) . '</textarea>';
            }
            echo '</p>';
        }
        echo '<button class="button button-primary" name="quote_action" value="save">' . esc_html($this->text('Зберегти нову чернетку', 'Сохранить новый черновик')) . '</button></form>';
        if (($current['status'] ?? null) === 'draft') {
            echo '<form method="post" action="' . esc_url($this->url(['enquiry' => $enquiry['id']])) . '"><p>';
            $this->hidden($enquiry['id'], count($versions));
            echo '<button class="button" name="quote_action" value="send">' . esc_html($this->text('Надіслати збережену чернетку №', 'Отправить сохранённый черновик №') . $current['version']) . '</button></p></form>';
        }
        echo '<h2>' . esc_html($this->text('Історія версій', 'История версий')) . '</h2>';
        foreach (array_reverse($versions) as $version) {
            echo '<details><summary>' . esc_html('#' . $version['version'] . ' — ' . ($version['status'] === 'sent' ? $this->text('Надіслано', 'Отправлено') : $this->text('Чернетка', 'Черновик')) . ' — ' . $version['recordedAt']) . '</summary>';
            foreach ($version['lines'] as $line) {
                echo '<p>' . esc_html($line['name'] . ' / ' . $line['sku'] . ': ' . $line['quantity'] . ' × ' . $line['unitPrice'] . ' ' . $version['currency']) . '</p>';
            }
            foreach ($labels as $key => $label) {
                echo '<p><strong>' . esc_html($label) . ':</strong> ' . esc_html($version[$key]) . '</p>';
            }
            echo '</details>';
        }
    }

    private function hidden(int $id, int $version): void
    {
        wp_nonce_field('maruderm_wholesale_quote_' . $id);
        echo '<input type="hidden" name="version" value="' . esc_attr((string) $version) . '">';
    }
}
