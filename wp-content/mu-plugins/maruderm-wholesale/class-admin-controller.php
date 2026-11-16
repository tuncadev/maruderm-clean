<?php

namespace Maruderm\Wholesale;

defined('ABSPATH') || exit;

final class AdminController
{
    public const SLUG = 'maruderm-wholesale';

    public function __construct(private ApplicationStore $store, private AccessPolicy $access) {}

    public function boot(): void
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_post_maruderm_wholesale_review', [$this, 'review']);
    }

    private function text(string $uk, string $ru): string
    {
        return str_starts_with(get_user_locale(), 'ru') ? $ru : $uk;
    }

    public function menu(): void
    {
        $title = $this->text('Оптові заявки', 'Оптовые заявки');
        add_submenu_page('woocommerce', $title, $title, AccessPolicy::REVIEW, self::SLUG, [$this, 'render']);
    }

    public function review(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ! $this->access->reviewer()) {
            wp_die(esc_html($this->text('Недостатньо прав.', 'Недостаточно прав.')), '', ['response' => 403]);
        }
        $userId = isset($_POST['user_id']) && is_string($_POST['user_id']) ? absint($_POST['user_id']) : 0;
        check_admin_referer('maruderm_wholesale_review_' . $userId);
        $status = isset($_POST['decision']) && is_string($_POST['decision']) ? sanitize_key(wp_unslash($_POST['decision'])) : '';
        $revision = isset($_POST['revision']) && is_string($_POST['revision']) ? wp_unslash($_POST['revision']) : '';
        $result = $this->store->review($userId, $status, $revision, get_current_user_id());
        wp_safe_redirect(add_query_arg([
            'page' => self::SLUG, 'wholesale_notice' => is_wp_error($result) ? 'conflict' : 'saved',
        ], admin_url('admin.php')));
        exit;
    }

    public function render(): void
    {
        if (! $this->access->reviewer()) {
            wp_die(esc_html($this->text('Недостатньо прав.', 'Недостаточно прав.')), '', ['response' => 403]);
        }
        $page = isset($_GET['paged']) && is_string($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
        $query = new \WP_User_Query([
            'meta_key' => ApplicationStore::META_KEY, 'number' => 50, 'paged' => $page,
            'orderby' => 'ID', 'order' => 'DESC', 'count_total' => true,
        ]);
        $labels = [
            'pending' => $this->text('Очікує розгляду', 'Ожидает рассмотрения'),
            'approved' => $this->text('Схвалено', 'Одобрено'),
            'rejected' => $this->text('Відхилено', 'Отклонено'),
            'revoked' => $this->text('Доступ відкликано', 'Доступ отозван'),
        ];
        $actions = [
            'approved' => $this->text('Схвалити', 'Одобрить'),
            'rejected' => $this->text('Відхилити', 'Отклонить'),
            'revoked' => $this->text('Відкликати доступ', 'Отозвать доступ'),
        ];
        $fields = [
            'company' => $this->text('Компанія', 'Компания'),
            'contactName' => $this->text('Контактна особа', 'Контактное лицо'),
            'phone' => $this->text('Телефон', 'Телефон'),
            'website' => $this->text('Сайт', 'Сайт'),
            'taxId' => $this->text('Податковий номер', 'Налоговый номер'),
        ];
        ?>
        <div class="wrap">
            <h1><?php echo esc_html($this->text('Оптові заявки', 'Оптовые заявки')); ?></h1>
            <p><?php echo esc_html($this->text('Схвалення надає оптовий доступ. Відхилення чи відкликання зберігає роздрібний обліковий запис.', 'Одобрение предоставляет оптовый доступ. Отклонение или отзыв сохраняет розничную учётную запись.')); ?></p>
            <?php if (isset($_GET['wholesale_notice']) && is_string($_GET['wholesale_notice'])) : ?>
                <div class="notice notice-info"><p><?php echo esc_html($_GET['wholesale_notice'] === 'saved'
                    ? $this->text('Рішення збережено.', 'Решение сохранено.')
                    : $this->text('Не вдалося зберегти рішення. Оновіть сторінку та перевірте поточний стан.', 'Не удалось сохранить решение. Обновите страницу и проверьте текущее состояние.')); ?></p></div>
            <?php endif; ?>
            <?php if (! $query->get_results()) : ?>
                <p><?php echo esc_html($this->text('Заявок немає.', 'Заявок нет.')); ?></p>
            <?php endif; ?>
            <?php foreach ($query->get_results() as $user) : $record = $this->store->get((int) $user->ID); ?>
                <div class="card">
                    <h2><?php echo esc_html($user->display_name . ' — ' . $user->user_email); ?></h2>
                    <?php if (is_wp_error($record)) : ?>
                        <p><?php echo esc_html($this->text('Помилка даних заявки. Доступ закрито; потрібна перевірка адміністратором.', 'Ошибка данных заявки. Доступ закрыт; требуется проверка администратором.')); ?></p>
                    <?php else : ?>
                        <p><strong><?php echo esc_html($labels[$record['status']] ?? $record['status']); ?></strong></p>
                        <dl><?php foreach ($fields as $key => $label) : ?>
                            <dt><?php echo esc_html($label); ?></dt><dd><?php echo esc_html($record['business'][$key] ?? ''); ?></dd>
                        <?php endforeach; ?></dl>
                        <p><?php echo esc_html($this->text('Подано: ', 'Подано: ') . ($record['submittedAt'] ?? '') . ' / ' . $this->text('Розглянуто: ', 'Рассмотрено: ') . ($record['reviewedAt'] ?? '—')); ?></p>
                        <?php if (in_array($record['status'], ['pending', 'approved'], true)) : ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <input type="hidden" name="action" value="maruderm_wholesale_review">
                                <input type="hidden" name="user_id" value="<?php echo esc_attr((string) $user->ID); ?>">
                                <input type="hidden" name="revision" value="<?php echo esc_attr($record['revision']); ?>">
                                <?php wp_nonce_field('maruderm_wholesale_review_' . $user->ID); ?>
                                <?php foreach ($record['status'] === 'pending' ? ['approved', 'rejected'] : ['revoked'] as $decision) : ?>
                                    <button class="button" type="submit" name="decision" value="<?php echo esc_attr($decision); ?>"><?php echo esc_html($actions[$decision]); ?></button>
                                <?php endforeach; ?>
                            </form>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php echo wp_kses_post(paginate_links([
                'base' => str_replace('%25%23%25', '%#%', add_query_arg(['page' => self::SLUG, 'paged' => '%#%'], admin_url('admin.php'))),
                'format' => '', 'current' => $page, 'total' => max(1, (int) ceil($query->get_total() / 50)),
            ]) ?? ''); ?>
        </div>
        <?php
    }
}
