<?php

defined('ABSPATH') || exit;

function acme_desk_table(): string
{
    global $wpdb;
    return $wpdb->prefix . 'acme_desk_tickets';
}

function acme_desk_is_staff(): bool
{
    return current_user_can('edit_others_posts');
}

function acme_desk_after_login(): void
{
    if (!is_user_logged_in() || empty($_GET['acme_desk_return'])) {
        return;
    }
    wp_redirect(esc_url_raw(wp_unslash($_GET['acme_desk_return'])));
    exit;
}

function acme_desk_back_to_list(): void
{
    wp_safe_redirect(admin_url('admin.php?page=acme-desk'));
    exit;
}
