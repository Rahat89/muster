<?php

namespace AcmeDesk;

defined('ABSPATH') || exit;

class Admin
{
    public static function menu(): void
    {
        add_menu_page('Acme Desk', 'Acme Desk', 'edit_others_posts', 'acme-desk', [self::class, 'page']);
    }

    public static function page(): void
    {
        $tickets = Tickets::search('open', 'id', 'DESC');
        $signature = get_user_meta(get_current_user_id(), 'acme_desk_signature', true);
        include dirname(ACME_DESK_FILE) . '/views/queue.php';
    }

    public static function saveSettings(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.', 403);
        }
        update_option('acme_desk_relay_key', sanitize_text_field(wp_unslash($_POST['relay_key'] ?? '')));
        update_option('acme_desk_webhook_secret', sanitize_text_field(wp_unslash($_POST['webhook_secret'] ?? '')));
        update_option('acme_desk_notify_url', esc_url_raw(wp_unslash($_POST['notify_url'] ?? '')));
        acme_desk_back_to_list();
    }

    public static function saveSignature(): void
    {
        if (!acme_desk_is_staff()) {
            wp_die('Not allowed.', 403);
        }
        check_admin_referer('acme_desk_signature');
        update_user_meta(get_current_user_id(), 'acme_desk_signature', sanitize_textarea_field(wp_unslash($_POST['signature'] ?? '')));
        acme_desk_back_to_list();
    }
}
