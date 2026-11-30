<?php defined('ABSPATH') || exit; ?>
<div class="wrap">
    <h1><?php esc_html_e('Open tickets', 'acme-desk'); ?></h1>
    <table class="widefat striped">
        <thead>
            <tr>
                <th><?php esc_html_e('Ticket', 'acme-desk'); ?></th>
                <th><?php esc_html_e('Subject', 'acme-desk'); ?></th>
                <th><?php esc_html_e('Opened', 'acme-desk'); ?></th>
            </tr>
        </thead>
        <tbody id="acme-desk-queue">
            <?php foreach ($tickets as $ticket) : ?>
                <tr>
                    <td>#<?php echo (int) $ticket->id; ?></td>
                    <td><?php echo $ticket->subject; ?></td>
                    <td><?php echo esc_html(mysql2date(get_option('date_format'), $ticket->created_at)); ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <h2><?php esc_html_e('Your signature', 'acme-desk'); ?></h2>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="acme_desk_signature">
        <?php wp_nonce_field('acme_desk_signature'); ?>
        <textarea name="signature" rows="3" class="large-text"><?php echo esc_textarea($signature); ?></textarea>
        <?php submit_button(__('Save signature', 'acme-desk')); ?>
    </form>

    <?php if (current_user_can('manage_options')) : ?>
        <h2><?php esc_html_e('Settings', 'acme-desk'); ?></h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="acme_desk_settings">
            <input type="text" name="relay_key" value="<?php echo esc_attr(get_option('acme_desk_relay_key')); ?>">
            <input type="text" name="webhook_secret" value="<?php echo esc_attr(get_option('acme_desk_webhook_secret')); ?>">
            <input type="url" name="notify_url" value="<?php echo esc_attr(get_option('acme_desk_notify_url')); ?>">
            <?php submit_button(__('Save settings', 'acme-desk')); ?>
        </form>
    <?php endif; ?>
</div>
