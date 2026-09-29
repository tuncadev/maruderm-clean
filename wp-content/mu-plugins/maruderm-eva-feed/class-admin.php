<?php
namespace Maruderm\Eva;
if (! defined('ABSPATH')) { exit; }

final class Admin
{
    public function __construct(private Settings $settings, private Generator $generator) {}

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_post_maruderm_eva_save', [$this, 'save']);
        add_action('admin_post_maruderm_eva_generate', [$this, 'generate']);
    }

    public function menu(): void
    {
        add_submenu_page('woocommerce', 'EVA XML', 'EVA XML', 'manage_woocommerce', 'maruderm-eva', [$this, 'render']);
    }

    public function save(): void
    {
        if (! current_user_can('manage_woocommerce')) { wp_die('Forbidden', '', ['response' => 403]); }
        check_admin_referer('maruderm_eva_save');
        try {
            $this->settings->save(wp_unslash($_POST));
            $message = 'saved';
        } catch (\Throwable $error) {
            $message = 'failed';
            update_option(Settings::STATUS, ['state' => 'failed', 'error' => $error->getMessage()], false);
        }
        wp_safe_redirect(admin_url('admin.php?page=maruderm-eva&message=' . $message));
        exit;
    }

    public function generate(): void
    {
        if (! current_user_can('manage_woocommerce')) { wp_die('Forbidden', '', ['response' => 403]); }
        check_admin_referer('maruderm_eva_generate');
        try { $this->generator->queue(); $message = 'queued'; }
        catch (\Throwable $error) {
            $message = 'failed';
            update_option(Settings::STATUS, ['state' => 'failed', 'error' => $error->getMessage()], false);
        }
        wp_safe_redirect(admin_url('admin.php?page=maruderm-eva&message=' . $message));
        exit;
    }

    public function render(): void
    {
        if (! current_user_can('manage_woocommerce')) { wp_die('Forbidden', '', ['response' => 403]); }
        $settings = $this->settings->get();
        $status = get_option(Settings::STATUS, []);
        $status = is_array($status) ? $status : [];
        ?>
        <div class="wrap">
            <h1>EVA XML</h1>
            <p>XML uses published Ukrainian WooCommerce products and KeyCRM available stock by SKU. The URL stays fixed.</p>
            <?php if (isset($_GET['message'])) : ?>
                <div class="notice notice-info"><p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['message']))); ?></p></div>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="maruderm_eva_save">
                <?php wp_nonce_field('maruderm_eva_save'); ?>
                <table class="form-table" role="presentation">
                    <tr><th scope="row">Public feed</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked($settings['enabled']); ?>> Enable XML URL</label></td></tr>
                    <tr><th scope="row">Refresh</th><td><label><input type="checkbox" name="automatic" value="1" <?php checked($settings['automatic']); ?>> Every 15 minutes</label></td></tr>
                    <tr><th scope="row"><label for="eva-max-age">Maximum XML age</label></th><td><input id="eva-max-age" type="number" min="1" max="48" name="max_age_hours" value="<?php echo esc_attr((string) $settings['max_age_hours']); ?>"> hours</td></tr>
                    <tr><th scope="row"><label for="eva-url">Feed URL</label></th><td><input id="eva-url" type="url" class="large-text code" readonly value="<?php echo esc_attr($this->settings->url()); ?>"></td></tr>
                </table>
                <?php submit_button('Save EVA settings'); ?>
            </form>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="maruderm_eva_generate">
                <?php wp_nonce_field('maruderm_eva_generate'); submit_button('Generate XML now', 'secondary'); ?>
            </form>
            <h2>Generation status</h2>
            <p><?php echo esc_html((string) ($status['state'] ?? 'not generated')); ?></p>
            <?php if (! empty($status['error'])) : ?><p class="notice notice-error"><?php echo esc_html($status['error']); ?></p><?php endif; ?>
            <?php if (! empty($status['last_success_at'])) : ?><p>Last success: <?php echo esc_html(wp_date('Y-m-d H:i:s', (int) $status['last_success_at'])); ?></p><?php endif; ?>
            <?php if (isset($status['report'])) : ?>
                <p>Offers: <?php echo esc_html((string) $status['report']['exported']); ?>;
                    available units: <?php echo esc_html((string) $status['report']['stock_units']); ?>;
                    excluded without price and stock: <?php echo esc_html((string) count($status['report']['excluded'])); ?>.</p>
            <?php endif; ?>
        </div>
        <?php
    }
}
